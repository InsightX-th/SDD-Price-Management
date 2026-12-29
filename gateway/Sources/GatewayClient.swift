import Foundation
import Security

enum GatewayError: LocalizedError {
    case invalidURL, invalidResponse, tooLarge, status(Int), gatewayAuth, credentials, invalidCode, missingKey
    var errorDescription: String? {
        switch self {
        case .invalidURL: return "ตรวจสอบ URL (เว็บไซต์ Production ต้องใช้ HTTPS)"
        case .invalidResponse: return "รูปแบบข้อมูลตอบกลับไม่ถูกต้อง"
        case .tooLarge: return "ผลตอบกลับมีขนาดเกินกำหนด"
        case .status(let code): return "HTTP \(code)"
        case .gatewayAuth: return "เว็บไซต์ปฏิเสธสิทธิ์ Gateway (HTTP 403)"
        case .credentials: return "จัดเก็บข้อมูลรับรองใน Keychain ไม่สำเร็จ"
        case .missingKey: return "กรอก API Key ของ DGX Spark ก่อนทดสอบ"
        case .invalidCode: return "กรอกรหัสเชื่อมต่อจากเว็บไซต์ 24 ตัวอักษร"
        }
    }
}

struct SecretStore {
    private let service = "shop.sounddd.ai-gateway"
    private func query(_ name: String) -> [String: Any] {
        [kSecClass as String: kSecClassGenericPassword, kSecAttrService as String: service, kSecAttrAccount as String: name]
    }
    func read(_ name: String) -> String? {
        var query = query(name)
        query[kSecReturnData as String] = true
        query[kSecMatchLimit as String] = kSecMatchLimitOne
        var result: CFTypeRef?
        guard SecItemCopyMatching(query as CFDictionary, &result) == errSecSuccess, let data = result as? Data else { return nil }
        return String(data: data, encoding: .utf8)
    }
    func save(_ value: String, as name: String) throws {
        let query = query(name)
        let data = Data(value.utf8)
        var status = SecItemUpdate(query as CFDictionary, [kSecValueData as String: data] as CFDictionary)
        if status == errSecItemNotFound {
            var item = query
            item[kSecValueData as String] = data
            status = SecItemAdd(item as CFDictionary, nil)
        }
        guard status == errSecSuccess else { throw GatewayError.credentials }
    }
    func remove(_ name: String) { SecItemDelete(query(name) as CFDictionary) }
}

