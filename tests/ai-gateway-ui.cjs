const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");
const path = require("node:path");
const source = fs.readFileSync(path.join(__dirname, "../assets/ai.js"), "utf8")
  .replace("  window.SDDAI = function", "  globalThis.components={Settings,Upload,GatewayProgress,pdfTextRows,PriceItems,Review,sourceRowBox};\n  window.SDDAI = function");
function render(component, values, props={}, refs=[]) {
  let index = 0;
  const h = (type, props, ...children) => ({ type, props: props || {}, children: children.flat(Infinity) });
  const context = vm.createContext({ window: {}, wp: { element: {
    createElement: h, useState: (v) => {
      const slot = index++;
      if (!(slot in values)) values[slot] = v;
      return [values[slot], next => {
        values[slot] = typeof next === "function" ? next(values[slot]) : next;
      }];
    },
    useEffect: () => {}, useRef: (v) => refs[index++] ??= { current: v }, Fragment: "fragment"
  }}, Date, Intl, URL, URLSearchParams, TextEncoder, performance, clearTimeout });
  vm.runInContext(source, context);
  if (component === "pdfTextRows") return context.components[component](props.items,props.viewport,props.boxes);
  if (component === "sourceRowBox") return context.components[component](props.src,props.row,props.recovered);
  return context.components[component]({api: async () => {}, run: () => {}, busy: false, cfg: {}, ...props});
}
const nodes = tree => !tree || typeof tree !== "object" ? [] : [tree, ...tree.children.flatMap(nodes)];
const text = tree => !tree ? "" : typeof tree === "object" ? tree.children.map(text).join(" ") : String(tree);
const settings = { enabled: true, transport: "gateway", model: "fixture", has_key: false, ocr: true };
const state = { paired: true, online: true, ready: true, ai_online: true, name: "Test Mac", download: "/gateway.dmg", history: [] };
test("Bundle matches require an explicit base price confirmation before review", async () => {
  const product = { id:90159, name:"BOSE L1 PRO8", sku:"BOSE-L1-PRO8", bundle:"individual",
    current:"55000", base:{regular_price:"55000",sale_price:"",sale_dates:"|"} };
  const row = {model:product.name,sku:product.sku,kind:"fixed",price:"50000",state:"draft",product};
  const job = {id:"fixture",mode:"regular",rows:[row],pages:[{state:"ok"}]};
  let saved;
  const values=[], refs=[];
  const view = () => render("Review", values, {
    job, cfg:{canApprovePrices:true}, run:task=>task(), open:()=>{}, api:async (path,input)=>{
      saved=input;
      return {...job,rows:[{...row,state:"reviewed"}]};
    }
  }, refs);
  const button = () => nodes(view()).find(node=>node.type==="button" && text(node)==="ยืนยันรายการนี้");
  assert.match(text(view()),/ส่วนประกอบที่คิดราคาแยก/);
  assert.ok(nodes(view()).some(node=>node.props.className==="ai-price" && !node.props.disabled));
  assert.equal(button().props.disabled,true);
  const label=nodes(view()).find(node=>node.props.className==="ai-kind-confirm");
  label.children[0].props.onChange({target:{checked:true}});
  assert.equal(button().props.disabled,false);
  await button().props.onClick();
  assert.equal(saved.product,product.id);
  assert.equal(saved.confirm_match,true);
  assert.equal(saved.expected_product.bundle,"individual");
  assert.equal(saved.review,true);
});
test("Review advances in table order, including unmatched rows, without wrapping", async () => {
  const rows = ["A", "B", "C"].map((model, index) => ({
    model, sku: model, state: "draft", kind: "fixed", price: "100",
    product: index === 1 ? [] : {id:index+1, name:model, sku:model, current:"90", base:{regular_price:"90",sale_dates:"|"}}
  }));
  let job = {id:"fixture", mode:"temporary", rows, pages:[{state:"ok"}]};
  const values = [], refs = [];
  const view = () => render("Review", values, {
    job, run: task => task(), open: result => { job = result; },
    api: async (path, input) => {
      const current = Number(path.split("/").pop());
      return {...job, rows:job.rows.map((row, index) => index === current ?
        {...row, state: input.skip ? "skip" : "reviewed", skip_reason:input.skip_reason} : row)};
    }
  }, refs);
  const button = label => nodes(view()).find(n => n.type === "button" && text(n) === label);
  const active = () => nodes(view()).find(n => n.type === "tr" && n.props["aria-current"] === "true");
  await button("ยืนยันรายการนี้และไปต่อ").props.onClick();
  assert.match(text(active()), /แถว 2 · B/);
  await button("ข้าม · ไม่มีสินค้าในระบบ").props.onClick();
  assert.equal(job.rows[1].skip_reason,"missing_product");
  assert.match(text(active()), /แถว 3 · C/);
  await button("ยืนยันรายการนี้").props.onClick();
  assert.match(text(active()), /แถว 3 · C/);
});
test("T28 exact price table differences use amounts, including negative, zero and 15-digit values",()=>{
  const items=[
    ["1000","1100"],["1000","800"],["1000","1000"],["999999999999998","999999999999999"]
  ].map(([before,after],i)=>({product_id:i+1,name:"Fixture "+i,sku:"SKU"+i,field:"regular_price",base:{regular_price:before,sale_price:""},target:{regular_price:after,sale_price:""},current:{regular_price:before},selling_before:before,selling_after:after}));
  const tree=render("PriceItems",[],{items});
  const numeric=nodes(tree).filter(node=>node.type==="td"&&node.props.className?.includes("ai-price-number")).map(text);
  assert.deepEqual(numeric,["1,000.00","1,100.00","+100.00","1,000.00","800.00","−200.00","1,000.00","1,000.00","0.00","999,999,999,999,998.00","999,999,999,999,999.00","+1.00"]);
  assert.doesNotMatch(numeric.join(" "),/%/);
});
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
test("Direct preview preserves the model list and diagnoses JSON without marking the model ready", async () => {
  const values = [{ ...settings, transport: "direct", has_key: true, ocr: false }];
  const refs = [], calls = [];
  const api = async (path, input) => {
    calls.push([path, input.model, input.test]);
    if (input.test === "connection") return { ok: true, models: ["fixture", "candidate"] };
    if (input.test === "json") return { ok: false, status: 400, message: "HTTP 400" };
    return { ok: true, message: "ผ่าน" };
  };
  const view = () => render("Settings", values, { api, run: task => task() }, refs);
  const button = label => nodes(view()).find(n => n.type === "button" && text(n) === label);
  await button("Test Connection").props.onClick();
  assert.doesNotMatch(text(view()), /พร้อมนำเข้าราคา/);
  nodes(view()).find(n => n.type === "select" && n.props.value === "fixture").props.onChange({target:{value:"candidate"}});
  assert.match(text(view()), /candidate/);
  assert.equal(button("ทดสอบโมเดลที่เลือก").props.disabled, false);
  await button("ทดสอบโมเดลที่เลือก").props.onClick();
  assert.deepEqual(calls.slice(1).map(c => c[2]), ["model", "vision", "json", "json_plain", "document"]);
  assert.ok(calls.slice(1).every(c => c[0] === "ai/test" && c[1] === "candidate"));
  assert.match(text(view()), /ได้ JSON ถูกต้อง/);
  assert.doesNotMatch(text(view()), /พร้อมนำเข้าราคา|ผ่านทุกขั้นตอน/);
});
test("Gateway readiness requires extraction and the selected input mode", () => {
  const passed = { ok: true, message: "ผ่าน" };
  const results = { model: passed, json: passed, ocr: passed };
  const view = config => text(render("Settings", [config, state, null, false, false, "", results]));
  assert.match(view(settings), /พร้อมนำเข้าราคา/);
  assert.doesNotMatch(view({ ...settings, ocr: false }), /พร้อมนำเข้าราคา/);
  results.document = passed;
  assert.doesNotMatch(view({ ...settings, ocr: false }), /พร้อมนำเข้าราคา/);
  results.vision = passed;
  assert.match(view({ ...settings, ocr: false }), /พร้อมนำเข้าราคา/);
});

