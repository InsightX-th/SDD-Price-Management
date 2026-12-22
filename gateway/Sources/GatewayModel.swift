import Foundation
import SwiftUI
import ServiceManagement

@MainActor
final class GatewayModel: ObservableObject {
    @Published var site: String
    @Published var apiURL: String
    @Published var pairCode = ""
    @Published var apiKey = ""
    @Published var paired: Bool
    @Published var configured: Bool
    @Published var online = false
    @Published var aiOnline = false
    @Published var paused = false
    @Published var activeJob: String?
    @Published var activePhase = ""
    @Published var startedAt: Date?
    @Published var workerIssue = ""
    @Published var pageProgress: Double?
    @Published var selectedModel = ""
    @Published var availableModels: [String] = []
    @Published var busy = false
    @Published var claiming = false
    @Published var message = ""
    @Published var error = false
    @Published var loginEnabled = false
    @Published var processed = 0
    @Published var failed = 0
    @Published var events: [String] = []
    @Published var updatedAt: Date?
    private let defaults = UserDefaults.standard
    private let secrets = SecretStore()
    private let client = GatewayClient()
    private var loop: Task<Void, Never>?
    private var token: String?
    private var localKey: String?
    private var configID: String
    private var savedURL: String
    private var lastProbe = Date.distantPast
    private var taskPhase = ""

