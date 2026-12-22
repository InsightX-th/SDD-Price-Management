import Foundation

@main
struct TransportSmoke {
    static func main() async throws {
        let client = GatewayClient()
        let site = "http://localhost:18081"
        let base = "http://localhost:18082/v1"
        guard let code = readLine(), code.count == 24 else { throw GatewayError.invalidCode }
        let result = try await client.website(site, action: "pair", token: nil, body: [
            "code": code, "protocol": 1, "name": "Native Transport Fixture", "version": GatewayClient.version
        ])
        guard let token = result["token"] as? String else { throw GatewayError.invalidResponse }
        do {
            _ = try await client.website("http://localhost:18082", action: "transient403", token: token, body: [:])
            throw GatewayError.invalidResponse
        } catch GatewayError.status(403) { print("PASS transient HTTP 403 is not treated as credential revocation") }
        do {
            _ = try await client.website(site, action: "claim", token: String(repeating: "0", count: 64), body: [:])
            throw GatewayError.invalidResponse
        } catch GatewayError.gatewayAuth { print("PASS plugin authentication rejection classified separately") }
        let models = try await client.models(base, key: "fixture-key")
        guard models.contains("fixture") else { throw GatewayError.invalidResponse }
        print("PASS native Swift URLSession pairing and mock model discovery")
        let config = UUID().uuidString.lowercased()
        _ = try await client.website(site, action: "heartbeat", token: token, body: ["protocol":1,"config":config,"ai":true,"paused":false,"phase_reporting":true])
        var processed = 0
        for _ in 0..<40 {
            let reply = try await client.website(site, action: "claim", token: token, body: [:])
            if let task = reply["task"] as? [String: Any], let descriptor = task["request"] as? [String: Any],
               let id = task["id"] as? String, let lease = task["lease"] as? String {
                let ack = try await client.website(site, action: "renew", token: token, body: ["id":id,"lease":lease,"phase":"analyzing"])
                guard ack["accepted"] as? Bool == true else { throw GatewayError.invalidResponse }
                let (status, data) = try await client.inference(base, key: "fixture-key", descriptor: descriptor)
                _ = try await client.website(site, action: "renew", token: token, body: ["id":id,"lease":lease,"phase":"reporting"])
                let completed = try await client.website(site, action: "complete", token: token, body: [
                    "id":id,"lease":lease,"status":status,"data":data,"ms":10
                ])
                guard completed["accepted"] as? Bool == true else { throw GatewayError.invalidResponse }
                print("PASS native Swift Gateway claim and result delivery \(processed + 1)")
                processed += 1
                if processed == 2 { return }
            }
            try await Task.sleep(nanoseconds: 1_000_000_000)
        }
        throw GatewayError.invalidResponse
    }
}