test("progress shows actual current file, page, elapsed and individual states", () => {
  const job={name:"Vendor.pdf",done:1,pages:[{name:"Vendor.pdf",number:1,state:"ok",count:2},
    {name:"Vendor.pdf",number:2,state:"pending"},{name:"Vendor.pdf",number:3,state:"pending"}],
    rows:[{},{}],gateway:{stage:"analyzing",attempt:1,max_attempts:4,claimed_at:100,server_time:168,timeout:120,last_seen:160}};
  const tree=render("GatewayProgress",[],{job});
  assert.match(text(tree),/DGX Spark กำลังวิเคราะห์/);
  assert.match(text(tree),/หน้า 2 · ลำดับ 2 จาก 3/);
  assert.match(text(tree),/1 นาที 8 วินาที/);
  assert.equal(nodes(tree).filter(n=>n.type==="li").length,3);
});
test("Direct progress displays actual page, current file, status and result counts without Gateway-only claims",()=>{
  const job={name:"Thai price list.xlsx",done:1,pages:[{name:"first.csv",number:1,state:"ok",count:2},{name:"second.xlsx",number:3,state:"pending"},{name:"second.xlsx",number:4,state:"pending"}],rows:[{},{}],progress:{stage:"direct_analyzing",phase_at:100,server_time:108}};
  const view=render("GatewayProgress",[],{job});
  assert.match(text(view),/AI กำลังวิเคราะห์/);
  assert.match(text(view),/second.xlsx/);
  assert.match(text(view),/หน้า 3 · ลำดับ 2 จาก 3/);
  assert.match(text(view),/สถานะทุกหน้า/);
  assert.doesNotMatch(text(view),/DGX Spark|Gateway ติดต่อล่าสุด|ความพยายาม/);
  const waiting=render("GatewayProgress",[],{job:{...job,progress:{stage:"direct_queued",server_time:100}}});
  assert.match(text(waiting),/รอประมวลผลเอกสาร/);
});
test("retry countdown and actual error are distinct from processing", () => {
  const tree=render("GatewayProgress",[],{job:{name:"Price.pdf",done:0,pages:[{name:"Price.pdf",number:1,state:"pending"}],
    rows:[],gateway:{stage:"retry_wait",attempt:2,max_attempts:4,queued_at:100,server_time:160,retry_at:190,last_error:"AI ตอบกลับเกินเวลา"}}});
  assert.match(text(tree),/รอลองประมวลผลใหม่/);
  assert.match(text(tree),/2 \/ 4/);
  assert.match(text(tree),/30 วินาที/);
  assert.match(text(tree),/AI ตอบกลับเกินเวลา/);
});