    init() {
        site = defaults.string(forKey: "site") ?? "https://sounddd.shop"
        savedURL = defaults.string(forKey: "apiURL") ?? "http://172.16.84.14:20128/v1"
        apiURL = savedURL
        token = secrets.read("gateway-token")
        localKey = secrets.read("local-ai-key")
        configID = defaults.string(forKey: "configID") ?? ""
        paired = token != nil
        configured = localKey != nil && !configID.isEmpty
        loginEnabled = SMAppService.mainApp.status == .enabled
        if paired { start() }
    }
    var title: String {
        if !paired { return "ยังไม่เชื่อมต่อ" }
        if paused { return "พักการทำงาน" }
        if activeJob != nil { return "กำลังประมวลผล" }
        if online && aiOnline && workerIssue.isEmpty { return "พร้อมใช้งาน" }
        if !workerIssue.isEmpty { return "ตรวจการเชื่อมต่อเว็บไซต์" }
        return "รอการเชื่อมต่อ"
    }
    var symbol: String {
        if activeJob != nil { return "arrow.triangle.2.circlepath.circle.fill" }
        if online && aiOnline && !paused && workerIssue.isEmpty { return "checkmark.circle.fill" }
        return "circle.dashed"
    }
    var tint: Color {
        if paused { return .orange }
        if activeJob != nil { return .blue }
        return online && aiOnline && workerIssue.isEmpty ? .green : paired ? .orange : .secondary
    }
    private func report(_ text: String, error: Bool = false) {
        message = text; self.error = error
        let time = Date().formatted(date: .omitted, time: .shortened)
        events.insert("\(time) · \(text)", at: 0)
        if events.count > 50 { events.removeLast() }
    }
    func pair() async {
        guard !busy, !paired else { return }
        busy = true; defer { busy = false }
        do {
            let url = try GatewayClient.validURL(site, production: true)
            let code = pairCode.filter { $0.isHexDigit }.uppercased()
            guard code.count == 24 else { throw GatewayError.invalidCode }
            let result = try await client.website(url.absoluteString, action: "pair", token: nil,
                body: ["code": code, "protocol": GatewayClient.protocolVersion, "version": GatewayClient.version,
                       "name": Host.current().localizedName ?? "Mac"])
            guard let credential = result["token"] as? String, credential.count == 64 else { throw GatewayError.invalidResponse }
            try secrets.save(credential, as: "gateway-token")
            token = credential; defaults.set(url.absoluteString, forKey: "site")
            site = url.absoluteString; pairCode = ""; paired = true
            report("เชื่อมต่อเว็บไซต์แล้ว"); start()
        } catch { report("เชื่อมต่อไม่สำเร็จ · \(error.localizedDescription)", error: true) }
    }
    func saveAI() async {
        guard !busy, !claiming, activeJob == nil else { return }
        busy = true; defer { busy = false }
        let wasPaused = paused
        paused = true
        defer { paused = wasPaused }
        do {
            let url = try GatewayClient.validURL(apiURL, production: false)
            let newURL = url.absoluteString
            let entered = apiKey.trimmingCharacters(in: .whitespacesAndNewlines)
            guard !entered.contains("\n"), !entered.contains("\r") else { throw GatewayError.credentials }
            guard let key = entered.isEmpty && newURL == savedURL ? localKey : (entered.isEmpty ? nil : entered) else { throw GatewayError.missingKey }
            let models = try await client.models(newURL, key: key)
            guard !models.isEmpty else { throw GatewayError.invalidResponse }
            try secrets.save(key, as: "local-ai-key")
            let changed = savedURL != newURL || configID.isEmpty
            localKey = key; savedURL = newURL; apiURL = newURL; apiKey = ""
            if changed { configID = UUID().uuidString.lowercased() }
            defaults.set(savedURL, forKey: "apiURL"); defaults.set(configID, forKey: "configID")
            availableModels = models; configured = true; aiOnline = true; lastProbe = Date()
            report("เชื่อมต่อ Local AI สำเร็จ · พบ \(models.count) โมเดล")
            paused = wasPaused
            if paired { try? await heartbeat() }
        } catch { report("ทดสอบ Local AI ไม่สำเร็จ · \(error.localizedDescription)", error: true) }
    }
    func setLogin(_ enabled: Bool) {
        do {
            if enabled { try SMAppService.mainApp.register() }
            else { try SMAppService.mainApp.unregister() }
            loginEnabled = SMAppService.mainApp.status == .enabled
            if enabled && !loginEnabled { report("กรุณาอนุญาตใน System Settings → Login Items") }
        } catch { report("ตั้งค่าเปิดอัตโนมัติไม่สำเร็จ · \(error.localizedDescription)", error: true) }
    }
    func disconnect() {
        guard activeJob == nil && !busy && !claiming else { return }
        loop?.cancel(); loop = nil
        secrets.remove("gateway-token"); token = nil
        paired = false; online = false; paused = false; workerIssue = ""
        report("ยกเลิกการเชื่อมต่อบน Mac แล้ว กรุณายกเลิกอุปกรณ์ที่เว็บไซต์ก่อนจับคู่ใหม่")
    }
    func togglePause() {
        paused.toggle()
        report(paused ? "พักการรับงานใหม่" : "กลับมารับงานใหม่แล้ว")
    }
    func reconnect() {
        guard paired && !claiming && activeJob == nil && !busy else { return }
        loop?.cancel(); loop = nil; start()
    }
    private func issue(_ error: Error) -> String {
        if let error = error as? URLError { return error.code == .timedOut ? "timeout" : "network" }
        if let error = error as? GatewayError {
            switch error {
            case .status(let code): return "http_\(code)"
            case .gatewayAuth: return "auth"
            default: return "invalid"
            }
        }
        return "invalid"
    }
    private func start() {
        guard loop == nil else { return }
        loop = Task { [weak self] in await self?.runLoop() }
    }
    private func heartbeat() async throws {
        guard let token else { throw GatewayError.credentials }
        let result = try await client.website(site, action: "heartbeat", token: token,
            body: ["protocol": GatewayClient.protocolVersion, "config": configured ? configID : "", "ai": aiOnline, "paused": paused,
                   "phase_reporting": true, "worker_issue": workerIssue, "version": GatewayClient.version])
        online = true; updatedAt = Date()
        selectedModel = result["model"] as? String ?? ""
    }
    private func probe() async {
        guard configured, let key = localKey, Date().timeIntervalSince(lastProbe) > (aiOnline ? 60 : 15), !busy else { return }
        lastProbe = Date()
        do { availableModels = try await client.models(savedURL, key: key); aiOnline = !availableModels.isEmpty }
        catch { if aiOnline { report("Local AI ขาดการเชื่อมต่อ", error: true) }; aiOnline = false }
    }
    private func runLoop() async {
        while !Task.isCancelled, let token {
            do {
                await probe()
                try await heartbeat()
                if configured && !paused && !busy {
                    claiming = true
                    let result: [String: Any]
                    do { result = try await client.website(site, action: "claim", token: token, body: [:]) }
                    catch { claiming = false; throw error }
                    claiming = false
                    if !workerIssue.isEmpty { workerIssue = ""; report("กลับมารับคิวเว็บไซต์ได้แล้ว") }
                    if let task = result["task"] as? [String: Any], !Task.isCancelled {
                        await process(task, token: token)
                        continue
                    }
                }
                try await Task.sleep(nanoseconds: 15_000_000_000)
            } catch {
                if Task.isCancelled { return }
                let nextIssue = issue(error)
                if workerIssue != nextIssue {
                    report("ติดต่อคิวเว็บไซต์ไม่สำเร็จ · \(error.localizedDescription) · จะลองใหม่อัตโนมัติ", error: true)
                }
                workerIssue = nextIssue; online = false
                // Transient HTTP failures must not leave the worker permanently stopped.
                let delay: UInt64 = nextIssue == "auth" ? 60 : 15
                try? await Task.sleep(nanoseconds: delay * 1_000_000_000)
            }
        }
    }
    private func process(_ task: [String: Any], token: String) async {
        guard let id = task["id"] as? String, let lease = task["lease"] as? String,
              let descriptor = task["request"] as? [String: Any], let key = localKey else { return }
        let kind = task["kind"] as? String ?? "import"
        activeJob = kind == "import" ? "อ่านเอกสารราคา" : "ทดสอบ \(kind)"
        if let display = descriptor["display"] as? [String: Any],
           let name = display["name"] as? String, let page = display["page"] as? Int,
           let total = display["total"] as? Int, total > 0 {
            activeJob = "\(name) · หน้า \(page) / \(total)"
            pageProgress = Double(page - 1) / Double(total)
            if let chunk = display["chunk"] as? Int, let chunks = display["chunks"] as? Int, chunks > 1 {
                activeJob = "\(name) · หน้า \(page)/\(total) · ช่วง \(chunk)/\(chunks)"
                pageProgress = (Double(page - 1) + Double(chunk - 1) / Double(chunks)) / Double(total)
            }
        }
        activePhase = "กำลังยืนยันรับงาน"; startedAt = Date()
        defer { activeJob = nil; pageProgress = nil; activePhase = ""; startedAt = nil; taskPhase = "" }
        let identity: [String: Any] = ["id": id, "lease": lease]
        do {
            let ack = try await client.website(site, action: "renew", token: token, body: identity.merging(["phase":"analyzing"]) { _, new in new })
            guard ack["accepted"] as? Bool == true else { report("งานหมดอายุหรือถูกยกเลิก"); return }
        } catch {
            workerIssue = issue(error); online = false
            report("ยืนยันรับงานไม่สำเร็จ · \(error.localizedDescription)", error: true)
            return
        }
        activePhase = "DGX Spark กำลังวิเคราะห์"
        let inference = Task { try await client.inference(savedURL, key: key, descriptor: descriptor) }
        taskPhase = "analyzing"
        let renewal = Task { [weak self] in
            while !Task.isCancelled {
                try? await Task.sleep(nanoseconds: 30_000_000_000)
                guard !Task.isCancelled, let self else { return }
                do {
                    try await self.heartbeat()
                    let response = try await self.client.website(self.site, action: "renew", token: token, body: identity.merging(["phase":self.taskPhase]) { _, new in new })
                    if response["accepted"] as? Bool == false { inference.cancel(); return }
                } catch { self.online = false; self.workerIssue = self.issue(error) }
            }
        }
        defer { renewal.cancel(); inference.cancel() }
        let started = Date()
        var body = identity
        var action = "complete"
        var inferenceOK = false
        do {
            let (status, result) = try await inference.value
            body["status"] = status; body["data"] = result
            body["ms"] = Int(Date().timeIntervalSince(started) * 1000)
            inferenceOK = status == 200
            // HTTP replies prove the local endpoint was reached; server-side backoff handles busy inference.
            aiOnline = ![401,403].contains(status)
        } catch {
            action = "fail"
            if let urlError = error as? URLError {
                if urlError.code != .timedOut { aiOnline = false }
                body["reason"] = urlError.code == .timedOut ? "timeout" : "network"
            } else if let issue = error as? GatewayError, case .tooLarge = issue {
                body["reason"] = "size"
            } else { body["reason"] = "invalid" }
        }
        taskPhase = "reporting"; activePhase = "กำลังส่งผลกลับเว็บไซต์"
        // Report this phase before posting the potentially large result.
        if let ack = try? await client.website(site, action: "renew", token: token, body: identity.merging(["phase":self.taskPhase]) { _, new in new }),
           ack["accepted"] as? Bool == false { report("งานหมดอายุหรือถูกยกเลิก"); return }
        // Retain the result only in memory. Re-sending a completed lease is idempotent.
        for attempt in 0..<3 {
            if Task.isCancelled { return }
            do {
                let response = try await client.website(site, action: action, token: token, body: body)
                if response["accepted"] as? Bool == true {
                    if inferenceOK { processed += 1; report("ส่งผล AI กลับเว็บไซต์แล้ว") }
                    else {
                        failed += 1
                        let reason = body["status"] as? Int
                        let detail = reason.map { "HTTP \($0)" } ?? ({
                            switch body["reason"] as? String {
                            case "timeout": return "AI ตอบกลับเกินเวลา"
                            case "network": return "เครือข่าย Local AI ขาดการเชื่อมต่อ"
                            case "size": return "ผลตอบกลับมีขนาดเกินกำหนด"
                            default: return "รูปแบบผลตอบกลับ AI ไม่ถูกต้อง"
                            }
                        }())
                        report("แจ้งปัญหา AI · \(detail)", error: true)
                    }
                } else { report("งานหมดอายุหรือถูกยกเลิก") }
                online = true; workerIssue = ""; return
            } catch {
                online = false; workerIssue = issue(error)
                if attempt < 2 { try? await Task.sleep(nanoseconds: 2_000_000_000) }
            }
        }
        failed += 1; report("ส่งผลกลับไม่ได้ เว็บไซต์จะเรียกงานใหม่เมื่อหมดเวลาจอง", error: true)
    }
}
