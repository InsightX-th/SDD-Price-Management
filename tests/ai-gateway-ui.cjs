const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");
const path = require("node:path");
const source = fs.readFileSync(path.join(__dirname, "../assets/ai.js"), "utf8")
  .replace("  window.SDDAI = function", "  globalThis.components={Settings,Upload};\n  window.SDDAI = function");
function render(component, values) {
  let index = 0;
  const h = (type, props, ...children) => ({ type, props: props || {}, children: children.flat(Infinity) });
  const context = vm.createContext({ window: {}, wp: { element: {
    createElement: h, useState: (v) => [index < values.length ? values[index++] : v, () => {}],
    useEffect: () => {}, useRef: (v) => ({ current: v }), Fragment: "fragment"
  }}, Date, Intl, URL, URLSearchParams });
  vm.runInContext(source, context);
  return context.components[component]({api: async () => {}, run: () => {}, busy: false, cfg: {}});
}
const nodes = tree => !tree || typeof tree !== "object" ? [] : [tree, ...tree.children.flatMap(nodes)];
const text = tree => !tree ? "" : typeof tree === "object" ? tree.children.map(text).join(" ") : String(tree);
const settings = { enabled: true, transport: "gateway", model: "fixture", has_key: false, ocr: true };
const state = { paired: true, online: true, ready: true, ai_online: true, name: "Test Mac", download: "/gateway.dmg", history: [] };
test("Gateway settings hide direct API credentials and expose download and connection status", () => {
  const tree = render("Settings", [settings, state, null, false, false, "", {}, false, false]);
  assert.match(text(tree), /Test Mac/);
  assert.match(text(tree), /ดาวน์โหลด Gateway/);
  assert.equal(nodes(tree).filter(node => node.type === "input" && node.props.type === "password").length, 0);
  assert.equal(nodes(tree).find(node => node.type === "button" && text(node) === "ทดสอบทั้งหมด").props.disabled, false);
});
test("offline paired Gateway preserves document submission but disables connection tests", () => {
  const offline = { ...state, online: false };
  const settingsTree = render("Settings", [settings, offline, null, false, false, "", {}, false, false]);
  assert.equal(nodes(settingsTree).find(node => node.type === "button" && text(node) === "ทดสอบทั้งหมด").props.disabled, true);
  const upload = render("Upload", [true, [], [{ name: "prices.csv" }], "temporary", true, "", false, [], [], "", offline]);
  assert.match(text(upload), /อัปโหลดได้ งานจะเริ่มเมื่อ Gateway ออนไลน์/);
  assert.equal(nodes(upload).find(node => node.type === "button" && text(node) === "วิเคราะห์ไฟล์ →").props.disabled, false);
});
test("Direct mode preserves API Key field and existing OCR tests", () => {
  const tree = render("Settings", [{ ...settings, transport: "direct", has_key: true }, null, null, false, false, "", {}, false, false]);
  assert.equal(nodes(tree).filter(node => node.type === "input" && node.props.type === "password").length, 1);
  assert.match(text(tree), /Document Extraction · OCR \+ AI/);
});