final class NoRedirect: NSObject, URLSessionTaskDelegate, @unchecked Sendable {
    func urlSession(_ session: URLSession, task: URLSessionTask, willPerformHTTPRedirection response: HTTPURLResponse,
                    newRequest request: URLRequest, completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}

struct GatewayClient {
    static let protocolVersion = 1
    static let version = "0.9.0-rc.1"
    private let session: URLSession
    init() {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.httpShouldSetCookies = false
        configuration.urlCache = nil
        configuration.requestCachePolicy = .reloadIgnoringLocalCacheData
        configuration.timeoutIntervalForRequest = 30
        configuration.timeoutIntervalForResource = 240
        session = URLSession(configuration: configuration, delegate: NoRedirect(), delegateQueue: nil)
    }
    static func validURL(_ text: String, production: Bool) throws -> URL {
        guard let components = URLComponents(string: text.trimmingCharacters(in: .whitespacesAndNewlines)),
              let scheme = components.scheme?.lowercased(), let host = components.host, !host.isEmpty,
              components.user == nil, components.password == nil, components.query == nil, components.fragment == nil,
              ["https", "http"].contains(scheme), let url = components.url else { throw GatewayError.invalidURL }
        if production && scheme != "https" && !["localhost", "127.0.0.1", "::1", "[::1]"].contains(host.lowercased()) {
            throw GatewayError.invalidURL
        }
        return url
    }
    private func request(_ url: URL, method: String, body: [String: Any]?, headers: [String: String], timeout: TimeInterval,
                         maxBytes: Int) async throws -> (Int, Data) {
        var request = URLRequest(url: url, timeoutInterval: timeout)
        request.httpMethod = method
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        request.setValue("no-store", forHTTPHeaderField: "Cache-Control")
        for (name, value) in headers { request.setValue(value, forHTTPHeaderField: name) }
        if let body {
            request.setValue("application/json", forHTTPHeaderField: "Content-Type")
            request.httpBody = try JSONSerialization.data(withJSONObject: body)
        }
        let (bytes, response) = try await session.bytes(for: request)
        guard let response = response as? HTTPURLResponse else { throw GatewayError.invalidResponse }
        if response.expectedContentLength > Int64(maxBytes) { throw GatewayError.tooLarge }
        var data = Data()
        for try await byte in bytes {
            if data.count >= maxBytes { throw GatewayError.tooLarge }
            data.append(byte)
        }
        return (response.statusCode, data)
    }
    func website(_ site: String, action: String, token: String?, body: [String: Any]) async throws -> [String: Any] {
        let root = try Self.validURL(site, production: true)
        let url = root.appendingPathComponent("wp-json/sdd/v1/ai/gateway/\(action)")
        var headers: [String: String] = [:]
        if let token { headers["X-SDD-Gateway-Token"] = token }
        let (status, data) = try await request(url, method: "POST", body: body, headers: headers, timeout: 30, maxBytes: 30_000_000)
        if status != 200 {
            // A proxy, WAF or rate limiter may respond with 403. Only the plugin's
            // explicit authentication code identifies a rejected Gateway credential.
            if status == 403, let payload = try? JSONSerialization.jsonObject(with: data) as? [String: Any],
               payload["code"] as? String == "gateway_auth" { throw GatewayError.gatewayAuth }
            throw GatewayError.status(status)
        }
        guard let value = try JSONSerialization.jsonObject(with: data) as? [String: Any] else { throw GatewayError.invalidResponse }
        return value
    }
    func inference(_ base: String, key: String, descriptor: [String: Any]) async throws -> (Int, [String: Any]) {
        let root = try Self.validURL(base, production: false)
        let operation = descriptor["operation"] as? String
        guard operation == "models" || operation == "chat" else { throw GatewayError.invalidResponse }
        let models = operation == "models"
        let body = models ? nil : descriptor["body"] as? [String: Any]
        if !models {
            // A paired website can submit inference only. It cannot choose the URL or invoke tools.
            guard let body, body["stream"] as? Bool == false, body["messages"] is [[String: Any]],
                  body["tools"] == nil, body["functions"] == nil else { throw GatewayError.invalidResponse }
        }
        let timeout = Double(max(10, min(180, descriptor["timeout"] as? Int ?? 120)))
        let (status, data) = try await request(root.appendingPathComponent(models ? "models" : "chat/completions"),
                                               method: models ? "GET" : "POST", body: body,
                                               headers: ["Authorization": "Bearer \(key)"], timeout: timeout, maxBytes: 2_097_152)
        if status != 200 { return (status, Self.safeDiagnostic(data)) }
        guard let result = try JSONSerialization.jsonObject(with: data) as? [String: Any] else { throw GatewayError.invalidResponse }
        if models { return (status, ["data": (result["data"] as? [[String: Any]] ?? []).compactMap { model in
            (model["id"] as? String).map { ["id": $0] }
        }]) }
        guard let choices = result["choices"] as? [[String: Any]],
              let message = choices.first?["message"] as? [String: Any],
              let content = message["content"] as? String else { throw GatewayError.invalidResponse }
        return (status, ["choices": [["message": ["content": content]]]])
    }
    // Only send fixed diagnostic codes. Provider messages can contain credentials or document data.
    static func safeDiagnostic(_ data: Data) -> [String: Any] {
        guard let payload = try? JSONSerialization.jsonObject(with: data) as? [String: Any] else { return [:] }
        let error = payload["error"] as? [String: Any] ?? payload
        let code = error["code"] as? String ?? ""
        let message = (error["message"] as? String ?? "").lowercased()
        if ["route_not_found", "endpoint_not_found"].contains(code) ||
            message.contains("cannot post /") || message.contains("cannot get /") {
            return ["error": ["code": "route_not_found"]]
        }
        if ["model_not_found", "unknown_model", "invalid_model"].contains(code) ||
            message.contains("model not found") || message.contains("unknown model") {
            return ["error": ["code": "model_not_found"]]
        }
        if code == "image_required" || (message.contains("image_url") &&
            ["send", "provide", "required", "requires"].contains(where: { message.contains($0) })) {
            return ["error": ["code": "image_required"]]
        }
        if error["param"] as? String == "response_format" || message.contains("response_format") {
            return ["error": ["param": "response_format"]]
        }
        return [:]
    }
    func models(_ base: String, key: String) async throws -> [String] {
        let (status, data) = try await inference(base, key: key, descriptor: ["operation": "models", "timeout": 15])
        guard status == 200 else { throw GatewayError.status(status) }
        guard let models = data["data"] as? [[String: String]] else { throw GatewayError.invalidResponse }
        return models.compactMap { $0["id"] }
    }
}
