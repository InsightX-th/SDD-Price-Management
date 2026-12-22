import SwiftUI
import AppKit

@main
struct SoundDDAIGatewayApp: App {
    @StateObject private var model = GatewayModel()
    var body: some Scene {
        Window("SoundDD AI Gateway", id: "main") {
            Dashboard(model: model).frame(minWidth: 580, minHeight: 660)
        }.defaultSize(width: 660, height: 760)
        MenuBarExtra {
            MenuPanel(model: model)
        } label: {
            Image(systemName: model.symbol)
                .accessibilityLabel("SoundDD AI Gateway · \(model.title)")
        }.menuBarExtraStyle(.window)
    }
}

struct StatusDot: View {
    let label: String
    let online: Bool
    var body: some View {
        HStack(spacing: 7) {
            Circle().fill(online ? Color.green : Color.secondary).frame(width: 9, height: 9)
            Text(label).font(.subheadline)
            Spacer()
            Text(online ? "เชื่อมต่อแล้ว" : "ยังไม่พร้อม").font(.subheadline).foregroundStyle(.secondary)
        }
        .accessibilityElement(children: .combine)
    }
}

struct Dashboard: View {
    @ObservedObject var model: GatewayModel
    @State private var showDisconnect = false
    @State private var showHistory = false
    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 16) {
                HStack(alignment: .center, spacing: 12) {
                    Image(systemName: "point.3.connected.trianglepath.dotted")
                        .font(.system(size: 30, weight: .semibold))
                        .foregroundStyle(Color.blue)
                        .frame(width: 55, height: 55)
                        .background(Color.blue.opacity(0.10), in: RoundedRectangle(cornerRadius: 14))
                    VStack(alignment: .leading, spacing: 3) {
                        Text("SoundDD AI Gateway").font(.title2.bold())
                        Text("Stock & Price · \(GatewayClient.version)").font(.caption).foregroundStyle(.secondary)
                    }
                    Spacer()
                    Label(model.title, systemImage: model.symbol)
                        .font(.subheadline.weight(.semibold)).foregroundStyle(model.tint)
                }
                if model.paired {
                    card {
                        HStack { Text("สถานะการเชื่อมต่อ").font(.headline); Spacer()
                            if let date = model.updatedAt { Text(date, style: .relative).font(.caption).foregroundStyle(.secondary) }
                        }
                        StatusDot(label: "เว็บไซต์", online: model.online)
                        StatusDot(label: "Local AI", online: model.aiOnline)
                        if !model.selectedModel.isEmpty {
                            LabeledContent("โมเดล AI", value: model.selectedModel).font(.caption)
                        }
                        if let active = model.activeJob {
                            HStack { ProgressView().controlSize(.small); Text(active).font(.subheadline).lineLimit(2); Spacer() }
                            HStack { Text(model.activePhase).font(.caption); Spacer()
                                if let started = model.startedAt { Text(started, style: .timer).monospacedDigit().font(.caption) }
                            }.foregroundStyle(.secondary)
                            if let progress = model.pageProgress { ProgressView(value: progress).accessibilityLabel("ความคืบหน้าเอกสาร") }
                        }
                        HStack {
                            stat("ส่งผลแล้ว", value: model.processed, color: .green)
                            stat("พบปัญหา", value: model.failed, color: .orange)
                        }
                        HStack {
                            Button(model.paused ? "รับงานต่อ" : "พักการรับงาน", action: model.togglePause)
                            if !model.online || !model.workerIssue.isEmpty {
                                Button("ลองเชื่อมต่ออีกครั้ง", action: model.reconnect).disabled(model.activeJob != nil || model.busy || model.claiming)
                            }
                            Spacer()
                            Button("เปิดเว็บไซต์") {
                                if let url = try? GatewayClient.validURL(model.site, production: true) {
                                    NSWorkspace.shared.open(url.appendingPathComponent("wp-admin/admin.php").withQuery("page=sdd-stock-price&ai=settings"))
                                }
                            }
                        }
                    }
                }
                card {
                    Text("1. เชื่อมต่อเว็บไซต์").font(.headline)
                    Text("สร้างรหัสเชื่อมต่อจากหน้าตั้งค่า AI ของ Stock & Price").font(.subheadline).foregroundStyle(.secondary)
                    field("เว็บไซต์") { TextField("https://sounddd.shop", text: $model.site).disabled(model.paired) }
                    if !model.paired {
                        field("Pairing Code") { TextField("รหัส 24 ตัวอักษร", text: $model.pairCode).textContentType(.oneTimeCode) }
                        HStack {
                            Button("วางข้อมูลเชื่อมต่อ") {
                                if let clipboard = NSPasteboard.general.string(forType: .string) {
                                    if let data = clipboard.data(using: .utf8),
                                       let pair = try? JSONSerialization.jsonObject(with: data) as? [String: String],
                                       let site = pair["site"], let code = pair["code"] {
                                        model.site = site; model.pairCode = code
                                    } else { model.pairCode = clipboard }
                                }
                            }.disabled(model.busy)
                            Spacer()
                            Button { Task { await model.pair() } } label: {
                                Label("เชื่อมต่อเว็บไซต์", systemImage: "link")
                            }.buttonStyle(.borderedProminent).disabled(model.busy || model.pairCode.isEmpty)
                        }
                    } else {
                        HStack {
                            Label("จับคู่อุปกรณ์แล้ว", systemImage: "checkmark.circle.fill").foregroundStyle(.green)
                            Spacer()
                            Button("ยกเลิกการเชื่อมต่อ", role: .destructive) { showDisconnect = true }
                                .disabled(model.activeJob != nil || model.busy || model.claiming)
                        }
                    }
                }
                card {
                    Text("2. ตั้งค่า Local AI").font(.headline)
                    Text("กรอก URL และ API Key ของ DGX Spark บนเครื่องนี้").font(.subheadline).foregroundStyle(.secondary)
                    field("API Base URL") { TextField("http://172.16.84.14:20128/v1", text: $model.apiURL) }
                    field("API Key") { SecureField(model.configured ? "บันทึกไว้ใน Keychain แล้ว" : "API Key", text: $model.apiKey) }
                    if !model.availableModels.isEmpty {
                        Text("พบ \(model.availableModels.count) โมเดล · เลือก Model ID ในปลั๊กอิน")
                            .font(.caption).foregroundStyle(.secondary)
                    }
                    Button { Task { await model.saveAI() } } label: {
                        Label(model.configured ? "ทดสอบและบันทึก" : "ทดสอบและเริ่มใช้งาน", systemImage: "checkmark.shield")
                    }.buttonStyle(.borderedProminent).disabled(model.busy || model.claiming || model.activeJob != nil || model.apiURL.isEmpty || (!model.configured && model.apiKey.isEmpty))
                }
                Toggle("เปิดอัตโนมัติเมื่อเข้าสู่ระบบ Mac", isOn: Binding(get: { model.loginEnabled }, set: model.setLogin))
                    .toggleStyle(.switch).disabled(!model.paired || !model.configured)
                if model.busy { ProgressView("กำลังเชื่อมต่อ…").controlSize(.small) }
                if !model.message.isEmpty {
                    Label(model.message, systemImage: model.error ? "exclamationmark.triangle" : "checkmark.circle")
                        .font(.subheadline).foregroundStyle(model.error ? Color.orange : Color.secondary)
                        .fixedSize(horizontal: false, vertical: true)
                }
                DisclosureGroup("ประวัติการทำงาน (เซสชันนี้)", isExpanded: $showHistory) {
                    if model.events.isEmpty { Text("ยังไม่มีรายการ").font(.caption).foregroundStyle(.secondary) }
                    ForEach(Array(model.events.enumerated()), id: \.offset) { _, event in
                        Text(event).font(.caption).frame(maxWidth: .infinity, alignment: .leading).padding(.vertical, 4)
                    }
                }
                Text("ปิดหน้าต่างได้ตามปกติ Gateway จะรับงานผ่านไอคอนบน Menu Bar ขณะที่ Mac เปิดอยู่และเข้าสู่ระบบ")
                    .font(.caption).foregroundStyle(.secondary)
            }.padding(22)
        }
        .confirmationDialog("ยกเลิกการเชื่อมต่อ Gateway บน Mac?", isPresented: $showDisconnect, titleVisibility: .visible) {
            Button("ยกเลิกการเชื่อมต่อ", role: .destructive, action: model.disconnect)
            Button("กลับ", role: .cancel) {}
        } message: { Text("เปิดหน้าตั้งค่า AI บนเว็บไซต์เพื่อยกเลิกอุปกรณ์เดิมก่อนจับคู่ใหม่") }
    }
    private func card<Content: View>(@ViewBuilder _ content: () -> Content) -> some View {
        VStack(alignment: .leading, spacing: 13, content: content)
            .padding(18).frame(maxWidth: .infinity, alignment: .leading)
            .background(.background, in: RoundedRectangle(cornerRadius: 12))
            .overlay(RoundedRectangle(cornerRadius: 12).strokeBorder(Color.secondary.opacity(0.18)))
    }
    private func field<Content: View>(_ title: String, @ViewBuilder _ content: () -> Content) -> some View {
        VStack(alignment: .leading, spacing: 5) {
            Text(title).font(.subheadline.weight(.medium))
            content().textFieldStyle(.roundedBorder).accessibilityLabel(title)
        }
    }
    private func stat(_ label: String, value: Int, color: Color) -> some View {
        VStack(alignment: .leading, spacing: 3) {
            Text(value.formatted()).font(.title2.weight(.semibold)).foregroundStyle(color)
            Text(label).font(.caption).foregroundStyle(.secondary)
        }.frame(maxWidth: .infinity, alignment: .leading).padding(12)
            .background(color.opacity(0.08), in: RoundedRectangle(cornerRadius: 8))
    }
}