test("selectable PDF price tables preserve positional row order", () => {
  const items=[];
  for (let row=0; row<8; row++) {
    items.push({str:"4,242.00",transform:[1,0,0,12,260,500-row*20],height:12});
    items.push({str:"Speaker Model XYZ "+row,transform:[1,0,0,12,40,500-row*20],height:12});
  }
  const boxes=[];
  const viewport={width:600,height:800,convertToViewportRectangle:([x,y,right,top])=>[x,800-y,right,800-top]};
  const result=render("pdfTextRows",[],{items:items.map(item=>({...item,width:60})),viewport,boxes});
  assert.equal(boxes.length,8);
  assert.ok(boxes[0][1]<boxes[1][1] && boxes[0][2]>0.45);
  assert.equal(result.split("\n")[0],"Speaker Model XYZ 0  4,242.00");
  assert.equal(result.split("\n").length,8);
});
test("preview follows the source line and refuses ambiguous matches in older images",()=>{
  const box=[0.1,0.2,0.8,0.03];
  const src={image:"fixture",ocr:"SKU\r\n40151  Speaker  18,490",line_boxes:[null,box]};
  const row={line:2,sku:"40151"};
  assert.equal(render("sourceRowBox",[],{src,row}),box);
  assert.equal(render("sourceRowBox",[],{src,row:{line:2,sku:"40152"}}),null);
  const legacy={image:"fixture",ocr:src.ocr};
  const recovered=[{text:"40151 Speaker 18,490",box}];
  assert.equal(render("sourceRowBox",[],{src:legacy,row,recovered}),box);
  assert.equal(render("sourceRowBox",[],{src:legacy,row,recovered:[...recovered,...recovered]}),null);
});
test("sparse text layer falls back to OCR",()=>{
  assert.equal(render("pdfTextRows",[],{items:[{str:"Vendor price list 2027",transform:[1,0,0,12,40,500],height:12}]}),"");
});
test("chunk status displays current sub-range before any full page finishes",()=>{
  const tree=render("GatewayProgress",[],{job:{name:"Dense.pdf",done:0,pages:[{name:"Dense.pdf",number:1,state:"pending",chunk_total:3,chunk_done:1}],
    rows:[],gateway:{stage:"analyzing",attempt:1,max_attempts:4,claimed_at:100,server_time:120,chunk_total:3,chunk_done:1,chunk_from:11,chunk_to:20}}});
  assert.match(text(tree),/ช่วงข้อมูล 2 \/ 3/);
  assert.match(text(tree),/11–20/);
});

test("verified PDF table processing displays a local table stage rather than missing Gateway",()=>{
  const tree=render("GatewayProgress",[],{job:{name:"Retail.pdf",done:0,pages:[{name:"Retail.pdf",number:1,state:"pending",method:"pdf_retail",text_source:"pdf_text"}],
    rows:[],gateway:{stage:"structured_table",state:"local",server_time:120}}});
  assert.match(text(tree),/อ่านตาราง PDF โดยตรง/);
  assert.match(text(tree),/Text Layer/);
  assert.doesNotMatch(text(tree),/รอ Gateway รับงาน/);
});