struct MenuPanel: View {
    @ObservedObject var model: GatewayModel
    @Environment(\.openWindow) private var openWindow
    var body: some View {
        VStack(alignment: .leading, spacing: 12) {
            Label("SoundDD AI Gateway", systemImage: model.symbol).font(.headline).foregroundStyle(model.tint)
            Text(model.title).font(.caption).foregroundStyle(.secondary)
            Divider()
            StatusDot(label: "Production", online: model.online)
            StatusDot(label: "Local AI", online: model.aiOnline)
            if let job = model.activeJob { HStack { ProgressView().controlSize(.small); Text(job).font(.caption) }; Text(model.activePhase).font(.caption).foregroundStyle(.secondary) }
            Divider()
            Button("เปิดหน้าจัดการ") { openWindow(id: "main"); NSApp.activate(ignoringOtherApps: true) }
                .buttonStyle(.borderedProminent)
            if model.paired { Button(model.paused ? "รับงานต่อ" : "พักการรับงาน", action: model.togglePause) }
            Button("ออกจากโปรแกรม") { NSApp.terminate(nil) }
        }.padding(18).frame(width: 300)
    }
}

extension URL {
    func withQuery(_ query: String) -> URL {
        var components = URLComponents(url: self, resolvingAgainstBaseURL: false)!
        components.percentEncodedQuery = query
        return components.url ?? self
    }
}
