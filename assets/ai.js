(function () {
  "use strict";
  const {
    createElement: h,
    useState: state,
    useEffect: effect,
    useRef: ref,
  } = wp.element;
  const modes = {
    temporary: "โปรชั่วคราวพร้อมคืนราคา",
    regular: "ราคาปกติ",
    permanent: "โปรถาวร",
  };
  const states = {
    draft: "รอตรวจ",
    skip: "ข้าม",
    reviewed: "ตรวจแล้ว",
    saved: "บันทึกแล้ว",
    reverted: "ย้อนกลับแล้ว",
    writing: "ตรวจผลบันทึก",
    undoing: "ตรวจผลย้อนกลับ",
    attention: "ตรวจโปร",
  };
  const stages = {
    upload: "อัปโหลดไม่ครบ",
    running: "กำลังอ่าน",
    review: "เปิดตรวจ",
    cancelled: "ยกเลิกแล้ว",
    submitted: "ส่งรายการแล้ว",
  };
  const box = (cls, ...children) =>
    h("div", { className: "ai-" + cls, ...(cls==="scroll"?{tabIndex:0,role:"region","aria-label":"ตารางข้อมูลที่เลื่อนได้"}:{}) }, ...children);
  const btn = (label, onClick, primary = false, disabled = false, props = {}) =>
    h(
      "button",
      {
        type: "button",
        className: primary ? "sdd-primary" : "",
        onClick,
        disabled,
        ...props,
      },
      label,
    );
  const note = (t) => t && h("p", { className: "ai-note" }, t);
  function priceMinor(value) {
    const raw=String(value??"").trim();
    if (!/^(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d{1,2})?$/.test(raw)) return null;
    const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(raw.replaceAll(",", ""));
    return match ? BigInt(match[1]) * 100n + BigInt((match[2] || "").padEnd(2, "0")) : null;
  }
  function formatMinor(value, signed = false) {
    if (value === null) return "—";
    const sign = value < 0n ? "−" : signed && value > 0n ? "+" : "";
    const amount = value < 0n ? -value : value;
    return sign + (amount / 100n).toLocaleString("th-TH") + "." + (amount % 100n).toString().padStart(2, "0");
  }
  const money = (value) => priceMinor(value) === null ? "—" : formatMinor(priceMinor(value)) + " ฿";
  const priceDifference = (before, after) => {
    const oldValue = priceMinor(before), newValue = priceMinor(after);
    return oldValue === null || newValue === null ? null : newValue - oldValue;
  };
  const baseline = (row, mode) => mode === "temporary" ? row.product?.current :
    (row.base || row.product?.base)?.[mode === "regular" ? "regular_price" : "sale_price"];
  function validationState(row) {
    if (row.skip_reason==="paused") return "paused";
    if (row.state==="skip") return row.skip_reason==="no_change"?"no_change":row.skip_reason==="duplicate"?"duplicate":"excluded";
    if (row.error?.includes("สินค้าซ้ำแต่ราคาต่างกัน")) return "conflict";
    if (row.error) return "error";
    if (row.warning&&["draft","reviewed"].includes(row.state)) return "warning";
    return row.state;
  }
  const validationLabels={no_change:"ไม่เปลี่ยนราคา",duplicate:"รวมรายการซ้ำ",excluded:"ไม่รวม",conflict:"ขัดแย้ง",error:"ข้อผิดพลาด",warning:"ต้องตรวจสอบคำเตือน",reviewed:"พร้อม",draft:"รอตรวจ"};
  const exclusionLabel=reason=>({missing_product:"ไม่มีสินค้าในระบบ",no_change:"ราคาไม่เปลี่ยน",duplicate:"รวมรายการซ้ำ",draft:"ยังไม่ได้ตรวจ",skip:"เลือกไม่รวม",excluded_by_user:"เลือกไม่รวม",excluded_by_revision:"ไม่รวมในรายการแก้ไข"}[reason]||reason);
  const field = (label, value, set, props = {}) =>
    h(
      "label",
      null,
      label,
      h("input", {
        value: value ?? "",
        onChange: (e) => set(e.target.value),
        ...props,
      }),
    );
  const link = (href, label) => h("a", { href }, label);
  const options = (v, set, opts, label) =>
    h(
      "select",
      { value: v, onChange: (e) => set(e.target.value), "aria-label": label },
      Object.entries(opts).map(([value, name]) =>
        h("option", { key: value, value }, name),
      ),
    );
  function ChoiceGroup({legend,name,value,onChange,choices}) {
    return h("fieldset",{className:"ai-choice-group"},h("legend",null,legend),
      h("div",{className:"ai-choice-grid"},choices.map(choice=>
        h("label",{key:choice.value,className:"ai-choice"+(value===choice.value?" ai-choice-selected":"")},
          h("input",{type:"radio",name,value:choice.value,checked:value===choice.value,onChange:()=>onChange(choice.value)}),
          h("span",{className:"ai-choice-text"},h("strong",null,choice.label),choice.description&&h("small",null,choice.description))))));
  }
  const executionChoices=[
    {value:"immediate",label:"ปรับราคาทันที",description:"หลังยืนยันหรือได้รับอนุมัติ"},
    {value:"scheduled",label:"ตั้งเวลาปรับราคาล่วงหน้า",description:"ระบุวันและเวลาเริ่มใช้ราคา"}
  ];
  async function ocrWorker(cfg) {
    const root = new URL("../ocr/", new URL(cfg.aiAssets, location.href)).href;
    const { default: engine } = await import(root + "tesseract.esm.min.js");
    const worker = await engine.createWorker(["eng", "tha"], 1, {
      workerPath: root + "worker.min.js",
      corePath: root + "tesseract-core-lstm.wasm.js",
      langPath: root,
      workerBlobURL: false,
    });
    await worker.setParameters({
      tessedit_pageseg_mode: "6",
      preserve_interword_spaces: "1",
    });
    return worker;
  }
  // Remove long grid rules only in the OCR copy. Keep the review image intact.
  function suppressRules(ctx, width, height) {
    const image = ctx.getImageData(0, 0, width, height);
    const pixels = image.data,
      dark = new Uint8Array(width * height);
    for (let i = 0; i < dark.length; i++) {
      dark[i] = pixels[4 * i] + pixels[4 * i + 1] + pixels[4 * i + 2] < 450;
    }
    for (const [lines, length, stride, step] of [
      [height, width, width, 1],
      [width, height, 1, width],
    ]) {
      for (let i = 0; i < lines; i++) {
        const base = i * stride;
        let start = 0;
        for (let j = 0; j <= length; j++) {
          if (j < length && dark[base + j * step]) continue;
          if (j - start > Math.max(60, length * 0.05)) {
            for (let k = start; k < j; k++) {
              const p = 4 * (base + k * step);
              pixels[p] = pixels[p + 1] = pixels[p + 2] = 255;
            }
          }
          start = j + 1;
        }
      }
    }
    ctx.putImageData(image, 0, 0);
  }
  function normalizedBox(x, y, right, bottom, width, height) {
    const left = Math.max(0, x - 3), top = Math.max(0, y - 2);
    const w = Math.min(width, right + 3) - left, h = Math.min(height, bottom + 2) - top;
    if (!(w > 0 && h > 0)) return null;
    return [left / width, top / height, w / width, h / height].map(v => Math.round(v * 100000) / 100000);
  }
  function ocrLines(data, width, height) {
    const lines = [];
    for (const block of data.blocks || []) {
      for (const paragraph of block.paragraphs || []) {
        for (const line of paragraph.lines || []) {
          const {x0, y0, x1, y1} = line.bbox;
          lines.push({text:line.text.trim(), box:normalizedBox(x0,y0,x1,y1,width,height)});
        }
      }
    }
    return lines;
  }
  function lineKey(text) {
    return text.toUpperCase().replace(/\s+/g, "");
  }
  function ocrBoxes(text, lines) {
    const byText = new Map();
    for (const line of lines) {
      const key = lineKey(line.text);
      byText.set(key, byText.has(key) ? null : line.box);
    }
    return text.split(/\r?\n/).map(line => byText.get(lineKey(line)) || null);
  }
  async function readImage(worker, file) {
    const bitmap = await createImageBitmap(file);
    try {
      const scale = Math.min(2, 2400 / Math.max(bitmap.width, bitmap.height));
      const canvas = document.createElement("canvas");
      canvas.width = Math.round(bitmap.width * scale);
      canvas.height = Math.round(bitmap.height * scale);
      const ctx = canvas.getContext("2d");
      ctx.fillStyle = "#fff";
      ctx.fillRect(0, 0, canvas.width, canvas.height);
      ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
      suppressRules(ctx, canvas.width, canvas.height);
      const {data} = await worker.recognize(canvas, {}, {text:true, blocks:true});
      return {text:data.text.trim(), lines:ocrLines(data, canvas.width, canvas.height)};
    } finally {
      bitmap.close();
    }
  }
  async function sampleText(cfg) {
    const worker = await ocrWorker(cfg);
    try {
      const el = document.createElement("canvas");
      el.width = 920;
      el.height = 260;
      const c = el.getContext("2d");
      c.fillStyle = "white";
      c.fillRect(0, 0, 920, 260);
      c.fillStyle = "black";
      c.font = "44px Arial";
      c.fillText("SKU TEST-01", 55, 90);
      c.fillText("Website Promo Price 4242 THB", 55, 180);
      return (await worker.recognize(el)).data.text;
    } finally {
      await worker.terminate();
    }
  }
  function Settings({ api, run, busy, cfg }) {
    const [s, S] = state(),
      [gateway, G] = state(null),
      [pair, setPair] = state(null),
      [revoke, setRevoke] = state(false),
      [copied, setCopied] = state(false),
      [runningTest, setRunningTest] = state(""),
      [results, R] = state({}),
      [saved, mark] = state(false),
      [dirty, setDirty] = state(false);
    const modelOnly = ref(false);
    const revision = ref(0);
    effect(() => {
      run(async () => S(await api("ai/settings")));
    }, []);
    const isGateway = s?.transport === "gateway";
    effect(() => {
      if (!isGateway) return;
      let active = true;
      async function refresh() {
        try {
          const value = await api("ai/gateway/status");
          if (active) { G(value); if (value.paired) setPair(null); }
        } catch (_) { if (active) G(null); }
      }
      refresh();
      const timer = setInterval(refresh, 10000);
      return () => { active = false; clearInterval(timer); };
    }, [isGateway]);
    if (!s) return "กำลังอ่านการตั้งค่า…";
    const set = (k) => (v) => {
      const keepModels = k === "model" && (!dirty || modelOnly.current);
      modelOnly.current = keepModels;
      revision.current++;
      S({ ...s, [k]: v });
      setDirty(true);
      mark(false);
      R(keepModels ? { connection: results.connection } : {});
    };
    const tests = {
      connection: "Connection",
      model: "Model · ภาษาไทย",
      ...(!s.ocr && { vision: "Vision" }),
      json: "Structured JSON",
      ...(s.ocr ? { ocr: "Document Extraction · OCR + AI" } : { document: "Document Extraction" }),
    };
    const canTest = (!dirty || modelOnly.current) && !!s.model?.trim() &&
      (isGateway ? gateway?.ready && gateway?.online && !gateway?.paused : s.has_key);
    const checks = Object.keys(tests).filter(test => test !== "connection");
    const ready = checks.every(test => results[test]?.ok);
    const models = results.connection?.models;
    async function testOne(test, version) {
      setRunningTest(test);
      let result;
      try {
        const started = performance.now();
        const text = test === "ocr" ? await sampleText(cfg) : undefined;
        const input = { test, text, model: s.model };
        if (isGateway) {
          const task = await api("ai/gateway/test", input);
          while (performance.now() - started < 300000) {
            await new Promise((resolve) => setTimeout(resolve, 2000));
            const status = await api("ai/gateway/test-result", { id: task.id });
            if (status.result && ["completed", "failed"].includes(status.state)) {
              result = status.result;
              break;
            }
          }
          if (!result) throw Error("ยังไม่ได้ผลทดสอบ ตรวจสอบ Gateway และคิวงานแล้วลองอีกครั้ง");
        } else {
          result = await api("ai/test", input);
        }
        result.ms = Math.round(performance.now() - started);
      } catch (err) {
        result = { ok: false, message: err.message, ms: 0 };
      } finally { setRunningTest(""); }
      if (revision.current === version) R(prev => ({ ...prev, [test]: result }));
      return result;
    }
    function runTests(sequence) {
      return run(async () => {
        const version = revision.current;
        let chatPassed = results.model?.ok;
        R(prev => {
          const next = { ...prev };
          for (const test of sequence) delete next[test];
          if (sequence.includes("model") || sequence.includes("json")) delete next.json_plain;
          return next;
        });
        for (const test of sequence) {
          if (revision.current !== version) break;
          const result = await testOne(test, version);
          if (test === "model") chatPassed = result.ok;
          if (test === "json" && result.status === 400 && chatPassed && revision.current === version) {
            await testOne("json_plain", version);
          }
        }
      });
    }
    return box(
      "settings",
      box(
        "card",
        h("h2", null, "การเชื่อมต่อ DGX Spark"),
        h(
          "label",
          null,
          h("input", {
            type: "checkbox",
            checked: s.enabled,
            onChange: (e) => set("enabled")(e.target.checked),
          }),
          " เปิดใช้งาน AI Price Import",
        ),
        h("label", null, "รูปแบบการเชื่อมต่อ",
          options(s.transport || "direct", set("transport"), {
            direct: "Direct API · เชื่อมต่อโดยตรง",
            gateway: "Local AI Gateway · ผ่าน Mac",
          })),
        isGateway ? h("div", { className: "ai-gateway-panel" },
          h("div", { className: "ai-gateway-title" },
            h("strong", null, "SoundDD AI Gateway"),
            h("span", { className: "ai-gateway-badge " + (gateway?.online ? "ai-gateway-online" : "") },
              gateway?.paused ? "● พักการทำงาน" : gateway?.online ? "● Online" : gateway?.paired ? "● Offline" : "○ ยังไม่เชื่อมต่อ")),
          gateway?.paired ? h("dl", { className: "ai-gateway-details" },
            h("dt", null, "อุปกรณ์"), h("dd", null, gateway.name || "Mac"),
            h("dt", null, "Local AI"), h("dd", null, gateway.ai_online ? "เชื่อมต่อได้" : gateway.ready ? "รอตรวจการเชื่อมต่อ" : "ยังไม่ได้ตั้งค่า"),
            h("dt", null, "ติดต่อครั้งล่าสุด"), h("dd", null, gateway.last_seen ? new Date(gateway.last_seen * 1000).toLocaleString("th-TH") : "—"),
            h("dt", null, "คิวทั้งหมด"), h("dd", null, (gateway.queued || 0) + " รอ · " + (gateway.processing || 0) + " กำลังทำงาน")
          ) : note("ติดตั้ง Gateway บน Mac ที่เข้าถึง DGX Spark ได้ จากนั้นเชื่อมต่อด้วยรหัสครั้งเดียว"),
          box("bar",
            gateway?.download && h("a", { className: "sdd-ai-link", href: gateway.download, download: true }, "ดาวน์โหลด Gateway (.dmg)"),
            !gateway?.paired && btn("สร้างรหัสเชื่อมต่อ", () => run(async () => {
              setPair(await api("ai/gateway/code", {})); setCopied(false);
            }), true, busy || !gateway),
            gateway?.paired && btn("ยกเลิกการเชื่อมต่อ", () => setRevoke(true), false, busy || revoke)
          ),
          !gateway?.download && note("Gateway สามารถติดตั้งจากไฟล์ DMG ในชุด Release"),
          gateway?.history?.length > 0 && h("details", { className: "ai-gateway-history" },
            h("summary", null, "คิวและประวัติล่าสุด (" + gateway.history.length + ")"),
            gateway.history.map((item, index) =>
              h("div", { className: "ai-test", key: index },
                h("strong", null, item.kind === "import" ? "วิเคราะห์เอกสาร" : "Test " + item.kind),
                box("grow"),
                ({ queued: "รอ", leased: "กำลังทำ", completed: "สำเร็จ", failed: "ต้องตรวจ", cancelled: "ยกเลิก" })[item.state] || item.state,
                h("small", null, "ครั้งที่ " + item.attempt)))),

          pair && !gateway?.paired && h("div", { className: "ai-gateway-pair" },
            h("strong", null, "รหัสเชื่อมต่อ · ใช้ครั้งเดียว"),
            h("code", null, pair.code.match(/.{1,6}/g).join(" ")),
            box("bar",
              btn(copied ? "คัดลอกแล้ว ✓" : "คัดลอกข้อมูลเชื่อมต่อ", () => run(async () => {
                await navigator.clipboard.writeText(JSON.stringify({ site: pair.site, code: pair.code })); setCopied(true);
              }), true, busy),
              btn("คัดลอกเฉพาะรหัส", () => run(async () => navigator.clipboard.writeText(pair.code)), false, busy)),

            note("กดวางข้อมูลเชื่อมต่อบนโปรแกรม Gateway ภายใน 10 นาที · " + pair.site)
          ),
          revoke && h("div", { className: "ai-delete-confirm", role: "group", "aria-label": "ยืนยันยกเลิก Gateway" },
            h("strong", null, "ยกเลิกการเชื่อมต่ออุปกรณ์?"),
            note("งานที่รออุปกรณ์เดิมต้องเริ่มใหม่เมื่อเปลี่ยนเครื่อง"),
            box("bar", btn("กลับ", () => setRevoke(false), false, busy),
              btn("ยืนยันยกเลิก", () => run(async () => { G(await api("ai/gateway/revoke", {})); setRevoke(false); R({}); }), true, busy)))
        ) : h(wp.element.Fragment, null,
        field("API Base URL", s.url, set("url"), {
          placeholder: "https://ai.example.com/v1",
          autoComplete: "off",
        }),
        field("API Key", s.key, set("key"), {
          type: "password",
          autoComplete: "new-password",
          disabled: s.external,
          placeholder: s.has_key ? "••••••••  บันทึกไว้แล้ว" : "กรอก Key",
        }),
        !s.external &&
          s.has_key &&
          h(
            "label",
            null,
            h("input", {
              type: "checkbox",
              checked: !!s.clear,
              onChange: (e) => set("clear")(e.target.checked),
            }),
            " ลบ Key ที่บันทึกไว้",
          ),
        note(
          "ใช้ HTTPS สำหรับการเชื่อมต่อข้ามเครือข่าย เมื่อเปลี่ยน URL ต้องใส่ Key ใหม่",
        ),
        ),
        field("Model", s.model, set("model")),
        h(
          "label",
          null,
          h("input", {
            type: "checkbox",
            checked: !!s.ocr,
            onChange: (e) => set("ocr")(e.target.checked),
          }),
          " อ่านข้อความ PDF และ OCR ไทย / อังกฤษในเบราว์เซอร์",
        ),
        note(
          s.ocr
            ? "อ่าน Text Layer ของ PDF ก่อน · ใช้ OCR เมื่อจำเป็น · ส่งเฉพาะข้อความให้ AI และเทียบกับภาพต้นฉบับ"
            : "ส่งภาพให้โมเดลโดยตรง ต้องรองรับ Vision",
        ),
        s.ocr && h("label", null, h("input", {
          type: "checkbox", checked: !!s.force_ocr_pdf,
          onChange: (e) => set("force_ocr_pdf")(e.target.checked),
        }), " บังคับใช้ OCR PDF ทุกหน้าเมื่อชั้นข้อความไม่ครบ"),

        box(
          "bar",
          field("Temperature", s.temperature, set("temperature"), {
            type: "number",
            min: 0,
            max: 2,
            step: 0.1,
          }),
          field("Timeout (วินาที)", s.timeout, set("timeout"), {
            type: "number",
            min: 10,
            max: 180,
          }),
        ),
        box(
          "bar",
          btn(
            "บันทึกการตั้งค่า",
            () =>
              run(async () => {
                const value = await api("ai/settings", s);
                if (value.model !== s.model || !modelOnly.current) R({});
                modelOnly.current = false;
                revision.current++;
                S(value);
                setDirty(false);
                mark(true);
              }),
            true,
            busy,
          ),
          saved && "บันทึกแล้ว ✓",
        ),
      ),
      box(
        "card",
        h("h2", null, "ทดสอบทีละขั้นตอน"),
        note(
          dirty && !modelOnly.current
            ? "บันทึกการตั้งค่าก่อนทดสอบ"
            : "ทดสอบด้วยข้อมูลตัวอย่างและ Model ID ที่เลือก การนำเข้าจริงใช้ค่าที่บันทึกไว้",
        ),
        models?.length > 0 &&
          h(
            "label",
            null,
            "เลือก Model ID จากเซิร์ฟเวอร์",
            h(
              "select",
              {
                value: models.includes(s.model) ? s.model : "",
                disabled: busy,
                onChange: (e) => set("model")(e.target.value),
              },
              h("option", { value: "", disabled: true }, "เลือกโมเดล"),
              models.map((id) =>
                h("option", { key: id, value: id }, id),
              ),
            ),
          ),
        box("bar",
          btn("ทดสอบโมเดลที่เลือก", () => runTests(checks), true, busy || !canTest),
          btn("ทดสอบทั้งหมด", () => runTests(Object.keys(tests)), false, busy || !canTest)),
        h("p", { role: "status", className: ready ? "ai-ok" : "ai-note" },
          ready ? (dirty ? "ผ่านทุกขั้นตอนสำหรับโมเดลที่เลือก กรุณาบันทึกก่อนนำเข้า" :
            s.enabled ? "พร้อมนำเข้าราคา" : "ผ่านทุกขั้นตอน เปิดใช้งาน AI Price Import ก่อนนำเข้า") :
            "ต้องผ่านภาษาไทย, Structured JSON และการอ่านราคาตัวอย่าง 4242" + (s.ocr ? "" : " รวมถึง Vision")),
        Object.entries(tests).map(([test, name]) =>
          h("div", { key: test, className: "ai-test" },
            btn("Test " + name, () => runTests([test]), false, busy || !canTest),
            runningTest === test && h("span", { role: "status" }, "กำลังทดสอบ…"),
            results[test] && h("span", {
                className: test === "connection" && models ? "ai-note" : results[test].ok ? "ai-ok" : "ai-error",
              }, (test === "connection" && models
                ? (models.includes(s.model) ? "พบ Model ID ในรายการจากเซิร์ฟเวอร์" : "เชื่อมต่อได้ แต่ไม่พบ Model ID ในรายการ")
                : results[test].message) + " · " + results[test].ms + " ms"),
            test === "json" && runningTest === "json_plain" && note("กำลังทดสอบ JSON โดยตัด response_format ออก…"),
            test === "json" && results.json_plain && note("ทดสอบโดยตัด response_format ออก · " +
              (results.json_plain.ok ? "ได้ JSON ถูกต้อง การนำเข้าจริงยังต้องผ่าน Structured JSON" : results.json_plain.message) +
              " · " + results.json_plain.ms + " ms")
          )
        ),
        note("OpenAI Compatible · ครั้งละ 1 งาน · เก็บเอกสารและร่าง 7 วัน"),
      ),
    );
  }
  // Read text at its actual PDF coordinates to preserve row order in selectable tables.
  // Keep the rendered page for visual review and fall back to OCR for image-only PDFs.
  function pdfTextRows(items, viewport, boxes) {
    const tokens = items.filter((v) => typeof v.str === "string" && v.str.trim() &&
      Array.isArray(v.transform) && Number.isFinite(v.transform[4]) && Number.isFinite(v.transform[5]))
      .map((v) => ({ text: v.str.trim(), x: v.transform[4], y: v.transform[5], width:v.width, height: Math.abs(v.height || v.transform[3] || 8) }))
      .sort((a, b) => b.y - a.y || a.x - b.x);
    const rows = [];
    for (const token of tokens) {
      const previous = rows[rows.length - 1];
      if (previous && Math.abs(previous.y - token.y) <= Math.max(1.5, Math.min(3, token.height * 0.25))) {
        previous.tokens.push(token);
      } else rows.push({ y: token.y, tokens: [token] });
    }
    const lines = rows.map((row) => row.tokens.sort((a,b) => a.x - b.x).map((v) => v.text).join("  "));
    const numericRows = lines.filter((line) => /(?:^|\s|฿)(?:\d{1,3}(?:,\d{3})+|\d{3,})(?:\.\d{2})?(?:\s|$)/.test(line)).length;
    const text = lines.join("\n");
    // Selectable text with only a title/date cannot represent a scanned price table.
    if (lines.length < 6 || numericRows < 3 || text.length < 100 || /[\uFFFD\uE000-\uF8FF]/.test(text) || new TextEncoder().encode(text).length > 60000) return "";
    if (viewport && boxes) {
      for (const row of rows) {
        const left = Math.min(...row.tokens.map(t => t.x));
        const right = Math.max(...row.tokens.map(t => t.x + t.width));
        const height = Math.max(...row.tokens.map(t => t.height));
        const [x0,y0,x1,y1] = viewport.convertToViewportRectangle([left,row.y-height*0.2,right,row.y+height]);
        boxes.push(normalizedBox(Math.min(x0,x1),Math.min(y0,y1),Math.max(x0,x1),Math.max(y0,y1),viewport.width,viewport.height));
      }
    }
    return text;
  }
  async function* pages(file, cfg, preferText = false) {
    if (!/\.pdf$/i.test(file.name)) {
      yield { file, text: "" };
      return;
    }
    const pdf = await import(cfg.aiAssets + "pdf.min.js");
    pdf.GlobalWorkerOptions.workerSrc = cfg.aiAssets + "pdf.worker.min.js";
    const doc = await pdf.getDocument({
      data: new Uint8Array(await file.arrayBuffer()),
      isEvalSupported: false,
      enableXfa: false,
    }).promise;
    try {
      if (doc.numPages > 50) throw Error("PDF เกิน 50 หน้า กรุณาแบ่งไฟล์");
      for (let i = 1; i <= doc.numPages; i++) {
        const page = await doc.getPage(i);
        let text = "";
        const boxes = [];
        const v = page.getViewport({ scale: 1 }),
          viewport = page.getViewport({
            scale: 2200 / Math.max(v.width, v.height),
          });
        if (preferText) {
          try { text = pdfTextRows((await page.getTextContent()).items, viewport, boxes); } catch (_) { /* OCR fallback */ }
        }
        const canvas = document.createElement("canvas");
        canvas.width = viewport.width;
        canvas.height = viewport.height;
        await page.render({ canvasContext: canvas.getContext("2d"), viewport })
          .promise;
        const blob = await new Promise((res) =>
          canvas.toBlob(res, "image/jpeg", 0.96),
        );
        if (!blob) throw Error("แปลง PDF ไม่สำเร็จ");
        yield { file: new File([blob], "page.jpg", { type: "image/jpeg" }), text, boxes };
        page.cleanup();
      }
    } finally {
      await doc.destroy();
    }
  }
  function Upload({ api, cfg, run, busy, open, legacyTemporary=false }) {
    const [ocr, setOCR] = state(false);
    const [list, L] = state([]),
      [files, F] = state([]),
      [mode, M] = state(legacyTemporary?"temporary":"regular"),
      [enabled, E] = state(null),
      [progress, P] = state(""),
      [repeat, D] = state(false);
    const [selected, setSelected] = state([]),
      [pendingDelete, setPendingDelete] = state([]),
      [deleteFeedback, setDeleteFeedback] = state("");
    const allSelected = list.length > 0 && selected.length === list.length;
    function toggleJob(id) {
      setSelected((prev) => prev.includes(id) ? prev.filter((v) => v !== id) : [...prev, id]);
    }
    async function deleteJobs() {
      const result = await api("ai/imports/delete", { ids: pendingDelete });
      const removed = new Set(result.deleted);
      setSelected((prev) => prev.filter((id) => !removed.has(id)));
      L((prev) => prev.filter((j) => !removed.has(j.id)));
      setTeamJobs(prev=>prev.filter(j=>!removed.has(j.id)));
      setPendingDelete([]);
      setDeleteFeedback(
        "ลบแล้ว " + result.deleted.length + " งาน" +
        (result.failed.length ? " · ลบไม่สำเร็จ " + result.failed.length + " งาน — " +
          result.failed.map((f) => (list.find((j) => j.id === f.id)?.name || f.id) + " (" + f.message + ")").join(" · ") : "")
      );
    }
    const [gatewayStatus, setGatewayStatus] = state(null);
    const [teamJobs, setTeamJobs] = state([]);
    const [team, setTeam] = state(false);
    const [templateOnly, setTemplateOnly] = state(false);
    const [execution,setExecution]=state("immediate"),[date,setDate]=state(""),[time,setTime]=state("00:00");
    const priceTypes=[
      {value:"regular",label:"ราคาปกติ",description:"เปลี่ยนราคาขายปกติ"},
      {value:"permanent",label:"ราคาโปรถาวร",description:"ลดราคาโดยไม่มีวันสิ้นสุด"}
    ];
    if(cfg.canApprovePrices===true||cfg.canImportPromotions===true)priceTypes.push({value:"temporary",label:"โปรชั่วคราว",description:"กำหนดวันเริ่ม–สิ้นสุดและคืนราคาเดิม"});
    const useTemplate = templateOnly && mode !== "temporary";
    const input = ref(null);
    const add = (fs) => {
      const added = Array.from(fs);
      F((prev) => prev.concat(added));
    };
    effect(() => {
      run(async () => {
        const v = await api("ai/imports");
        L(v.jobs);
        setTeamJobs(v.team_jobs || []);
        E(v.enabled);
        setOCR(v.ocr);
        setGatewayStatus(v.gateway);
      });
      const paste = (e) => {
        if (e.clipboardData?.files.length) add(e.clipboardData.files);
      };
      window.addEventListener("paste", paste);
      return () => window.removeEventListener("paste", paste);
    }, []);
    async function upload() {
      if (
        files.length > 10 ||
        files.reduce((n, f) => n + f.size, 0) > 52428800 ||
        files.some((f) => f.size > 20971520)
      )
        throw Error("เกินขนาดที่รองรับ กรุณาแบ่งไฟล์");
      if (!crypto.subtle)
        throw Error("กรุณาเปิดด้วย HTTPS หรือ localhost เพื่ออ่านไฟล์");
      const digest = async (data) =>
        [...new Uint8Array(await crypto.subtle.digest("SHA-256", data))]
          .map((x) => x.toString(16).padStart(2, "0"))
          .join("");
      const hash = await digest(
        new TextEncoder().encode(
          (
            await Promise.all(
              files.map(async (f) => digest(await f.arrayBuffer())),
            )
          )
            .sort()
            .join(""),
        ),
      );
      let job = await api("ai/imports", {
        mode,
        hash,
        name: files[0].name,
        repeat,
        team: cfg.canApprovePrices === true && team,
        template_only: useTemplate,
        ...(mode!=="temporary"?{price_settings:{execution,date,time}}:{}),
      });
      let worker;
      try {
        for (const [index, file] of files.entries()) {
          let page = 0;
          P("กำลังเตรียม " + file.name);
          for await (const prepared of pages(file, cfg, !!job.ocr && job.pdf_text !== false)) {
            const part = prepared.file;
            P("กำลังอัปโหลด " + file.name + " · หน้า " + ++page);
            const form = new FormData();
            form.append("file", part);
            form.append("original", file.name);
            form.append("fileIndex", index);
            form.append("page", page);
            if (job.ocr && !/\.(xlsx|csv)$/i.test(part.name)) {
              P(
                (prepared.text ? "กำลังเตรียมข้อความ PDF " : "กำลังอ่าน OCR ") +
                  file.name +
                  " · หน้า " +
                  page +
                  " กรุณาเปิดหน้านี้ไว้",
              );
              if (prepared.text) {
                form.append("ocr", prepared.text);
                form.append("ocr_source", "pdf_text");
                form.append("line_boxes", JSON.stringify(prepared.boxes));
              } else {
                worker ??= await ocrWorker(cfg);
                const result = await readImage(worker, part);
                form.append("ocr", result.text);
                form.append("line_boxes", JSON.stringify(ocrBoxes(result.text, result.lines)));
                form.append("ocr_source", "ocr");
              }
            }
            job = await api("ai/imports/" + job.id + "/upload", form);
          }
        }
        open(
          await api("ai/imports/" + job.id + "/run", {
            revision: job.revision,
          }),
        );
      } finally {
        if (worker) await worker.terminate();
        P("");
      }
    }
    return box(
      "settings",
      box(
        "card",
        h("h2", null, "เลือกเอกสารราคา"),
        cfg.canApprovePrices && h("label", null,
          h("input", {type:"checkbox",checked:team,disabled:busy,onChange:e=>setTeam(e.target.checked)}),
          " เปิดเป็นงานทีม · แอดมินที่จัดการราคาได้ทุกคนตรวจและยืนยันได้"),
        ocr &&
          note(
            "อ่านข้อความ PDF หรือ OCR ในเครื่อง · เปิดหน้านี้ไว้จนกว่าจะอัปโหลดครบทุกหน้า",
          ),
        enabled === false &&
          note("ยังไม่ได้เปิด AI สามารถใช้ไฟล์ตัวอย่างเพื่อตรวจสอบราคาปกติหรือราคาโปรถาวรได้"),
        gatewayStatus && h("div", { className: "ai-gateway-panel" },
          h("strong", null, gatewayStatus.online ? "● Gateway ออนไลน์" : "○ Gateway ออฟไลน์"),
          note(!gatewayStatus.ready ? "ผู้ดูแลต้องเชื่อมต่อและตั้งค่า Gateway ก่อน" :
            gatewayStatus.online ? "รับงานไปวิเคราะห์เบื้องหลัง" : "อัปโหลดได้ งานจะเริ่มเมื่อ Gateway ออนไลน์")),

        h(
          "button",
          {
            type: "button",
            className: "ai-drop",
            disabled: busy,
            onClick: () => input.current.click(),
            onDragOver: (e) => e.preventDefault(),
            onDrop: (e) => {
              e.preventDefault();
              if (!busy) add(e.dataTransfer.files);
            },
          },
          h("strong", null, "↑   เลือกไฟล์หรือลากมาวาง"),
          h("span", null, "วางภาพด้วย Ctrl / ⌘ + V"),
          h("small", null, "PDF · Excel (.xlsx) · CSV · JPG · PNG · WebP"),
        ),
        h("input", {
          type: "file",
          hidden: true,
          multiple: true,
          ref: input,
          accept: ".pdf,.xlsx,.csv,.jpg,.jpeg,.png,.webp",
          onChange: (e) => {
            add(e.target.files);
            e.target.value = "";
          },
        }),
        note("สูงสุด 10 ไฟล์ ไฟล์ละ 20 MB รวม 50 MB · 50 หน้า · 500 รายการ"),
        files.map((f, i) =>
          h(
            "div",
            { key: i, className: "ai-test" },
            f.name,
            btn("นำออก", () => F(files.filter((_, j) => j !== i)), false, busy),
          ),
        ),
        h(ChoiceGroup,{legend:"ประเภทราคา",name:"price-type",value:mode,onChange:M,choices:priceTypes}),
        mode==="temporary"?note("กำหนดวันเริ่มและวันสิ้นสุดของโปรแต่ละสินค้าในขั้นตรวจสอบและแก้ไข"):box("schedule-panel",
          h(ChoiceGroup,{legend:"ราคาใหม่มีผลเมื่อใด?",name:"upload-price-execution",value:execution,onChange:setExecution,choices:executionChoices}),
          execution==="scheduled"&&box("bar",field("วันที่เริ่มใช้ราคาใหม่",date,setDate,{type:"date"}),field("เวลาเริ่มใช้ราคาใหม่",time,setTime,{type:"time"}),note("เวลาประเทศไทย (GMT+7) · 00:00 น. คือเวลาเริ่มต้นของวันที่เลือก")),
          note("สามารถแก้ไขวันและเวลาได้ก่อนยืนยันรายการราคา")),
        mode !== "temporary" && h("div", null,
          h("label", null, h("input", { type: "checkbox", checked: useTemplate, onChange: (e) => setTemplateOnly(e.target.checked) }),
            " อ่านตารางและเลือกคอลัมน์โดยตรง (ไม่ต้องใช้ AI)"),
          h("a", { className: "sdd-ai-link", href: "data:text/csv;charset=utf-8,SKU%2Cnew_price%2Cname%0D%0A", download: "price-import-template.csv" }, "ดาวน์โหลดไฟล์ตัวอย่าง CSV")),
        note("ใช้ราคาจากช่องทาง Website / End User เท่านั้น"),
        mode === "regular" && ocr && note("ตาราง PDF ที่ระบุ SKU และ Retail ชัดเจนจะอ่านจากข้อความโดยตรงก่อนใช้ AI"),
        h(
          "label",
          null,
          h("input", {
            type: "checkbox",
            checked: repeat,
            onChange: (e) => D(e.target.checked),
          }),
          " ยืนยันอัปโหลดไฟล์ซ้ำ",
        ),
        btn(
          "วิเคราะห์ไฟล์ →",
          () => run(upload),
          true,
          busy || !files.length || (mode!=="temporary"&&execution==="scheduled"&&(!date||!time)) || (useTemplate ? files.some((f) => !/\.(xlsx|csv)$/i.test(f.name)) : !enabled || (gatewayStatus && !gatewayStatus.ready)),
        ),
        progress,
      ),
      box(
        "card",
        h("h2", null, "งานนำเข้า"),
        note("เอกสารและร่างหมดอายุหลังอัปโหลด 7 วัน"),
        cfg.canApprovePrices && teamJobs.length > 0 && h("section", {className:"ai-team-jobs"},
          h("h3", null, "งานทีม"),
          teamJobs.map(j => h("div",{key:j.id,className:"ai-test ai-job"},
            box("job-info", h("strong",null,j.name || "เอกสารไม่มีชื่อ"),
              note("ผู้สร้าง #" + j.actor + " · รอตรวจ " + j.pending + " แถว"),
              note(modes[j.mode] + " · " + (j.state==="submitted" ? "ส่งรายการแล้ว" : stages[j.state]) +
                " · ตรวจแล้ว " + j.checked + "/" + j.total + " · ถึง " + new Date(j.expires*1000).toLocaleString("th-TH"))),
            btn("เปิดงานทีม",()=>run(async()=>open(await api("ai/imports/"+j.id))),false,busy),
            btn("ลบ",()=>setPendingDelete([j.id]),false,busy||!!pendingDelete.length)))),
        h("h3",null,"งานของฉัน"),
        list.length === 0 && !teamJobs.length && "ยังไม่มีงาน",
        list.length > 0 &&
          box("bar",
            h("label", { className: "ai-job-check" },
              h("input", {
                type: "checkbox", checked: allSelected, disabled: busy || !!pendingDelete.length,
                onChange: () => setSelected(allSelected ? [] : list.map((j) => j.id)),
              }),
              "เลือกทั้งหมด", selected.length ? " (" + selected.length + ")" : ""
            ),
            box("grow"),
            h("button", {
              type: "button", className: "ai-danger", disabled: busy || !selected.length || !!pendingDelete.length,
              onClick: () => setPendingDelete(selected),
            }, "ลบที่เลือก (" + selected.length + ")")
          ),
        pendingDelete.length > 0 &&
          h("div", { className: "ai-delete-confirm", role: "group", "aria-label": "ยืนยันลบงาน" },
            h("strong", null, "ลบ " + pendingDelete.length + " งาน?"),
            teamJobs.some(j=>pendingDelete.includes(j.id)) && note("งานทีมนี้จะหายจากรายการของแอดมินทุกคน"),
            note("เอกสารและร่างจะถูกลบถาวร ราคาที่บันทึกไปแล้วจะยังมีผลและประวัติราคาจะยังอยู่ หากต้องการย้อนราคาจากงานนี้ ให้ทำก่อนลบ"),
            box("bar",
              btn("ยกเลิก", () => setPendingDelete([]), false, busy),
              h("button", { type: "button", className: "ai-danger ai-danger-primary", disabled: busy,
                onClick: () => run(deleteJobs) }, "ยืนยันลบ")
            )
          ),
        deleteFeedback && h("p", { role: "status", className: "ai-note" }, deleteFeedback),
        list.map((j) =>
          h(
            "div",
            { key: j.id, className: "ai-test ai-job" },
            h("input", {
              type: "checkbox", checked: selected.includes(j.id),
              "aria-label": "เลือก " + j.name, disabled: busy || !!pendingDelete.length,
              onChange: () => toggleJob(j.id),
            }),
            box("job-info",
              h("strong", null, j.name || "เอกสารไม่มีชื่อ"),
              note(modes[j.mode] + " · " + stages[j.state] + " · ถึง " +
                new Date(j.expires * 1000).toLocaleString("th-TH")),
            ),
            btn(
              ["upload", "cancelled"].includes(j.state) ? stages[j.state] : "เปิดงาน",
              () => run(async () => open(await api("ai/imports/" + j.id))),
              false,
              busy || !!pendingDelete.length || ["upload", "cancelled"].includes(j.state),
            ),
            h("button", {
              type: "button", className: "ai-danger", disabled: busy || !!pendingDelete.length,
              "aria-label": "ลบ " + j.name, onClick: () => setPendingDelete([j.id]),
            }, "ลบ"),
          ),
        ),
      ),
    );
  }
  function sourceRowBox(src, row, recovered) {
    if (!src?.image || !row) return null;
    if (row.box) return row.box;
    const text = src.ocr?.split(/\r?\n/)[row.line - 1];
    const sku = row.sku?.toUpperCase().replace(/[^A-Z0-9]/g, "");
    const hasSku = line => line.toUpperCase().split(/\s+/).some(word => word.replace(/[^A-Z0-9]/g, "") === sku);
    const verifiedLine = text && (!sku || hasSku(text));
    if (verifiedLine && src.line_boxes?.[row.line - 1]) return src.line_boxes[row.line - 1];
    if (!recovered) return null;
    const exact = verifiedLine && recovered.filter(line => lineKey(line.text) === lineKey(text));
    if (exact?.length === 1) return exact[0].box;
    if (!sku || sku.length < 4) return null;
    const matches = recovered.filter(line => hasSku(line.text));
    return matches.length === 1 ? matches[0].box : null;
  }
  function usePaperDrag() {
    const paper = ref(null);
    const drag = ref(null);
    const startDrag = e => {
      if (!e.isPrimary || e.button !== 0 || e.pointerType === "touch") return;
      const panel = e.currentTarget;
      if (panel.scrollWidth <= panel.clientWidth && panel.scrollHeight <= panel.clientHeight) return;
      drag.current = {id:e.pointerId, x:e.clientX, y:e.clientY, left:panel.scrollLeft, top:panel.scrollTop};
      panel.setPointerCapture(e.pointerId);
      panel.classList.add("ai-dragging");
    };
    const moveDrag = e => {
      const start = drag.current;
      if (!start || start.id !== e.pointerId) return;
      e.currentTarget.scrollLeft = start.left + start.x - e.clientX;
      e.currentTarget.scrollTop = start.top + start.y - e.clientY;
    };
    const stopDrag = e => {
      if (drag.current?.id !== e.pointerId) return;
      drag.current = null;
      e.currentTarget.classList.remove("ai-dragging");
    };
    return {className:"ai-paper",ref:paper,tabIndex:0,role:"region",
      "aria-label":"เอกสารต้นฉบับ ลากเพื่อเลื่อนดู",
      onPointerDown:startDrag,onPointerMove:moveDrag,onPointerUp:stopDrag,
      onPointerCancel:stopDrag,onLostPointerCapture:stopDrag};
  }
  function Source({ job, r, api, busy, retry, manualMap, cfg, index }) {
    const [page, P] = state(r?.page || 0),
      [src, S] = state(null),
      [zoom, Z] = state(100),
      [error, E] = state("");
    const [skuColumn,setSkuColumn]=state(""),[priceColumn,setPriceColumn]=state(""),[nameColumn,setNameColumn]=state("0");
    const target = ref(null);
    const paper = usePaperDrag();
    const [recovered, setRecovered] = state(null);
    const cachedLines = ref(new Map());
    effect(() => {
      P(r?.page || 0);
    }, [r?.page, r?.model, r?.sku]);
    effect(() => {
      let live = true;
      S(null);
      setRecovered(null);
      E("");
      setSkuColumn("");setPriceColumn("");setNameColumn("0");
      api("ai/imports/" + job.id + "/pages/" + page)
        .then((v) => {
          if (live) S({...v, page});
        })
        .catch((e) => {
          if (live) E(e.message);
        });
      return () => {
        live = false;
      };
    }, [page]);
    const active = page === r?.page && page === src?.page,
      meta = job.pages[page],
      b = active && sourceRowBox(src, r, recovered);
    const needsLocation = active && src.image && src.ocr && !b && !recovered && !!cfg?.aiAssets;
    effect(() => {
      if (!needsLocation) return;
      let live = true;
      const key = job.id + ":" + page;
      async function locate() {
        const worker = await ocrWorker(cfg);
        try {
          const file = await (await fetch(src.image)).blob();
          return (await readImage(worker, file)).lines;
        } finally {
          await worker.terminate();
        }
      }
      if (!cachedLines.current.has(key)) cachedLines.current.set(key, locate().catch(() => []));
      cachedLines.current.get(key).then(lines => { if (live) setRecovered(lines); });
      return () => { live = false; };
    }, [src, needsLocation, job.id]);
    const focus = () => {
      const panel = paper.ref.current, mark = target.current;
      if (!panel || !mark) return;
      const bounds = panel.getBoundingClientRect(), hit = mark.getBoundingClientRect();
      panel.scrollTop += hit.top - bounds.top - (panel.clientHeight - hit.height) / 2;
      if (hit.left < bounds.left || hit.right > bounds.right)
        panel.scrollLeft += hit.left - bounds.left - (panel.clientWidth - hit.width) / 2;
    };
    effect(() => {
      focus();
    }, [src, index, zoom, recovered]);
    return box(
      "card ai-source",
      box(
        "bar",
        options(
          page,
          (v) => P(Number(v)),
          job.pages.map(
            (p, i) =>
              i +
              1 +
              " · " +
              p.name +
              " หน้า " +
              p.number +
              (p.state === "error"
                ? " ⚠"
                : p.state === "empty"
                  ? " (ไม่มีรายการ)"
                  : ""),
          ), "หน้าเอกสารต้นฉบับ"
        ),
        btn("−", () => Z(Math.max(50, zoom - 25)),false,zoom<=50,{"aria-label":"ย่อเอกสารต้นฉบับ"}),
        zoom + "%",
        btn("+", () => Z(Math.min(300, zoom + 25)),false,zoom>=300,{"aria-label":"ขยายเอกสารต้นฉบับ"}),
      ),
      ["error", "empty"].includes(meta.state) &&
        box(
          "bar",
          meta.error || "AI ไม่พบสินค้าในหน้านี้",
          btn("อ่านหน้านี้ใหม่", () => retry(page), false, busy),
        ),
      ["error","empty"].includes(meta.state)&&src?.cells&&job.mode!=="temporary"&&h("fieldset",null,h("legend",null,"กำหนดคอลัมน์จากไฟล์โดยตรง"),
        h("label",null,"คอลัมน์ SKU",options(skuColumn,setSkuColumn,{"":"เลือก",...Object.fromEntries(src.header.map((name,i)=>[String(i+1),name||"คอลัมน์ "+(i+1)]))})),
        h("label",null,"คอลัมน์ราคาใหม่",options(priceColumn,setPriceColumn,{"":"เลือก",...Object.fromEntries(src.header.map((name,i)=>[String(i+1),name||"คอลัมน์ "+(i+1)]))})),
        h("label",null,"คอลัมน์ชื่อสินค้า (ถ้ามี)",options(nameColumn,setNameColumn,{"0":"ไม่ระบุ",...Object.fromEntries(src.header.map((name,i)=>[String(i+1),name||"คอลัมน์ "+(i+1)]))})),
        btn("นำเข้าตามคอลัมน์ที่เลือก",()=>manualMap(page,{sku_column:Number(skuColumn),price_column:Number(priceColumn),name_column:Number(nameColumn)}),true,busy||!skuColumn||!priceColumn||skuColumn===priceColumn)),
      page !== r?.page && r && btn("กลับหน้าสินค้าที่เลือก", () => P(r.page)),
      active && h("p", {className:"ai-source-caption",role:"status"},
        "แถว " + (index + 1) + " · " + (r.model || r.sku || "") +
        (src.image && !b ? (needsLocation ? " · กำลังหาตำแหน่งในภาพ…" : " · โปรดเทียบจากภาพเต็มหน้า") : "")),
      note("กดค้างแล้วลากเอกสารเพื่อเลื่อนดู · ใช้ + และ − เพื่อซูม"),
      h("div", paper,
        error ||
          (!src
            ? "กำลังอ่านต้นฉบับ…"
            : src.image
              ? h(
                  "div",
                  { style: { position: "relative", width: zoom + "%" } },
                  h("img", { src: src.image, alt: meta.name, draggable:false, onLoad: focus }),
                  b &&
                    h("mark", {
                      ref: target,
                      "aria-label":"ตำแหน่งรายการที่กำลังตรวจ",
                      style: {
                        left: b[0] * 100 + "%",
                        top: b[1] * 100 + "%",
                        width: b[2] * 100 + "%",
                        height: b[3] * 100 + "%",
                      },
                    }),
                )
              : h(
                  "table",
                  { style: { fontSize: zoom * 0.15 + "px" } },
                  h("caption", null, src.sheet),
                  h(
                    "tbody",
                    null,
                    Object.entries(src.cells).map(([n, cells]) =>
                      h(
                        "tr",
                        { key: n, className:active && r.line === +n ? "ai-source-row" : "" },
                        h("th", null, n),
                        cells.map((value, i) => {
                          const hit =
                            active && r.line === +n && r.col === i + 1;
                          return h(
                            "td",
                            {
                              key: i,
                              ref: hit || (active && r.line === +n && !r.col && !i) ? target : null,
                              className: hit ? "ai-hit" : "",
                            },
                            value,
                          );
                        }),
                      ),
                    ),
                  ),
                )),
      ),
    );
  }
  const canMatch = (row) => ["draft", "reviewed", "skip"].includes(row.state);
  const restrictedKind = (row) => ["gift", "conditional", "bundle"].includes(row.kind);
  const unmatched = (row) => canMatch(row) && !row.product?.id;
  function ProductPicker({ row, rows, index, api, busy, pick, suggestions, loadingSuggestions, selected }) {
    const [show, toggle] = state(false),
      [q, setQuery] = state(row.model || row.sku || ""),
      [page, setPage] = state(1),
      [result, setResult] = state(null),
      [loading, setLoading] = state(false),
      [error, setError] = state("");
    const request = ref(0),
      searchField = ref(null);
    function update(value) {
      request.current++;
      setQuery(value);
      setPage(1);
      setResult(null);
      setError("");
      setLoading(false);
    }
    async function search(n) {
      const term = q.trim();
      if (!term) return;
      const token = ++request.current;
      setLoading(true);
      setError("");
      setResult(null);
      try {
        const response = await api(
          "ai/find?q=" + encodeURIComponent(term) + "&page=" + n,
        );
        if (request.current === token) {
          setResult(response);
          setPage(n);
        }
      } catch (e) {
        if (request.current === token) setError(e.message);
      } finally {
        if (request.current === token) setLoading(false);
      }
    }
    const candidates = show ? result?.items : suggestions;
    const searchButton = btn(row.product?.id ? "เลือกสินค้าอื่น" : "ค้นหาสินค้าอื่น", () => {
      toggle(true);
      requestAnimationFrame(() => searchField.current?.select());
    }, false, busy);
    if (!show && row.product?.id) return searchButton;
    return box(
      "picker",
      !show && h("div", { role: "status" },
        loadingSuggestions ? "กำลังค้นหาสินค้าจากชื่อรุ่น…" :
        candidates?.length ? "พบหลายรุ่น เลือกสินค้าที่ตรงกับเอกสาร" : "ยังไม่พบสินค้าที่ตรงกับเอกสาร"),
      !show && searchButton,
      show && box("bar",
        h("strong", null, "ค้นหาสินค้าใน WooCommerce"),
        btn("ปิดการค้นหา", () => toggle(false))),
      show && box(
        "bar",
        field("ชื่อสินค้า รุ่น SKU หรือ Product ID", q, update, {
          ref: searchField,
          type: "search",
          placeholder: "เช่น SM58-LC หรือ #12345",
          onKeyDown: (e) => {
            if (e.key === "Enter" && !e.nativeEvent.isComposing) {
              e.preventDefault();
              e.stopPropagation();
              search(1);
            }
          },
        }),
        btn(
          loading ? "กำลังค้นหา…" : "ค้นหา",
          () => search(1),
          true,
          loading || !q.trim(),
        ),
      ),
      show &&       box(
        "bar",
        ...[...new Set([row.model, row.sku].filter(Boolean))].map((t) =>
          h(
            "button",
            {
              key: t,
              type: "button",
              onClick: () => {
                update(t);
                searchField.current?.focus();
              },
            },
            t,
          ),
        ),
      ),
      show && h(
        "div",
        { role: "status" },
        error ||
          (result && !result.items.length
            ? "ไม่พบสินค้าที่เลือกได้ในหน้านี้ ลองใช้บางส่วนของชื่อ รุ่น หรือรหัสสินค้า"
            : result
              ? "พบ " + result.items.length + " รายการในหน้านี้"
              : "แก้คำค้นจากเอกสารแล้วกด Enter หรือค้นหา"),
      ),
      candidates?.length > 0 &&
        box(
          "matches",
          candidates.map((p) => {
            const other = rows.findIndex(
              (v, k) =>
                k !== index && v.product?.id === p.id && v.state !== "skip",
            );
            const current = p.id === row.product?.id;
            const reason = p.blocked
              ? "มีโปรชั่วคราวที่ยังไม่ปิด"
              : other >= 0
                ? "ใช้แล้วในแถว " + (other + 1)
                : current && selected
                  ? "เลือกอยู่"
                  : "";
            return h(
              "button",
              {
                key: p.id,
                type: "button",
                className: current ? "ai-current-match" : "",
                disabled: busy || !!reason,
                onClick: () => {
                  toggle(false);
                  pick(p);
                },
              },
              h("strong", null, p.name),
              p.bundle && h("span", null, "สินค้าชุด · แก้ราคาฐานของชุด"),
              p.variation && h("span", null, p.variation),
              h(
                "span",
                null,
                "SKU " +
                  (p.sku || "—") +
                  " · #" +
                  p.id +
                  " · " +
                  (p.bundle ? "ราคาฐาน " : "") + money(p.current),
              ),
              h("b", null, reason || (current ? "เลือกสินค้าที่แนะนำ" : "เลือกสินค้านี้")),
            );
          }),
        ),
      show && result &&
        (page > 1 || result.more) &&
        box(
          "bar",
          btn("ก่อนหน้า", () => search(page - 1), false, page === 1),
          "หน้า " + page,
          btn("ถัดไป", () => search(page + 1), false, !result.more),
        ),
    );
  }
  function useTeamReview(job, index, row, editing, api, open) {
    const client = ref(null);
    const [locks, setLocks] = state({});
    const [syncError, setSyncError] = state("");
    const [lease, setLease] = state(null);
    const [error, setError] = state("");
    const [retry, setRetry] = state(0);
    const base = "ai/imports/" + job.id;
    const active = job.team && editing && row && canMatch(row);
    const held = active && lease?.index === index && lease.version === row.row_version;
    effect(() => {
      if (!job.team) return;
      let live = true, running = false;
      async function refresh() {
        if (running || document.hidden) return;
        running = true;
        try {
          const update = await api(base + "?since=" + job.revision);
          if (!live) return;
          setSyncError("");
          setLocks(update.locks);
          if (update.revision > job.revision) {
            const latest = update.total === job.rows.length ? {
              ...job, revision:update.revision, state:update.state, price_job:update.price_job,
              price_settings:update.price_settings, rows:job.rows.map((item, i) => update.rows[i] || item),
            } : await api(base);
            if (live) open(previous => previous?.id === job.id && previous.revision < latest.revision ? latest : previous);
          }
        } catch (err) {
          if (live) setSyncError(err.message);
        } finally { running = false; }
      }
      refresh();
      const timer = setInterval(refresh,5000);
      document.addEventListener("visibilitychange",refresh);
      return () => {
        live = false;
        clearInterval(timer);
        document.removeEventListener("visibilitychange",refresh);
      };
    }, [job.id, job.team, job.revision]);
    effect(() => {
      setLease(null);
      setError("");
      if (!active) return;
      client.current ??= crypto.randomUUID();
      const input = {index, client:client.current, row_id:row.row_id, row_version:row.row_version};
      let live = true, token = null, claiming = false;
      const release = () => {
        if (token) api(base + "/release",{...input,token}).catch(()=>{});
      };
      async function claim() {
        if (claiming || document.hidden) return;
        claiming = true;
        try {
          const result = await api(base + "/claim",input);
          token = result.token;
          if (!live) { release(); return; }
          if (result.busy) {
            setLease(null);
            setError(result.name + " กำลังแก้แถวนี้");
          } else {
            setError("");
            setLease({index,version:row.row_version,token});
          }
        } catch (err) {
          if (live) { setLease(null); setError(err.message); }
        } finally { claiming = false; }
      }
      claim();
      const timer = setInterval(claim,30000);
      document.addEventListener("visibilitychange",claim);
      return () => {
        live = false;
        clearInterval(timer);
        document.removeEventListener("visibilitychange",claim);
        release();
      };
    }, [job.id, active, index, row?.row_version, retry]);
    return { locks, held, error, syncError, retry:()=>setRetry(n=>n+1),
      request:()=>({client:client.current,token:lease?.token,row_id:row.row_id,row_version:row.row_version,request_id:crypto.randomUUID()}) };
  }
  function Review({ job, open, run, api, busy, cfg, home, setStep }) {
    const [i, I] = state(job.resume_index ?? Math.max(0, job.rows.findIndex(row => row.state === "draft"))),
      [edit, D] = state(null),
      [filter, F] = state(""),
      [summary, U] = state(""),
      [progress, P] = state(""),
      [query, T] = state("");
    const [suggestions, setSuggestions] = state({});
    const needsSearch = row => row.state === "draft" && !row.product?.id && (row.model || row.sku);
    const [loadingSuggestions, setLoadingSuggestions] = state(job.rows.some(needsSearch));
    const [searchError, setSearchError] = state("");
    const [verified, setVerified] = state(false);
    const [reviewError, setReviewError] = state("");
    const [reviewNotice, setReviewNotice] = state("");
    const feedback = ref(null);
    const [reason, setReason] = state(null);
    const [choices, setChoices] = state({});
    const [share, setShare] = state(false);
    const [editingRow, setEditingRow] = state(null);
    const [question, setQuestion] = state("");
    const [settingsDirty, setSettingsDirty] = state(false);
    const settingsRevision = ref(null);
    const [summaryRevision, setSummaryRevision] = state(null);
    const [execution, setExecution] = state(job.price_settings?.execution||"immediate"), [date, setDate] = state(job.price_settings?.date||""), [time, setTime] = state(job.price_settings?.time||"00:00");
    const [groupName,setGroupName]=state(job.price_settings?.group_name||""),[businessNote,setBusinessNote]=state(job.price_settings?.business_note||"");
    const [plan, setPlan] = state(null), [warningAck, setWarningAck] = state(false), [excludeAck, setExcludeAck] = state(false);
    const [mergeAck,setMergeAck]=state(false);
    const [recommendation,setRecommendation]=state(null);
    const [rowPage,setRowPage]=state(1),[rowSort,setRowSort]=state("source");
    const [selectedRows,setSelectedRows]=state([]),[bulkAction,setBulkAction]=state("");
    const input = ref(),
      lock = ref(false),
      timer = ref(),
      generation = ref(0);
    const base = "ai/imports/" + job.id + "/",
      rows = job.rows,
      r = rows[i],
      d = edit || r;
    const autoEdit = r?.state === "draft" && !(r.needs_help && Number(r.last_actor) === Number(cfg.userId));
    const team = useTeamReview(job, i, r, !summary && (autoEdit || editingRow === i), api, open);
    const blocked = index => !!team.locks[index] && !(index === i && team.held);
    const waiting = row => row.state === "draft" || row.skip_reason === "paused" || row.needs_help;
    const ready = rows.filter((v) => v.state === "reviewed"),
      saved = rows.filter((v) => v.state === "saved");
    const pending = rows.flatMap((row, index) => waiting(row) ? [index] : []);
    function candidate(index) {
      const row = rows[index];
      const matches = suggestions[index];
      return choices[index] || (row?.product?.id ? row.product : matches?.length === 1 ? matches[0] : null);
    }
    const found = pending.filter(index => candidate(index)?.id || suggestions[index]?.length);
    const missing = pending.filter(index => !found.includes(index));
    const product = candidate(i);
    const selected = !!product?.id && (choices[i]?.id === product.id || r.product?.id === product.id);
    const reviewed = selected && !choices[i] && ["reviewed", "saved"].includes(d.state);
    const conflict = job.team && edit && edit.row_version !== r?.row_version;
    const editable = r && canMatch(r) && (!job.team || (team.held && !conflict));
    const skuDiffers = !!(product?.id && d?.sku && product.sku !== d.sku);
    const needsConfirmation = !!(d && product?.id && (product.bundle || restrictedKind(r) || product.id !== r.product?.id || (skuDiffers && !r.remap_reason)));
    const remapReason = reason ?? (skuDiffers && product.id === r.product?.id && r.remap_reason
      ? r.remap_reason
      : "จับคู่ตามรุ่น " + (d?.model || d?.sku || "") + " · รหัสในเอกสาร " + (d?.sku || "") + " · SKU ในร้าน " + (product?.sku || "—"));
    const canReview = editable && !!product?.id && !product.blocked &&
      (!needsConfirmation || verified) && (!skuDiffers || !!remapReason.trim());
    const filteredRows = rows.map((row, index) => ({
      row, index, delta: priceDifference(baseline(row, job.mode), row.price),
    })).filter(({row, delta, index}) => {
      const matchesStatus = !filter || filter === row.state || filter === validationState(row) ||
        (filter === "unmatched" && unmatched(row)) || (filter === "issues" && (row.error || row.warning)) ||
        (filter === "increase" && delta > 0n) || (filter === "decrease" && delta < 0n) ||
        (filter === "paused" && row.skip_reason === "paused") || (filter === "missing_product" && row.skip_reason === "missing_product") ||
        (filter === "help" && row.needs_help) || (filter === "mine" && Number(row.reviewer) === Number(cfg.userId) && row.state === "reviewed") ||
        (filter === "active" && !!team.locks[index]);
      return matchesStatus && [row.model, row.sku, row.product?.name, row.product?.sku, row.product?.id]
        .join(" ").toLowerCase().includes(query.toLowerCase());
    });
    if (rowSort !== "source") filteredRows.sort((a, b) => {
      if (a.delta === b.delta) return 0;
      if (a.delta === null) return 1;
      if (b.delta === null) return -1;
      return (a.delta < b.delta ? -1 : 1) * (rowSort === "ascending" ? 1 : -1);
    });
    const position = filteredRows.findIndex(item => item.index === i);
    const previous = filteredRows[position - 1]?.index;
    const following = filteredRows[position + 1]?.index;
    const remaining = position < 0 ? [] : filteredRows.slice(position + 1);
    const available = item => item.row.state === "draft" && !blocked(item.index) && !(item.index === i && team.error);
    const nextPending = remaining.find(available);
    const start = filteredRows.find(item => available(item) && found.includes(item.index));
    const firstPending = filteredRows.find(available);
    const pageSize = 25;
    const pageCount = Math.max(1, Math.ceil(filteredRows.length / pageSize));
    const shownPage = Math.min(rowPage, pageCount);
    const pageRows = filteredRows.slice((shownPage - 1) * pageSize, shownPage * pageSize);
    const rowLabel = ({row, index}) => "แถว " + (index + 1) + " · " + (row.model || row.sku || row.brand || "ไม่ระบุชื่อสินค้า");
    const navigation = filteredRows.map(item => h("option", {key:item.index, value:item.index},
      rowLabel(item) + " · " + states[item.row.state]));
    if (position < 0 && r) navigation.unshift(h("option", {key:i, value:i}, rowLabel({row:r,index:i}) + " · นอกตัวกรอง"));
    const pendingEdits = ref({});
    effect(() => {
      let active = true;
      if (!rows.some(needsSearch)) {
        setLoadingSuggestions(false);
        return;
      }
      setLoadingSuggestions(true);
      setSearchError("");
      async function loadSuggestions() {
        let offset = 0;
        try {
          while (active && offset !== null) {
            const result = await api("ai/imports/" + job.id + "?suggestions=" + offset);
            if (!active) return;
            setSuggestions(previous => ({ ...previous, ...result.matches }));
            offset = result.next;
          }
        } catch (error) {
          if (active) setSearchError(error.message);
        } finally {
          if (active) setLoadingSuggestions(false);
        }
      }
      loadSuggestions();
      return () => { active = false; };
    }, [job.id, rows.length]);
    const reviewCard = ref(null),confirmationHeading=ref(null),summaryTrigger=ref(null),returnFocus=ref(false);
    effect(()=>{
      if (summary==="confirm" || summary==="rollback" || (summary==="schedule"&&plan)) {
        confirmationHeading.current?.focus();
        confirmationHeading.current?.scrollIntoView({block:"start"});
        returnFocus.current=true;
      } else if (returnFocus.current&&!summary) {
        summaryTrigger.current?.focus();
        returnFocus.current=false;
      }
    },[summary,plan]);
    effect(()=>setRecommendation(null),[i,r?.row_version??job.revision]);
    async function recommend() {
      setRecommendation(null);const request={revision:job.revision,index:i};
      for(let attempt=0;attempt<40;attempt++) {
        const response=await api(base+"recommend",request);
        if(response.state==="completed") {setRecommendation(response.result);return;}
        if(response.state==="failed"||response.state==="cancelled")throw Error(response.result?.message||"AI ไม่สามารถให้คำแนะนำได้ กรุณาตรวจสอบข้อมูลด้วยตนเอง");
        await new Promise(resolve=>setTimeout(resolve,5000));
      }
      throw Error("AI ยังวิเคราะห์ไม่เสร็จ กรุณาลองเปิดคำแนะนำอีกครั้ง");
    }
    function pick(p) {
      clearTimeout(timer.current);
      setReviewError("");
      setReviewNotice("");
      setChoices(previous => ({ ...previous, [i]: p }));
      setReason(null);
      setVerified(false);
    }
    function change(patch) {
      generation.current++;
      setReviewError("");
      setReviewNotice("");
      setVerified(false);
      D({ ...d, ...patch, state: "draft", error: "" });
    }
    function move(n) {
      setReviewError("");
      setReviewNotice("");
      setEditingRow(null);
      setQuestion("");
      I(n);
      D(pendingEdits.current[n] || null);
      setVerified(false);
      setReason(null);
      if (job.team) setChoices(previous => ({...previous,[i]:null}));
    }
    effect(() => {
      if (!job.team) return;
      setVerified(false);
      setReason(null);
      setChoices(previous => ({...previous,[i]:null}));
    }, [job.team, r?.row_version]);
    effect(() => {
      if (position >= 0) setRowPage(Math.floor(position / pageSize) + 1);
    }, [i, position]);
    function openRow(n) {
      select(n);
      reviewCard.current?.scrollIntoView({ block: "start", behavior: "smooth" });
    }
    async function save({
      review = false,
      skip = false,
      missingProduct = false,
      next = null,
      discuss = false,
      exclude = false,
    } = {}) {
      if (lock.current || (job.team && !editable)) return;
      clearTimeout(timer.current);
      lock.current = true;
      const gen = generation.current;
      setReviewError("");
      setReviewNotice("");
      try {
        const result = await api(base + (discuss ? "discussion" : "rows/" + i), {
          revision: job.revision,
          ...(job.team ? team.request() : {}),
          ...(discuss ? {index:i,message:question.trim()} : {}),
          price: d.price,
          remove_sale: !!d.remove_sale,
          scheduled_review: execution === "scheduled",
          linked_sale_enabled: Object.prototype.hasOwnProperty.call(d,"linked_sale"),
          linked_sale: d.linked_sale ?? "",
          start: d.start,
          end: d.end,
          product: review ? product.id : r.product?.id ?? 0,
          overrideKind: review && restrictedKind(r) && verified,
          confirm_match: review && needsConfirmation,
          expected_product: review && needsConfirmation ? product : undefined,
          remap_reason: review && skuDiffers ? remapReason.trim() : "",
          review,
          skip,
          skip_reason: missingProduct ? "missing_product" : job.team && skip && !exclude ? "paused" : undefined,
        });
        if (job.team) open(previous => previous?.id === result.id && previous.revision <= result.revision ? result : previous);
        else open(result);
        setEditingRow(job.team && !review && !skip && !discuss ? i : null);
        setQuestion("");
        if (gen !== generation.current) return;
        D(null);
        delete pendingEdits.current[i];
        setChoices(previous => ({ ...previous, [i]: null }));
        setVerified(false);
        setReason(null);
        const updated = result.rows[i];
        if (next !== null) move(next);
        else if (review && updated.state !== "reviewed" && updated.state !== "skip") {
          setReviewError(updated.error || "ยังตรวจรายการนี้ไม่สำเร็จ กรุณาตรวจข้อมูลอีกครั้ง");
        } else if (review || skip || discuss) {
          const nextRow = remaining.find(item => result.rows[item.index].state === "draft" && !blocked(item.index) && (!discuss || item.index !== i));
          if (nextRow) {
            move(nextRow.index);
            reviewCard.current?.focus({preventScroll:true});
            reviewCard.current?.scrollIntoView({ block: "start" });
          }
          const status = discuss ? "ส่งคำถามให้ทีมแล้ว" : updated.state === "reviewed" ? "ตรวจแล้ว" :
            updated.skip_reason === "missing_product" ? "ข้าม · ไม่มีสินค้าในระบบ" :
            updated.skip_reason === "no_change" ? "ราคาเท่าเดิม จึงข้ามรายการนี้" : exclude ? "ข้ามรายการนี้แล้ว" : "พักไว้ก่อน";
          setReviewNotice("แถว " + (i + 1) + " · " + status +
            (nextRow ? "" : " · ไม่มีแถวรอตรวจถัดไปในรายการนี้"));
        }
      } catch (error) {
        setReviewError(error.message || "บันทึกรายการไม่สำเร็จ กรุณาลองอีกครั้ง");
        setVerified(false);
      } finally {
        lock.current = false;
      }
    }
    effect(() => {
      if (reviewError) feedback.current?.focus();
    }, [reviewError]);
    effect(() => {
      if (!edit) return;
      const warn = (e) => {
        e.preventDefault();
        e.returnValue = "";
      };
      window.addEventListener("beforeunload", warn);
      if (!job.team && !needsConfirmation && !restrictedKind(r)) timer.current = setTimeout(() => run(() => save()), 800);
      return () => {
        clearTimeout(timer.current);
        window.removeEventListener("beforeunload", warn);
      };
    }, [edit, job.revision, needsConfirmation]);
    function select(n) {
      if (busy || !rows[n] || n === i) return;
      if (edit && !needsConfirmation && !restrictedKind(r) && editable) return run(() => save({ next: n }));
      if (job.team && edit) {
        setReviewError("บันทึกหรือยกเลิกการแก้ไขก่อนเปลี่ยนแถว");
        return;
      }
      if (edit) pendingEdits.current[i] = edit;
      move(n);
    }
    effect(() => {
      const keys = (e) => {
        if (
          busy ||
          summary ||
          e.isComposing ||
          e.ctrlKey ||
          e.metaKey ||
          e.altKey ||
          !reviewCard.current?.contains(e.target)
        )
          return;
        if (e.key === "Escape" && edit) {
          D(null);
          return;
        }
        if (e.target === input.current && e.key === "Enter" && canReview) {
          e.preventDefault();
          run(() => save({ review: true }));
          return;
        }
        if (
          ["INPUT", "TEXTAREA", "SELECT", "BUTTON", "A"].includes(
            e.target.tagName,
          )
        )
          return;
        if (e.key === "ArrowDown" || e.key === "ArrowUp") {
          e.preventDefault();
          select(e.key === "ArrowDown" ? following : previous);
        }
        if (!editable) return;
        if (e.key === "e") input.current?.focus();
        if (e.key === "s") run(() => save({ skip: true }));
        if (e.key === "Enter" && canReview) run(() => save({ review: true }));
      };
      window.addEventListener("keydown", keys);
      return () => window.removeEventListener("keydown", keys);
    });
    const retry = (index) =>
      run(async () =>
        open(await api(base + "retry", { index, revision: job.revision })),
      );
    effect(() => {
      setStep(summary ? 3 : 2);
    }, [summary]);
    const undo = summary === "rollback",
      targets = rows
        .map((row, index) => ({ row, index }))
        .filter(({ row }) =>
          (undo ? ["saved", "undoing"] : ["reviewed", "writing"]).includes(
            row.state,
          ),
        );
    const scheduleInput = () => ({revision:job.revision,execution,date,time,datetime:date + "T" + time,group_name:groupName,business_note:businessNote});
    effect(() => {
      if (!job.team || settingsDirty) return;
      const value = job.price_settings || {execution:"immediate",date:"",time:"00:00"};
      setExecution(value.execution);
      setDate(value.date);
      setTime(value.time);
      setGroupName(value.group_name || "");
      setBusinessNote(value.business_note || "");
    }, [job.team, job.price_settings, settingsDirty]);
    function updateSettings(setter) {
      return value => { if (!settingsDirty) settingsRevision.current = job.revision; setSettingsDirty(true); setter(value); };
    }
    async function previewPriceUpdate() {
      let preview;
      try { preview=await api(base + "price-preview", scheduleInput()); }
      catch(error){if(Number.isInteger(error.data?.row_index)&&rows[error.data.row_index]){move(error.data.row_index);reviewCard.current?.scrollIntoView({block:"start"});}throw error;}
      setPlan(preview); setWarningAck(false); setExcludeAck(false);setMergeAck(false); U("schedule");
    }
    async function submitPriceUpdate() {
      let result;
      try {
        result=await api(base + "price-submit", {...scheduleInput(),revision:plan.draft_revision??job.revision,hash:plan.hash,confirmed:true,warning_ack:warningAck,exclude_ack:excludeAck,merge_ack:mergeAck});
      } catch(error) {
        if(error.status===409){U("");setPlan(null);setWarningAck(false);setExcludeAck(false);setMergeAck(false);}
        throw error;
      }
      window.location.assign(cfg.workspaceUrl + "&ai=jobs&price_job=" + encodeURIComponent(result.id));
    }
    async function execute() {
      let current = job;
      try {
        for (const [n, { index }] of targets.entries()) {
          P(n + 1 + " / " + targets.length);
          current = await api(base + summary, {
            revision: current.revision,
            confirmed: true,
            index,
          });
          open(current);
          if (
            current.rows[index].state === "writing" ||
            current.rows[index].state === "undoing"
          )
            break;
          if (n > 0 && n % 90 === 0)
            await new Promise((res) => setTimeout(res, 60000));
        }
        U("result");
        F("");
      } finally {
        P("");
      }
    }
    const after = (v) => {
      const b = v.base || v.product?.base;
      if (!b) return "—";
      const [from, to] = b.sale_dates.split("|").map(Number),
        end = Date.parse(v.end);
      return b.sale_price &&
        (!from || from * 1000 <= end) &&
        (!to || to * 1000 > end)
        ? money(b.sale_price)
        : money(b.regular_price);
    };
    const counts = box(
      "bar ai-counts",
      h("strong", null, modes[job.mode]),
      h("span", null, "ทั้งหมด " + rows.length),
      h("span", null, "ตรวจแล้ว " + ready.length),
      h("span", null, "รอตรวจ " + pending.length),
      h("span", null, "ข้าม " + rows.filter((v) => v.state === "skip" && !waiting(v)).length),
      h("span", null, "บันทึกแล้ว " + saved.length),
      h(
        "span",
        null,
        "มีข้อสังเกต " + rows.filter((v) => v.error || v.warning).length,
      ),
    );
    if (job.team && summary && summary !== "result" && !busy && (summary==="schedule"?plan?.draft_revision:summaryRevision) !== job.revision)
      return box("card",h("p",{role:"alert"},"ทีมอัปเดตรายการแล้ว กรุณาตรวจสรุปล่าสุดอีกครั้ง"),
        btn("กลับไปตรวจสอบ",()=>{U("");setPlan(null);}));
    if (summary === "schedule" && plan) return box("card",
      h("h2",{ref:confirmationHeading,tabIndex:-1},cfg.canApprovePrices === false ? "ตรวจสอบก่อนส่งอนุมัติ" : "ตรวจสอบก่อนยืนยัน"),
      h("p",null,modes[plan.type] + " · " + (plan.execution === "scheduled" ? "วันที่เริ่มใช้ราคาใหม่ " + bangkokTime(plan.effective_at) : "ปรับราคาหลังระบบดำเนินการสำเร็จ")),
      h("p",null,"พร้อมปรับราคา " + plan.items.length + " รายการ · ราคาไม่เปลี่ยน "+plan.excluded.filter(row=>row.reason==="no_change").length+" · ไม่รวม/ข้าม "+plan.excluded.filter(row=>row.reason!=="no_change").length+" รายการ · คำเตือน "+plan.items.filter(item=>item.warning).length),
      plan.items.some(item=>item.source?.bundle)&&note("สินค้าชุดใช้ราคาฐานในการปรับราคา ส่วนประกอบที่คิดราคาแยกจะบวกเพิ่มในยอดขายรวม"),
      plan.impact&&note("ราคาเพิ่ม "+plan.impact.increase+" · ราคาลด "+plan.impact.decrease+" · เพิ่ม/ลบราคาโปร "+plan.impact.sale_add_remove+" · ราคาขายจริงคงเดิม "+plan.impact.selling_unchanged+" รายการ"),
      h("details",{open:plan.items.length<=10},h("summary",null,"ดูรายการที่จะปรับราคา ("+plan.items.length+")"),h(PriceItems,{items:plan.items,api,run,busy})),
      plan.excluded.length>0&&h("details",null,h("summary",null,"ดูรายการที่ไม่ถูกปรับราคา"),h("ul",null,plan.excluded.map(row=>h("li",{key:row.index},"แถว "+(row.index+1)+" · "+exclusionLabel(row.reason))))),
      plan.execution==="scheduled"&&note("แก้ไขวันเวลา หรือยกเลิกได้ก่อนระบบเริ่มปรับราคา"),
      plan.excluded.length > 0 && h("label",null,h("input",{type:"checkbox",checked:excludeAck,onChange:e=>setExcludeAck(e.target.checked)})," รับทราบและดำเนินการเฉพาะรายการที่พร้อม"),
      cfg.canApprovePrices !== false && plan.items.some(item=>item.warning) && h("label",null,h("input",{type:"checkbox",checked:warningAck,onChange:e=>setWarningAck(e.target.checked)})," ยืนยันว่าตรวจสอบคำเตือนของทุกรายการแล้ว"),
      cfg.canApprovePrices !== false && plan.items.some(item=>item.same_time_partner) && h("label",null,h("input",{type:"checkbox",checked:mergeAck,onChange:e=>setMergeAck(e.target.checked)})," ยืนยันรวมรายการที่ตั้งไว้เวลาเดียวกันเป็นการปรับราคาคู่ โดยเก็บรายการเดิมในประวัติ"),
      cfg.canApprovePrices === false && note("ราคาใหม่จะยังไม่มีผลจนกว่าจะได้รับการอนุมัติ"),
      plan.accept_new===false&&note("ระบบพักรับรายการปรับราคาใหม่ ยังสามารถกลับไปแก้ไขและเก็บแบบร่างได้"),
      box("bar",btn("กลับไปแก้ไข",()=>{U("");setPlan(null);},false,busy),
        btn(cfg.canApprovePrices === false ? "ส่งรายการเพื่ออนุมัติ" : plan.execution === "scheduled" ? "ยืนยันการตั้งเวลาปรับราคา" : "ยืนยันการปรับราคา",()=>run(submitPriceUpdate),true,busy||plan.accept_new===false||(!excludeAck&&plan.excluded.length>0)||(cfg.canApprovePrices!==false&&((!warningAck&&plan.items.some(item=>item.warning))||(!mergeAck&&plan.items.some(item=>item.same_time_partner)))))));
    if (summary)
      return box(
        "card",
        h(
          "h2",
          {ref:confirmationHeading, tabIndex:-1},
          summary === "result"
            ? "ผลการทำรายการ"
            : undo
              ? "ตรวจสอบก่อนย้อนกลับ"
              : "ตรวจสอบก่อนปรับราคา",
        ),
        counts,
        note("เลขงาน " + job.id + " · เวลา " + cfg.timezone),
        job.mode === "permanent" &&
          !undo &&
          note("โปรถาวรเริ่มทันทีและล้างตารางราคาโปรเดิม"),
        summary !== "result" &&
          note(
            "ยืนยันเฉพาะรายการด้านล่าง รวมรายการที่แก้ราคาเอง " +
              targets.filter(({ row }) => row.price !== row.ai).length +
              " รายการ",
          ),
        box(
          "scroll",
          h(
            "table",
            null,
            h(
              "thead",
              null,
              h(
                "tr",
                null,
                [
                  "สินค้า",
                  "ราคาที่อ่านได้",
                  "ราคาเดิม (฿)",
                  "ราคาใหม่ (฿)",
                  "ส่วนต่างราคา (฿)",
                  "รายละเอียด",
                ].map((t, index) => h("th", { key: t, className: index >= 2 && index <= 4 ? "ai-price-number" : "" }, t)),
              ),
            ),
            h(
              "tbody",
              null,
              (summary === "result"
                ? rows.map((row, index) => ({ row, index }))
                : targets
              ).map(({ row: v, index }) => {
                const previous = undo ? (job.mode === "temporary" ? v.price : v.after?.[job.mode === "regular" ? "regular_price" : "sale_price"]) : baseline(v, job.mode);
                const next = undo ? (job.mode === "temporary" ? v.base?.sale_price : baseline(v, job.mode)) : v.price;
                const delta = priceDifference(previous, next);
                return h(
                  "tr",
                  { key: index },
                  h("td", null, v.product?.name || v.model, v.product?.bundle && note("ราคาฐานของชุด")),
                  h("td", null, v.ai),
                  h("td", { className: "ai-price-number" }, formatMinor(priceMinor(previous))),
                  h("td", { className: "ai-price-number" }, formatMinor(priceMinor(next))),
                  h("td", { className: "ai-price-number " + (delta > 0n ? "ai-price-increase" : delta < 0n ? "ai-price-decrease" : "") }, formatMinor(delta, true)),
                  h(
                    "td",
                    null,
                    v.error || states[v.state],
                    v.promotion && " · " + v.promotion,
                    job.mode === "temporary" &&
                      note(
                        v.start + " — " + v.end + (v.product?.bundle ? " · ราคาฐานหลังจบประมาณ " : " · หลังจบประมาณ ") + after(v),
                      ),
                    v.op && note(v.op),
                  ),
                );
              }),
            ),
          ),
        ),
        box(
          "bar",
          btn("กลับไปตรวจสอบ", () => U(""), false, busy),
          summary !== "result" &&
            btn(
              progress ||
                "ยืนยัน" +
                  (undo ? "ย้อนกลับ " : "ปรับราคา ") +
                  targets.length +
                  " รายการ",
              () => run(execute),
              true,
              busy || !targets.length,
            ),
        ),
      );
    const oldPrice = d ? baseline({ ...d, product },job.mode) : null;
    const delta = priceDifference(oldPrice,d?.price);
    const warningBaseline = priceMinor(oldPrice || product?.base?.regular_price);
    const warningDelta = priceDifference(oldPrice || product?.base?.regular_price,d?.price);
    function rowStatus(row, index) {
      const lease = team.locks[index];
      const status = row.needs_help ? "ขอให้ช่วยตรวจ" : row.skip_reason === "paused" ? "พักไว้ก่อน" :
        row.skip_reason === "missing_product" ? "ข้าม · ไม่มีสินค้าในระบบ" :
        row.state === "draft" && unmatched(row) ? (candidate(index)?.id ? "รอตรวจ · พบสินค้าใกล้เคียง" : "รอตรวจ · ค้นหาสินค้า") :
        job.mode === "temporary" ? states[row.state] : (validationLabels[validationState(row)] || states[row.state]);
      return h("td",null, status,
        lease ? note("กำลังตรวจโดย " + lease.name) : job.team && row.last_editor && note("ล่าสุด · " + row.last_editor),
        row.error && note(row.error));
    }
    const selectedCount=selectedRows.length;
    const selectable = row => !job.team && !row.product?.bundle && ["draft","reviewed"].includes(row.state) && !restrictedKind(row) &&
      row.method === "SKU" && !!row.product?.id && row.product.sku === row.sku;
    const pageSelection=[...new Set([...selectedRows,...pageRows.filter(({row})=>selectable(row)).map(({index})=>index)])];
    async function applyBulk() {
      const updated=await api(base+bulkAction,{revision:job.revision,indices:selectedRows,confirmed:true,scheduled_review:execution==="scheduled"});open(updated);setSelectedRows([]);setBulkAction("");
    }
    return h(
      wp.element.Fragment,
      null,
      box(
        "bar",
        counts,
        box("grow"),
        edit ? "กำลังแก้ไข…" : Object.keys(pendingEdits.current).length ? "มีรายการที่ยังไม่ได้บันทึก" : "บันทึกร่างแล้ว",
        btn("กลับหน้างาน", home, false, busy || !!edit),
        !job.team && cfg.canApprovePrices && Number(job.actor) === Number(cfg.userId) &&
          btn("เปิดเป็นงานทีม",()=>setShare(true),false,busy||!!edit||!!Object.keys(pendingEdits.current).length),
      ),
      share && box("card",
        h("p",null,"แอดมินที่จัดการราคาได้ทุกคนจะเปิดเอกสารนี้ ตรวจ แก้ไข และยืนยันราคาได้ งานนี้จะอยู่ในรายการงานทีมจนถึงวันหมดอายุเดิม"),
        box("bar",btn("ยกเลิก",()=>setShare(false),false,busy),
          settingsDirty && note("บันทึกการตั้งค่าการปรับราคาก่อนเปิดงานทีม"),
          btn("ยืนยันเปิดงานทีม",()=>run(async()=>{
            open(await api(base+"team",{revision:job.revision}));
            setShare(false);
            setSelectedRows([]);
            setBulkAction("");
          }),true,busy||!!edit||settingsDirty))),
      job.team && box("bar ai-team-status",
        h("strong",null,"งานทีม · มีข้อสรุปแล้ว "+(rows.length-pending.length)+"/"+rows.length+" แถว"),
        "ฉันตรวจแล้ว "+ready.filter(row=>Number(row.reviewer)===Number(cfg.userId)).length+" · กำลังตรวจ "+Object.keys(team.locks).length,
        job.expires && job.expires*1000-Date.now()<86400000 && note("งานจะหมดอายุ "+bangkokTime(job.expires)),
        team.syncError && h("span",{role:"alert"},"อัปเดตจากทีมไม่สำเร็จ · "+team.syncError)),
      rows.length > 0 && box("review-next",
        h("div", {role:"status"},
          h("strong", null, loadingSuggestions ? "กำลังค้นหาสินค้าในร้าน…" :
            searchError ? "ค้นหาอัตโนมัติไม่สำเร็จ กรุณาค้นหาสินค้าในแต่ละแถว" :
            pending.length ? "พบสินค้าใกล้เคียง " + found.length + " รายการ · ยังไม่พบสินค้า " + missing.length + " รายการ" :
            ready.length ? "ตรวจครบแล้ว เปิดสรุปเพื่อตรวจราคาก่อนยืนยัน" : "เลือกรายการในตารางเพื่อกลับมาตรวจอีกครั้ง"),
          pending.length > 0 && note("ตรวจราคาตามลำดับในตาราง หากยังจับคู่ไม่ได้ให้กด “พักไว้ก่อน”")),
        box("bar",
          firstPending && btn(job.team ? "ตรวจแถวว่างถัดไป" : start ? "เริ่มตรวจรายการที่พบสินค้า" : "ตรวจรายการที่รอ",
            () => openRow((job.team ? nextPending || firstPending : start || firstPending).index), !ready.length, busy || loadingSuggestions),
          job.team && pending.some(index=>rows[index].skip_reason==="paused") &&
            btn("ดูแถวที่พักไว้",()=>{F("paused");T("");openRow(pending.find(index=>rows[index].skip_reason==="paused"));},false,busy||!!edit),
          job.team && rows.some(row=>row.needs_help) &&
            btn("ดูแถวที่ขอให้ช่วยตรวจ",()=>{F("help");T("");openRow(rows.findIndex(row=>row.needs_help));},false,busy||!!edit),
          btn("ดูสรุป " + ready.length + " รายการ",
            () => job.mode === "temporary" ? (setSummaryRevision(job.revision),U("confirm")) : run(previewPriceUpdate),
            ready.length > 0, busy || !!edit || (job.team && (pending.length > 0 || settingsDirty || !!Object.keys(team.locks).length || team.held)) ||
              !rows.some(v => ["reviewed", "writing"].includes(v.state)) ||
              (job.mode!=="temporary" && execution==="scheduled" && (!date || !time)), {ref:summaryTrigger})),
        ready.length > 0 && pending.length > 0 && note(job.team ? "ตรวจรายการค้างให้ครบก่อนยืนยัน · ยังรอตรวจ " + pending.length + " รายการ" :
          "สรุปเฉพาะรายการที่ตรวจแล้ว · ยังรอตรวจ " + pending.length + " รายการ")),

      job.mode !== "temporary" && box("card ai-schedule-panel",
          h("h2",null,"ตั้งค่าการปรับราคา"),
          h(ChoiceGroup,{legend:"ราคาใหม่มีผลเมื่อใด?",name:"price-execution",value:execution,onChange:updateSettings(setExecution),choices:executionChoices}),
          execution==="scheduled" && box("bar",field("วันที่เริ่มใช้ราคาใหม่",date,updateSettings(setDate),{type:"date"}),field("เวลาเริ่มใช้ราคาใหม่",time,updateSettings(setTime),{type:"time"}),note("เวลาประเทศไทย (GMT+7) · 00:00 น. คือเวลาเริ่มต้นของวันที่เลือก · ตั้งล่วงหน้าอย่างน้อย "+(cfg.priceLeadSeconds||60)+" วินาที")),
          h("details",null,h("summary",null,"ชื่อชุดและหมายเหตุ (ถ้ามี)"),field("ชื่อชุดปรับราคา",groupName,updateSettings(setGroupName),{maxLength:120}),field("หมายเหตุ",businessNote,updateSettings(setBusinessNote),{maxLength:300})),
          job.team && settingsDirty && settingsRevision.current!==job.revision && note("งานมีการเปลี่ยนแปลง กรุณาตรวจการตั้งค่าล่าสุดก่อนแก้ไขอีกครั้ง"),
          job.team && settingsDirty && btn("ใช้การตั้งค่าล่าสุด",()=>setSettingsDirty(false),false,busy),
          btn("บันทึกการตั้งค่าแบบร่าง",()=>run(async()=>{open(await api(base+"price-settings",{...scheduleInput(),revision:job.team?settingsRevision.current:job.revision}));setSettingsDirty(false);}),false,busy||!!edit)),
      rows.some((row) => row.origin === "pdf_table") &&
        note("อ่านจากตาราง PDF โดยตรง " + rows.filter((row) => row.origin === "pdf_table").length + " รายการ" +
          (rows.some((row) => row.origin !== "pdf_table") ? " · รายการอื่นอ่านผ่าน AI" : " · ไม่เรียก AI")),
      job.pages.some((p) => p.state !== "ok") &&
        note("บางหน้าอ่านไม่ได้หรือไม่มีรายการ ตรวจสอบในเมนูหน้าเอกสาร"),
      box(
        "split",
        h(Source, { job, r, index:i, cfg, api, busy: busy || !!edit, retry, manualMap:(index,mapping)=>run(async()=>open(await api(base+"manual-map",{revision:job.revision,index,...mapping}))) }),
        h("div", { className: "ai-card", ref: reviewCard, tabIndex:0, role:"region","aria-label":"ตรวจสอบรายการสินค้า" },
          d
            ? h(
                wp.element.Fragment,
                null,
                box(
                  "bar",
                  btn("←", () => select(previous), false, busy || previous === undefined,{"aria-label":"รายการก่อนหน้า"}),
                  h("select", {value:i, disabled:busy, "aria-label":"เลือกรายการในเอกสาร",
                    onChange:e=>select(+e.target.value)}, navigation),
                  btn("→", () => select(following), false, busy || following === undefined,{"aria-label":"รายการถัดไป"}),
                ),
                h("h2", null, rowLabel({row:d,index:i})),
                note(
                  "รหัสในเอกสาร " +
                    (d.sku || "—") +
                    " · " +
                    ({
                      fixed: "ราคาขาย",
                      gift: "ของแถม",
                      conditional: "มีเงื่อนไข",
                      bundle: "ราคาชุด",
                    }[d.kind] || "ตรวจประเภทโปร") + (d.originalKind ? " · ผู้ตรวจแก้ประเภทโปรแล้ว" : ""),
                ),
                product?.id && h("div", {
                  className: "ai-current-product" + (selected ? " ai-product-selected" : ""),
                  role: "group", "aria-label": "สินค้าในร้านสำหรับแถวนี้",
                },
                  box("bar",
                    h("strong", null, selected ? "สินค้าที่เลือก" : "สินค้าที่ระบบแนะนำ"),
                    h("span", {className:"ai-product-status"},
                      product.bundle ? "สินค้าชุด · "+(reviewed ? states[d.state] : "ราคาฐาน") : reviewed ? states[d.state] : selected ? "รอตรวจราคา" : "ยังไม่ได้ยืนยันการจับคู่")),
                  h("strong", {className:"ai-product-title"}, product.name),
                  product.variation && h("div", {className:"ai-product-variant"}, product.variation),
                  box("bar ai-product-ids",
                    h("span", null, "SKU ", h("strong", null, product.sku || "—")),
                    h("span", null, "Product ID ", h("strong", null, "#" + product.id))),
                  skuDiffers && note("SKU ต่างจากรหัสในเอกสาร โปรดเทียบรุ่นและรายละเอียดก่อนยืนยัน"),
                  product.bundle && note(product.bundle==="individual" ?
                    "แก้เฉพาะราคาฐานของชุด ราคาขายรวมจะบวกส่วนประกอบที่คิดราคาแยก" :
                    "แก้เฉพาะราคาฐานของชุด")),
                job.team && canMatch(r) && !editable && !conflict && box("bar",
                  team.error ? h("span",{role:"status"},team.error) : blocked(i) ? "กำลังตรวจโดย "+team.locks[i].name :
                    autoEdit || editingRow === i ? "กำลังเปิดแถว…" : r.needs_help ? "รอทีมช่วยตรวจ" : states[r.state],
                  team.error ? btn("ลองเปิดอีกครั้ง",team.retry,false,busy) :
                    !blocked(i) && !autoEdit && editingRow!==i && btn("กลับมาแก้รายการนี้",()=>setEditingRow(i),false,busy)),
                job.team && r.last_edit && note("แก้ไขล่าสุดโดย "+r.last_editor+" · "+bangkokTime(r.last_edit)),
                conflict && box("card",h("p",{role:"alert"},"มีการแก้ไขแถวนี้ระหว่างที่คุณเปิดอยู่ · ราคาของคุณ "+money(edit.price)+" · ราคาล่าสุด "+money(r.price)),
                  btn("ใช้ข้อมูลล่าสุด",()=>{D(null);setChoices(old=>({...old,[i]:null}));setVerified(false);setReason(null);},false,busy)),
                (job.team ? editable : canMatch(r)) &&
                  h(ProductPicker, {
                    key: i,
                    row: { ...d, product },
                    selected,
                    suggestions: suggestions[i],
                    loadingSuggestions,
                    rows,
                    index: i,
                    api,
                    busy,
                    pick,
                  }),
                box(
                  "prices",
                  box(
                    "value",
                    product?.bundle ? "ราคาฐานของชุด" : "ราคาบนเว็บ",
                    h("strong", null, money(product?.current)),
                  ),
                  box(
                    "value",
                    product?.bundle ? "ราคาปกติของชุด" : "ราคาปกติ",
                    h("strong", null, money(product?.base?.regular_price)),
                  ),
                  box(
                    "value",
                    d.origin === "pdf_table" ? "ราคาจากตาราง PDF" : d.origin === "price_template" ? "ราคาจากไฟล์" : "AI อ่านได้",
                    h(
                      "strong",
                      null,
                      /^\d+$/.test(d.ai) ? money(d.ai) : d.ai || "—",
                    ),
                  ),
                ),
                field(
                  product?.bundle ? "ราคาฐานใหม่ของชุด (บาท)" : "ราคาที่จะปรับ (บาท)",
                  d.price,
                  (price) => change({ price }),
                  {
                    className: "ai-price",
                    inputMode: "decimal",
                    ref: input,
                    disabled: !editable || !!d.remove_sale,
                    readOnly: busy,
                    onFocus: (e) => e.target.select(),
                  },
                ),
                job.mode === "permanent" && editable && h("label",null,h("input",{type:"checkbox",checked:!!d.remove_sale,onChange:e=>change({remove_sale:e.target.checked,price:e.target.checked?"":d.ai})})," ลบราคาโปรถาวรอย่างชัดเจน"),
                job.mode === "regular" && editable && product?.base?.sale_price && h("details",null,h("summary",null,"ปรับราคาโปรถาวรที่เชื่อมโยง"),
                  h("label",null,h("input",{type:"checkbox",checked:Object.prototype.hasOwnProperty.call(d,"linked_sale"),onChange:e=>{if(e.target.checked)change({linked_sale:product.base.sale_price});else{const next={...d};delete next.linked_sale;generation.current++;D({...next,state:"draft"});}}})," เปลี่ยนราคาโปรพร้อมราคาปกติ"),
                  Object.prototype.hasOwnProperty.call(d,"linked_sale")&&h(wp.element.Fragment,null,field("ราคาโปรใหม่",d.linked_sale,linked_sale=>change({linked_sale}),{inputMode:"decimal"}),btn("ลบราคาโปรเดิม",()=>change({linked_sale:""}),false,busy),d.linked_sale===""&&note("ยืนยันลบราคาโปรเมื่อปรับราคาปกติ"))),
                box(
                  "bar",
                  d.price !== d.ai && "แก้ไขจากค่า AI",
                  editable && d.price !== d.ai &&
                    btn(
                      "คืนค่า AI",
                      () => change({ price: d.ai }),
                      false,
                      busy,
                    ),
                  product?.id && delta !== null && "ส่วนต่างราคา " + formatMinor(delta, true) + " ฿",
                ),
                job.mode === "temporary" &&
                  box(
                    "bar",
                    field("เริ่มโปร", d.start, (start) => change({ start }), {
                      type: "datetime-local",
                      disabled: !editable,
                      readOnly: busy,
                    }),
                    field("สิ้นสุด", d.end, (end) => change({ end }), {
                      type: "datetime-local",
                      disabled: !editable,
                      readOnly: busy,
                    }),
                  ),
                !job.team && job.mode === "temporary" &&
                  editable &&
                  btn(
                    "ใช้วันที่นี้กับแถวที่ยังไม่มีวันที่ในไฟล์เดียวกัน",
                    () =>
                      run(async () =>
                        open(
                          await api(base + "dates", {
                            revision: job.revision,
                            index: i,
                          }),
                        ),
                      ),
                    false,
                    busy || !!edit || !d.start || !d.end,
                  ),
                job.mode === "temporary" &&
                  note(
                    "เวลา " +
                      cfg.timezone +
                      " · หากเวลาเริ่มผ่านแล้วจะเริ่มหลังยืนยัน · หลังจบประมาณ " +
                      after({ ...d, product }),
                  ),
                job.mode === "permanent" &&
                  note(execution==="scheduled"?"ราคาโปรถาวรมีผลตามวันที่และเวลาที่อนุมัติ โดยไม่มีวันสิ้นสุด":"ราคาโปรถาวรมีผลหลังยืนยันและระบบบันทึกสำเร็จ โดยไม่มีวันสิ้นสุด"),
                warningBaseline !== null && warningBaseline > 0n && warningDelta !== null &&
                  (warningDelta < 0n ? -warningDelta : warningDelta) * 100n >=
                    BigInt((job.mode==="temporary"?cfg.warningPercent:cfg.priceWarningPercent)||50) * warningBaseline &&
                  note(
                    "⚠ ราคาเปลี่ยนเกินเกณฑ์ " +
                      ((job.mode==="temporary"?cfg.warningPercent:cfg.priceWarningPercent)||50) +
                      "% โปรดตรวจอีกครั้ง",
                  ),
                d.warning && h("details", {className:"ai-review-note"},
                  h("summary", null, "ข้อสังเกตจากเอกสาร"), note(d.warning)),
                job.mode!=="temporary"&&editable&&r.product?.id&&!needsConfirmation&&(d.warning||d.error||warningDelta!==null)&&h("details",null,h("summary",null,"คำแนะนำสำหรับการตรวจสอบราคา"),
                  btn("ขอคำแนะนำจาก AI",()=>run(recommend),false,busy||!!edit),recommendation&&h("div",null,note(recommendation.reason),recommendation.action==="keep_current"&&btn("ใช้ราคาปัจจุบันในแบบร่าง",()=>change({price:product.base[job.mode==="regular"?"regular_price":"sale_price"],remove_sale:job.mode==="permanent"&&!product.base.sale_price}),false,busy),note("การเลือกคำแนะนำจะเปลี่ยนเฉพาะแบบร่าง และต้องตรวจสอบใหม่"))),
                product?.blocked && note("พบโปรชั่วคราวที่ยังไม่ปิด กรุณาพักรายการนี้"),
                !reviewError && d.error && !restrictedKind(r) && (!product?.id || r.product?.id === product.id) &&
                  h("p", { className: "ai-error" }, d.error),
                editable && needsConfirmation && box("review-confirm",
                  h("label", {className:"ai-kind-confirm"},
                    h("input", {type:"checkbox", checked:verified, disabled:busy,
                      onChange:e=>setVerified(e.target.checked)}),
                    product.bundle ? " ยืนยันว่าเป็นสินค้าชุดเดียวกัน และ"+(d.remove_sale ? "ต้องการลบราคาโปรของชุด" :
                      "ราคา "+money(d.price)+" เป็นราคาฐานของชุดตามเอกสาร") :
                      " ยืนยันว่าเป็นสินค้าเดียวกัน และราคา " + money(d.price) +
                      " ใช้ขายสินค้านี้ได้โดยไม่มีเงื่อนไขเพิ่มเติม"),
                  skuDiffers && h("details", null,
                    h("summary", null, "เหตุผลที่ SKU ต่างกัน · แก้ไขได้"),
                    field("เหตุผลเมื่อเลือก SKU ต่างจากเอกสาร", remapReason, setReason, {maxLength:300,readOnly:busy})),
                  skuDiffers && !remapReason.trim() && note("กรุณาระบุเหตุผลที่เลือก SKU ต่างจากเอกสาร")),
                reviewError && h("div", {ref: feedback, tabIndex: -1, role: "alert", className: "ai-error"},
                  reviewError, " · ", link(location.href, "โหลดงานล่าสุด")),
                reviewNotice && h("p", {role:"status",className:"ai-ok"}, reviewNotice),
                job.team && r.discussion?.length > 0 && box("ai-team-notes",h("strong",null,"ข้อความจากทีม"),
                  r.discussion.map((item,n)=>h("p",{key:n},item.name+" · "+bangkokTime(item.time)+" · "+item.message))),
                job.team && editable && h("details",null,h("summary",null,"ขอให้ช่วยตรวจ"),
                  field("จุดที่อยากให้ทีมช่วยดู",question,setQuestion,{maxLength:300,readOnly:busy}),
                  btn("ส่งให้ทีมตรวจ",()=>run(()=>save({discuss:true})),false,busy||!!edit||!question.trim())),
                editable && nextPending && note("รอตรวจถัดไป · " + rowLabel(nextPending)),
                editable && position < 0 && note("แถวนี้อยู่นอกตัวกรอง เลือกแถวในตารางเพื่อทำต่อ"),
                editable && box("bar ai-review-actions",
                  btn(busy && lock.current ? "กำลังบันทึกรายการ…" : nextPending ? "ยืนยันรายการนี้และไปต่อ" : "ยืนยันรายการนี้", () => run(() => save({ review: true })), true, busy || !canReview),
                  !selected && !product?.bundle && btn("ข้าม · ไม่มีสินค้าในระบบ", () => run(() => save({skip:true, missingProduct:true})), false, busy || r.skip_reason === "missing_product"),
                  btn("พักไว้ก่อน", () => run(() => save({ skip: true })), false, busy),
                  job.team && r.skip_reason==="paused" && btn("ข้ามรายการนี้",()=>run(()=>save({skip:true,exclude:true})),false,busy),
                  job.team && edit && btn("บันทึกร่าง",()=>run(()=>save()),false,busy||needsConfirmation||restrictedKind(r))),
                job.team && edit && btn("ยกเลิกการแก้ไข",()=>{D(null);setVerified(false);setReviewError("");},false,busy),
                !product?.id && editable && note("ค้นหาด้วยชื่อรุ่นหรือ SKU ในร้าน หากยังไม่แน่ใจให้พักไว้ก่อน"),
              )
            : "ไม่พบสินค้า ลองอ่านหน้าที่มีปัญหาใหม่",
        ),
      ),
      box("card",
        box("review-table",box(
          "bar",
          field("ค้นหารายการ", query, value=>{T(value);setRowPage(1);}),
          options(filter, value=>{F(value);setRowPage(1);}, {
            "": "ทุกสถานะ",
            unmatched: "ยังไม่จับคู่ (" + rows.filter(unmatched).length + ")",
            issues:"ต้องตรวจสอบ",increase:"ราคาเพิ่ม",decrease:"ราคาลด",
            paused:"พักไว้ก่อน",missing_product:"ไม่มีสินค้าในระบบ",
            ...(job.team?{active:"กำลังตรวจ",mine:"ฉันตรวจแล้ว",help:"ขอให้ช่วยตรวจ"}:{}),
            ...states,...(job.mode!=="temporary"?validationLabels:{}),
          },"สถานะรายการ"),
          h("label",null,"เรียงตาม",options(rowSort,value=>{setRowSort(value);setRowPage(1);},{source:"ลำดับเอกสาร",ascending:"ส่วนต่างน้อยไปมาก",descending:"ส่วนต่างมากไปน้อย"})),
          box("grow"),
          cfg.canApprovePrices!==false&&cfg.canRollback &&
            btn(
              "ตรวจสอบการย้อนกลับ",
              () => {setSummaryRevision(job.revision);U("rollback");},
              false,
              busy ||
                !!edit ||
                !rows.some((v) => ["saved", "undoing"].includes(v.state)),
            ),
        ),
        execution==="scheduled"&&note("ราคาเดิมในตารางนี้คือราคาปัจจุบัน · ตรวจสอบสรุปเพื่อดูราคาตามลำดับเวลาที่มีผล"),
        (pageSelection.length > 0 || selectedCount > 0) && box("bar",btn("เลือกแถวบนหน้านี้",()=>setSelectedRows(pageSelection),false,busy||pageSelection.length>50),btn("ล้างการเลือก",()=>setSelectedRows([]),false,busy||!selectedCount),"เลือก "+selectedCount+" / 50 แถว",btn("ตรวจสอบแถวที่เลือก",()=>setBulkAction("bulk-review"),false,busy||!!edit||!selectedCount),btn("ไม่รวมแถวที่เลือก",()=>setBulkAction("bulk-exclude"),false,busy||!!edit||!selectedCount)),
        bulkAction&&box("card",h("p",null,bulkAction==="bulk-review"?"ยืนยันว่าได้ตรวจต้นฉบับและราคาของแถวที่เลือก "+selectedCount+" แถวแล้ว ระบบจะตรวจเฉพาะ SKU ที่จับคู่ชัดเจน":"ยืนยันไม่รวม "+selectedCount+" แถวจากชุดปรับราคา"),box("bar",btn("กลับ",()=>setBulkAction("")),btn("ยืนยันการเลือก",()=>run(applyBulk),true,busy))),
        !filteredRows.length?note("ไม่พบรายการที่ตรงกับตัวกรอง"):box("scroll",h("table",null,h("thead",null,h("tr",null,[...(job.team?[]:["เลือก"]),"สินค้า / SKU","ราคาเดิม (฿)","ราคาใหม่ (฿)","ส่วนต่างราคา (฿)","สถานะ",""].map((title,index)=>h("th",{key:title,scope:"col",className:index>(job.team?0:1)&&index<(job.team?4:5)?"ai-price-number":""},title)))),
          h("tbody",null,pageRows.map(({row:v,index:k,delta})=>h("tr",{key:k, "aria-current": i===k ? "true" : undefined},!job.team&&h("td",null,h("input",{type:"checkbox","aria-label":"เลือกแถว "+(k+1),checked:selectedRows.includes(k),disabled:busy||(!selectedRows.includes(k)&&selectedCount>=50)||!selectable(v),onChange:e=>setSelectedRows(e.target.checked?[...selectedRows,k]:selectedRows.filter(index=>index!==k))})),h("td",null,h("strong",null,rowLabel({row:v,index:k})),note(v.sku),v.product?.id&&note(v.product.name+" · "+v.product.sku)),h("td",{className:"ai-price-number"},formatMinor(priceMinor(baseline(v,job.mode)))),h("td",{className:"ai-price-number"},formatMinor(priceMinor(v.price))),h("td",{className:"ai-price-number "+(delta>0n?"ai-price-increase":delta<0n?"ai-price-decrease":"")},formatMinor(delta,true)),rowStatus(v,k),h("td",null,h("button",{type:"button","aria-pressed":i===k,disabled:busy,onClick:()=>openRow(k)},i===k?(job.team&&!editable?"กำลังดู":"กำลังตรวจ"):"ตรวจสอบ"))))))),
        box("bar",btn("ก่อนหน้า",()=>setRowPage(shownPage-1),false,busy||shownPage<=1),"หน้า "+shownPage+" / "+pageCount+" · "+filteredRows.length+" รายการ",btn("ถัดไป",()=>setRowPage(shownPage+1),false,busy||shownPage>=pageCount))),
      ),
    );
  }
  function gatewayDuration(seconds) {
    if (!Number.isFinite(seconds) || seconds < 0) return "—";
    const value = Math.floor(seconds);
    return value < 60 ? value + " วินาที" : Math.floor(value / 60) + " นาที " + (value % 60) + " วินาที";
  }
  const priceJobStates = {pending_approval:"รออนุมัติ",scheduled:"ตั้งเวลาไว้",processing:"กำลังปรับราคา",needs_review:"ต้องตรวจสอบ",completed:"สำเร็จ",partial_success:"สำเร็จบางส่วน",failed:"ไม่สำเร็จ",cancelled:"ยกเลิก",changes_requested:"ส่งกลับแก้ไข",rejected:"ไม่อนุมัติ",superseded:"ถูกแทนที่",sync_pending:"ปรับราคาแล้ว · กำลังอัปเดตหน้าร้าน",sync_failed:"ปรับราคาแล้ว · ต้องตรวจสอบหน้าร้าน"};
  const auditLabels={...priceJobStates,submitted:"ส่งรายการเพื่ออนุมัติ",confirmed:"ยืนยันรายการ",approved:"อนุมัติรายการ",price_committed:"บันทึกราคาแล้ว",item_superseded:"แทนที่รายการสินค้า",dependency_cancelled:"รายการที่เกี่ยวข้องต้องตรวจสอบใหม่",sync_retry:"ลองอัปเดตหน้าร้านใหม่",reconciled_receipt:"ตรวจพบผลคำสั่งเดิม",reconciled_uncommitted:"ตรวจพบคำสั่งเดิมยังไม่บันทึก",rules_updated:"เปลี่ยนกฎการปรับราคา",execution_controls_changed:"เปลี่ยนการควบคุมงาน"};
  const ruleLabels={warning_percent:"เกณฑ์คำเตือน (%)",lead_seconds:"เวลาขั้นต่ำ (วินาที)",grace_seconds:"เวลาล่าช้าที่อนุญาต (วินาที)",below_cost:"ราคาขายต่ำกว่าต้นทุน",missing_cost:"ไม่มีข้อมูลต้นทุน",cost_basis_confirmed:"ยืนยันฐานต้นทุน",email_notifications:"การแจ้งเตือนอีเมล",accept_new:"รับรายการใหม่",execute:"ดำเนินงาน",version:"เวอร์ชัน"};
  const auditValue=value=>typeof value==="boolean"?(value?"เปิด":"ปิด"):({warning:"เตือน",block:"ไม่อนุญาต",allow:"อนุญาต"}[value]||String(value??"—"));
  function AuditList({events}) {
    return events.length?h("ul",null,events.map((event,index)=>{
      let data={};try{data=typeof event.payload==="string"?JSON.parse(event.payload):event.payload||{};}catch{}
      const changed=Object.keys(data.after||{}).filter(key=>key in ruleLabels&&data.before?.[key]!==data.after[key]);
      return h("li",{key:event.id||index},h("strong",null,auditLabels[event.action]||"อัปเดตรายการ"),note(bangkokTime(event.created_at)+" · "+(event.actor_name||"#"+event.actor)),
        data.reason&&note("เหตุผล: "+data.reason),data.effective_at&&note("เวลามีผล "+bangkokTime(data.effective_at)),
        data.counts&&note("สำเร็จ "+(data.counts.applied||0)+" · ไม่สำเร็จ "+((data.counts.blocked||0)+(data.counts.failed||0)+(data.counts.unknown||0))),
        changed.length>0&&h("ul",null,changed.map(key=>h("li",{key},ruleLabels[key]+": "+auditValue(data.before?.[key])+" → "+auditValue(data.after[key])))));
    })):note("ยังไม่มีประวัติการดำเนินการ");
  }
  function bangkokTime(epoch) {
    return Number(epoch)>0 ? new Intl.DateTimeFormat("th-TH",{dateStyle:"medium",timeStyle:"short",timeZone:"Asia/Bangkok",hourCycle:"h23"}).format(new Date(Number(epoch)*1000)) + " (GMT+7)" : "—";
  }
  function PriceSourcePreview({jobId,item,api,run,busy}) {
    const [source,setSource]=state(null);
    const paper = usePaperDrag();
    return h("div",null,btn(source?"ปิดต้นฉบับ":"ดูต้นฉบับ",()=>source?setSource(null):run(async()=>setSource(await api("ai/price-jobs/"+jobId+"/source/"+item.source.page))),false,busy),
      source&&h("div",paper,source.image?h("img",{src:source.image,draggable:false,alt:"หน้าต้นฉบับ"}):h("table",null,h("caption",null,source.sheet),h("tbody",null,Object.entries(source.cells||{}).map(([number,cells])=>h("tr",{key:number},h("th",{scope:"row"},number),cells.map((value,index)=>h("td",{key:index,className:Number(number)===item.source.line&&index+1===item.source.col?"ai-hit":""},value))))))));
  }
  function PriceTimeline({item,api,run,busy}) {
    const [data,setData]=state(null);
    return h("div",null,btn(data?"ปิดลำดับเวลา":"ดูรายการราคาตามลำดับเวลา",()=>data?setData(null):run(async()=>setData(await api("ai/products/"+item.product_id+"/price-timeline"))),false,busy),
      data&&h("div",null,note("ปัจจุบัน: ราคาปกติ "+money(data.current.regular_price)+" · ราคาโปร "+money(data.current.sale_price)),
        h("ul",null,data.future.map(entry=>h("li",{key:entry.job_id+entry.field},bangkokTime(entry.effective_at)+" · ราคาปกติ "+money(entry.target.regular_price)+" · ราคาโปร "+money(entry.target.sale_price)))),
        data.events.length>0&&h("details",null,h("summary",null,"ประวัติราคาที่เปลี่ยนแล้ว"),h("ul",null,data.events.map(event=>h("li",{key:event.id},event.created_at+" UTC · "+event.field+" · "+event.old_value+" → "+event.new_value))))));
  }
  function PriceItems({items,jobId,api,run,busy}) {
    return box("scroll",h("table",null,h("thead",null,h("tr",null,
      ["สินค้า / SKU","ราคาเดิม (฿)","ราคาใหม่ (฿)","ส่วนต่างราคา (฿)","สถานะ"].map((title,index)=>h("th",{key:title,scope:"col",className:index>0&&index<4?"ai-price-number":""},title)))),
      h("tbody",null,items.map(item=>{
        const delta=priceDifference(item.base[item.field],item.target[item.field]);
        return h("tr",{key:item.operation_id||item.product_id},h("td",null,h("strong",null,item.name),note(item.sku)),
          h("td",{className:"ai-price-number"},formatMinor(priceMinor(item.base[item.field]))),h("td",{className:"ai-price-number"},formatMinor(priceMinor(item.target[item.field]))),
          h("td",{className:"ai-price-number "+(delta>0n?"ai-price-increase":delta<0n?"ai-price-decrease":"")},formatMinor(delta,true)),
          h("td",null,item.state?({pending:"รอดำเนินการ",applied:"ปรับราคาแล้ว",blocked:"ไม่ได้ปรับราคา",failed:"ดำเนินการไม่สำเร็จ",unknown:"ต้องตรวจผล",cancelled:"ยกเลิก",superseded:"รวมกับรายการใหม่"}[item.state]||item.state):item.warning?"ต้องยืนยันคำเตือน":"พร้อม",
            item.sync_state&&item.sync_state!=="not_required"&&note(({pending:"รออัปเดตหน้าร้าน",accepted:"แคชรับคำขอแล้ว",failed:"อัปเดตหน้าร้านไม่สำเร็จ",unverified:"ยังไม่ยืนยันหน้าร้าน",unavailable:"ยังตรวจสถานะหน้าร้านไม่ได้"})[item.sync_state]),
            item.warning?.percent&&note("ราคาเปลี่ยนถึงเกณฑ์ "+item.warning.percent+"%"),item.warning?.below_cost&&note("ราคาขายต่ำกว่าต้นทุน"),item.warning?.missing_cost&&note("ไม่มีข้อมูลต้นทุนที่ใช้คำนวณได้ตามกฎของร้าน"),item.warning?.bundle&&note(item.warning.bundle==="individual"?"ราคาฐานของชุด · มีส่วนประกอบคิดราคาแยก":"ราคาฐานของชุด"),item.warning?.source&&note(item.warning.source),item.result?.message&&note(item.result.message),
            item.same_time_partner&&note("รวมการปรับราคาอีกประเภทจากรายการที่ตั้งไว้เวลาเดียวกัน"),
            h("details",null,h("summary",null,"รายละเอียด"),note((item.source?.bundle?"ราคาฐานก่อน → หลัง ":"ราคาขายจริงก่อน → หลัง ")+money(item.selling_before)+" → "+money(item.selling_after)),
              item.field==="regular_price"&&item.target.sale_price!==item.base.sale_price&&note("ราคาโปรถาวรที่เชื่อมโยง "+money(item.base.sale_price)+" → "+money(item.target.sale_price)),
              item.field==="sale_price"&&item.target.regular_price!==item.base.regular_price&&note("ราคาปกติที่เชื่อมโยง "+money(item.base.regular_price)+" → "+money(item.target.regular_price)),
              item.same_time_partner&&note("รายการเดิม "+item.same_time_partner.job_id+" · "+money(item.same_time_partner.price)),
              item.committed_at&&note("เวลาเปลี่ยนราคาจริง "+bangkokTime(item.committed_at)),
              item.current[item.field]!==item.base[item.field]&&note("ราคาปัจจุบัน "+money(item.current[item.field])+" · ราคาเดิม ณ เวลาที่มีผล "+money(item.base[item.field])),
              item.source?.line>0&&note("แถวเอกสาร "+item.source.line),item.source?.remap_reason&&note("เหตุผลการจับคู่: "+item.source.remap_reason),jobId&&item.source?.page>=0&&h(PriceSourcePreview,{jobId,item,api,run,busy}),api&&h(PriceTimeline,{item,api,run,busy}),item.margin?note("ต้นทุน "+item.margin.cost+" ฿ · กำไรขั้นต้น "+item.margin.before+" → "+item.margin.after+" ฿ ("+(item.margin.before_percent??"—")+"% → "+(item.margin.after_percent??"—")+"%)"):note("ไม่มีข้อมูลต้นทุนที่ใช้คำนวณได้"))));
      }))));
  }
  function PriceDetailItems({items,jobId,api,run,busy}) {
    const [query,setQuery]=state(""),[filter,setFilter]=state(""),[page,setPage]=state(1);
    const term=query.trim().toLowerCase();
    const filtered=items.filter(item=>(!term||[item.name,item.sku].join(" ").toLowerCase().includes(term))&&(!filter|| (filter==="attention"?["blocked","failed","unknown"].includes(item.state)||["failed","unavailable","unverified"].includes(item.sync_state):item.state===filter)));
    const pages=Math.max(1,Math.ceil(filtered.length/25)),shown=Math.min(page,pages);
    return h("section",{"aria-label":"รายการสินค้า"},box("bar ai-detail-filters",field("ค้นหาสินค้าในชุด",query,value=>{setQuery(value);setPage(1);}),h("label",null,"สถานะสินค้า",options(filter,value=>{setFilter(value);setPage(1);},{"":"ทุกสถานะ",attention:"ต้องตรวจสอบ",pending:"รอดำเนินการ",applied:"ปรับราคาแล้ว",blocked:"ไม่ได้ปรับราคา",failed:"ไม่สำเร็จ",unknown:"ต้องตรวจผล",cancelled:"ยกเลิก",superseded:"ถูกแทนที่"},"สถานะสินค้า"))),
      filtered.length?h(PriceItems,{items:filtered.slice((shown-1)*25,shown*25),jobId,api,run,busy}):note("ไม่พบสินค้าที่ตรงกับตัวกรอง"),
      pages>1?box("bar",btn("ก่อนหน้า",()=>setPage(shown-1),false,shown<=1),"หน้า "+shown+" / "+pages+" · "+filtered.length+" รายการ",btn("ถัดไป",()=>setPage(shown+1),false,shown>=pages)):note(filtered.length+" รายการ"));
  }
  function PriceOperationPanel({job,kind,api,run,busy,close,done}) {
    const scheduleRequired=kind==="reschedule"||kind==="amend";
    const [execution,setExecution]=state(scheduleRequired?"scheduled":"immediate");
    const scheduled=execution==="scheduled";
    const eligible=job.items.filter(item=>scheduleRequired?item.state==="pending":kind==="rollback"?item.state==="applied":["blocked","failed","pending"].includes(item.state));
    const oldDate=new Date(Number(job.effective_at)*1000);
    const [selected,setSelected]=state(()=>eligible.map(item=>item.operation_id)),[reason,setReason]=state(""),[date,setDate]=state(scheduleRequired?new Intl.DateTimeFormat("en-CA",{timeZone:"Asia/Bangkok",year:"numeric",month:"2-digit",day:"2-digit"}).format(oldDate):""),[time,setTime]=state(scheduleRequired?new Intl.DateTimeFormat("en-GB",{timeZone:"Asia/Bangkok",hour:"2-digit",minute:"2-digit",hourCycle:"h23"}).format(oldDate):"00:00"),[plan,setPlan]=state(null),[ack,setAck]=state(false),[exclusion,setExclusion]=state(false);
    const [changes,setChanges]=state(()=>Object.fromEntries(eligible.map(item=>{const other=item.field==="regular_price"?"sale_price":"regular_price";return [item.operation_id,{price:item.target[item.field],remove_sale:item.field==="sale_price"&&item.target[item.field]==="",linked_price:item.target[other],remove_linked_sale:other==="sale_price"&&item.target[other]===""}];})));
    const changePrice=(id,patch)=>setChanges({...changes,[id]:{...changes[id],...patch}});
    const operation=ref(crypto.randomUUID());const [merge,setMerge]=state(false);
    const heading=ref(null);
    effect(()=>heading.current?.focus(),[plan]);
    const input=()=>({version:Number(job.version),operation_id:operation.current,items:selected,changes:kind==="amend"?changes:{},reason,execution:scheduled?"scheduled":"immediate",datetime:date+"T"+time});
    const base="ai/price-jobs/"+job.id+"/"+kind;
    const title={reschedule:"แก้ไขวันและเวลา",amend:"แก้ไขรายการที่ตั้งเวลาไว้",retry:"ลองดำเนินรายการที่ไม่สำเร็จใหม่",rollback:"ย้อนราคากลับ"}[kind];
    if(plan) return box("card",h("h3",{ref:heading,tabIndex:-1},"ยืนยัน "+title),note(plan.execution==="scheduled"?"วันที่เริ่มใช้ราคาใหม่ "+bangkokTime(plan.effective_at):"ปรับราคาหลังระบบดำเนินการสำเร็จ"),h(PriceItems,{items:plan.items}),note(reason),plan.items.some(item=>item.warning)&&h("label",null,h("input",{type:"checkbox",checked:ack,onChange:e=>setAck(e.target.checked)})," ยืนยันคำเตือน"),
      plan.excluded.length>0&&h("label",null,h("input",{type:"checkbox",checked:exclusion,onChange:e=>setExclusion(e.target.checked)})," รับทราบรายการที่ไม่รวม"),
      plan.items.some(item=>item.same_time_partner)&&h("label",null,h("input",{type:"checkbox",checked:merge,onChange:e=>setMerge(e.target.checked)})," ยืนยันรวมราคาที่ตั้งไว้เวลาเดียวกันเป็นรายการคู่"),
      box("bar",btn("กลับไปแก้ไข",()=>setPlan(null),false,busy),btn("ยืนยันรายการใหม่",()=>run(async()=>done(await api(base+"/confirm",{...input(),hash:plan.hash,confirmed:true,warning_ack:ack,exclude_ack:exclusion,merge_ack:merge}))),true,busy||(!ack&&plan.items.some(item=>item.warning))||(!exclusion&&plan.excluded.length>0)||(!merge&&plan.items.some(item=>item.same_time_partner)))));
    return box("card",h("h3",{ref:heading,tabIndex:-1},title),h("p",null,"เลือกสินค้าที่ต้องการตรวจสอบ"),eligible.map(item=>{
      const id=item.operation_id,changed=changes[id],other=item.field==="regular_price"?"sale_price":"regular_price",linked=item.base[other]!==item.target[other];
      return h("div",{key:id},h("label",{className:"ai-operation-choice"},h("input",{type:"checkbox",disabled:kind==="reschedule",checked:selected.includes(id),onChange:e=>setSelected(e.target.checked?[...selected,id]:selected.filter(value=>value!==id))})," "+item.name+" · "+item.sku),kind==="amend"&&selected.includes(id)&&box("bar",
        field("ราคาใหม่",changed.price,price=>changePrice(id,{price,remove_sale:false}),{inputMode:"decimal",disabled:changed.remove_sale}),
        item.field==="sale_price"&&h("label",null,h("input",{type:"checkbox",checked:changed.remove_sale,onChange:e=>changePrice(id,{price:e.target.checked?"":item.target[item.field],remove_sale:e.target.checked})})," ลบราคาโปรถาวร"),
        linked&&field(other==="sale_price"?"ราคาโปรที่เชื่อมโยง":"ราคาปกติที่เชื่อมโยง",changed.linked_price,linked_price=>changePrice(id,{linked_price,remove_linked_sale:false}),{inputMode:"decimal",disabled:changed.remove_linked_sale}),
        linked&&other==="sale_price"&&h("label",null,h("input",{type:"checkbox",checked:changed.remove_linked_sale,onChange:e=>changePrice(id,{linked_price:e.target.checked?"":item.target[other],remove_linked_sale:e.target.checked})})," ลบราคาโปรที่เชื่อมโยง")));
    }),
      field("เหตุผล",reason,setReason),!scheduleRequired&&h(ChoiceGroup,{legend:"ราคาใหม่มีผลเมื่อใด?",name:"operation-execution",value:execution,onChange:setExecution,choices:executionChoices}),scheduled&&box("bar",field("วันที่เริ่มใช้ราคาใหม่",date,setDate,{type:"date"}),field("เวลาเริ่มใช้ราคาใหม่",time,setTime,{type:"time"}),note("เวลาประเทศไทย (GMT+7)")),
      box("bar",btn("กลับ",close,false,busy),btn("ตรวจสอบสรุป",()=>run(async()=>{setPlan(await api(base+"/preview",input()));setAck(false);setExclusion(false);setMerge(false);}),true,busy||!selected.length||!reason.trim()||(scheduled&&!date))));
  }
  function PriceRules({api,busy,run}) {
    const [rules,setRules]=state(null),[message,setMessage]=state(""),[health,setHealth]=state(null),[controls,setControls]=state(null),[history,setHistory]=state([]);
    const loadHistory=async()=>setHistory((await api("ai/price-rules/history")).items);
    effect(()=>{run(async()=>{setRules(await api("ai/price-rules"));setHealth(await api("ai/price-health"));setControls(await api("ai/price-controls"));await loadHistory();});},[]);
    if(!rules)return h("p",{role:"status",className:"ai-note"},busy?"กำลังโหลดการตั้งค่า…":"ยังไม่สามารถแสดงการตั้งค่าได้");
    const change=(name,value)=>{setRules({...rules,[name]:value});setMessage("");};
    return box("card",h("h2",null,"กฎการปรับราคา"),field("เตือนเมื่อราคาเปลี่ยนถึง (%)",rules.warning_percent,value=>change("warning_percent",Number(value)),{type:"number",min:1,max:100}),
      field("เวลาขั้นต่ำก่อนเริ่มงาน (วินาที)",rules.lead_seconds,value=>change("lead_seconds",Number(value)),{type:"number",min:60,max:3600}),
      field("เวลาที่อนุญาตให้ดำเนินงานล่าช้า (วินาที)",rules.grace_seconds,value=>change("grace_seconds",Number(value)),{type:"number",min:60,max:86400}),
      h("label",null,"ราคาขายต่ำกว่าต้นทุน",options(rules.below_cost,value=>change("below_cost",value),{warning:"เตือน",block:"ไม่อนุญาต"})),
      h("label",null,"เมื่อข้อมูลต้นทุนไม่พร้อม",options(rules.missing_cost,value=>change("missing_cost",value),{allow:"แสดงว่าไม่มีข้อมูล",warning:"ต้องยืนยันคำเตือน",block:"ไม่อนุญาต"})),
      h("label",null,h("input",{type:"checkbox",checked:rules.cost_basis_confirmed,onChange:e=>change("cost_basis_confirmed",e.target.checked)})," ยืนยันว่า WooCommerce COGS ใช้สกุลเงินเดียวกับราคาสินค้าและเป็นฐานก่อนภาษี"),
      h("label",null,h("input",{type:"checkbox",checked:rules.email_notifications,onChange:e=>change("email_notifications",e.target.checked)})," ส่งการแจ้งเตือนสถานะผ่านอีเมล WordPress"),
      health&&h("details",null,h("summary",null,"สถานะงานอัตโนมัติ"),note("งานถึงกำหนด "+health.due+" · ล่าช้าสูงสุด "+health.oldest_due_lag+" วินาที"),note("ตรวจคิวล่าสุด "+bangkokTime(health.last_scan)),note("Worker ล่าสุด "+bangkokTime(health.last_worker)),note("การแจ้งเตือนที่ต้องตรวจสอบ "+health.mail_attention+" รายการ")),
      controls&&h("details",null,h("summary",null,"ควบคุมการรับและดำเนินงานราคา"),h("label",null,h("input",{type:"checkbox",checked:controls.accept_new,onChange:e=>setControls({...controls,accept_new:e.target.checked})})," รับรายการใหม่และอนุมัติรายการรออนุมัติ"),h("label",null,h("input",{type:"checkbox",checked:controls.execute,onChange:e=>setControls({...controls,execute:e.target.checked})})," ดำเนินรายการที่อนุมัติไว้"),note("หากพักการดำเนินงาน งานที่เกินช่วงเวลาที่อนุญาตจะต้องตรวจสอบใหม่เมื่อเปิดให้ดำเนินการอีกครั้ง"),btn("บันทึกการควบคุมงาน",()=>run(async()=>{setControls(await api("ai/price-controls",controls));setMessage("บันทึกการควบคุมงานแล้ว");await loadHistory();}),true,busy)),
      note("กฎใหม่มีผลกับการตรวจสอบและรายการที่รอดำเนินงาน"),btn("บันทึกกฎการปรับราคา",()=>run(async()=>{setRules(await api("ai/price-rules",rules));setMessage("บันทึกกฎแล้ว");await loadHistory();}),true,busy),message&&h("p",{role:"status"},message),h("details",null,h("summary",null,"ประวัติการเปลี่ยนกฎและการควบคุมงาน"),h(AuditList,{events:history})));
  }
  function PriceJobManager({api,cfg,busy,run}) {
    const [jobs,setJobs]=state(null),[detail,setDetail]=state(null),[filter,setFilter]=state(""),[query,setQuery]=state(""),[warning,setWarning]=state(false),[excluded,setExcluded]=state(false),[decision,setDecision]=state(""),[reason,setReason]=state("");
    const [operation,setOperation]=state(""),[more,setMore]=state(false),[page,setPage]=state(1),[invalidate,setInvalidate]=state(false),[notices,setNotices]=state([]),[merge,setMerge]=state(false);
    const [typeFilter,setTypeFilter]=state(""),[from,setFrom]=state(""),[to,setTo]=state(""),[dateField,setDateField]=state("effective"),[creator,setCreator]=state(""),[sort,setSort]=state("created_desc");
    const heading=ref(null),decisionHeading=ref(null);
    effect(()=>{if(detail&&!operation)heading.current?.focus();},[detail?.id,operation]);
    effect(()=>{if(decision)decisionHeading.current?.focus();},[decision]);
    const initial=new URLSearchParams(location.search).get("price_job");
    const setJobLocation=id=>{const url=new URL(location.href);if(id)url.searchParams.set("price_job",id);else url.searchParams.delete("price_job");history.replaceState(null,"",url.href);};
    const show=async(id)=>{setDetail(await api("ai/price-jobs/"+id));setJobLocation(id);setWarning(false);setExcluded(false);setMerge(false);setDecision("");setReason("");};
    const list=async(next=1)=>{const response=await api("ai/price-jobs?"+new URLSearchParams({page:String(next),q:query,status:filter,type:typeFilter,from,to,date_field:dateField,creator,sort}));setJobs(response.items);setMore(response.more);setPage(next);setDetail(null);setJobLocation(null);setNotices((await api("ai/price-notifications")).items);};
    effect(()=>{run(initial?()=>show(initial):list);},[]);
    effect(()=>{
      if(!detail||!["scheduled","processing","sync_pending"].includes(detail.state)) return;
      const timer=setInterval(()=>run(async()=>setDetail(await api("ai/price-jobs/"+detail.id))),5000);
      return ()=>clearInterval(timer);
    },[detail?.id,detail?.state]);
    const action=async(value)=>{
      const updated=await api("ai/price-jobs/"+detail.id+"/"+value,{version:Number(detail.version),hash:detail.snapshot.hash,confirmed:true,warning_ack:warning,exclude_ack:excluded,merge_ack:merge,invalidate_ack:invalidate,reason});
      setDetail(updated);setDecision("");setReason("");
    };
    if(detail&&operation) return h(PriceOperationPanel,{job:detail,kind:operation,api,run,busy,close:()=>setOperation(""),done:value=>{setDetail(value);setJobLocation(value.id);setOperation("");}});
    if(detail) return box("card",box("bar",btn("กลับรายการ",()=>run(list),false,busy),box("grow"),btn("อัปเดต",()=>run(()=>show(detail.id)),false,busy),btn("ดาวน์โหลด CSV",()=>run(async()=>{const report=await api("ai/price-jobs/"+detail.id+"/report");const url=URL.createObjectURL(new Blob([report.csv],{type:"text/csv;charset=utf-8"}));const a=document.createElement("a");a.href=url;a.download=report.filename;a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);}),false,busy)),
      h("h2",{ref:heading,tabIndex:-1},detail.snapshot.name||detail.id),h("strong",{role:"status"},detail.state==="scheduled"&&detail.snapshot.execution==="immediate"?priceJobStates.processing:priceJobStates[detail.state]||detail.state),
      detail.snapshot.filename!==detail.snapshot.name&&note("ไฟล์ "+(detail.snapshot.filename||detail.snapshot.name)),detail.snapshot.business_note&&note(detail.snapshot.business_note),
      h("p",null,modes[detail.snapshot.type]+" · "+(detail.snapshot.execution==="scheduled"?bangkokTime(detail.effective_at):"ปรับราคาทันที")),
      h("p",null,"สร้างโดย "+detail.creator_name+(detail.approver_name?" · อนุมัติโดย "+detail.approver_name:"")),
      h("details",null,h("summary",null,"ข้อมูลรายการและการอนุมัติ"),note("หมายเลขรายการ "+detail.id+" · เวอร์ชัน "+detail.version),note("สร้างเมื่อ "+bangkokTime(detail.created_at)),detail.approved_at&&note("อนุมัติเมื่อ "+bangkokTime(detail.approved_at)),detail.snapshot.rules&&note("เวอร์ชันกฎราคา "+detail.snapshot.rules.version)),
      h("p",null,"รายการ "+detail.items.length+" · ปรับราคาแล้ว "+(detail.counts.applied||0)+" · รอดำเนินการ "+(detail.counts.pending||0)+" · ไม่สำเร็จ/ต้องตรวจสอบ "+((detail.counts.blocked||0)+(detail.counts.failed||0)+(detail.counts.unknown||0))+" · ไม่รวม "+(detail.snapshot.excluded.length+(detail.counts.superseded||0))),
      detail.reason&&note(detail.reason),detail.snapshot.excluded.length>0&&h("details",null,h("summary",null,"รายการที่ไม่ถูกปรับราคา"),h("ul",null,detail.snapshot.excluded.map(row=>h("li",{key:row.index},"แถว "+(row.index+1)+" · "+({no_change:"ราคาไม่เปลี่ยน",duplicate:"รวมรายการซ้ำ",draft:"ยังไม่ได้ตรวจ",skip:"เลือกไม่รวม",excluded_by_user:"เลือกไม่รวม"}[row.reason]||row.reason))))),h(PriceDetailItems,{key:detail.id,items:detail.items,jobId:detail.id,api,run,busy}),
      detail.sync?.state==="accepted"&&note("ระบบแคชรับคำขออัปเดตราคาแล้ว · ยังต้องตรวจราคาที่หน้าร้าน"),
      detail.sync?.state==="not_required"&&detail.counts.applied>0&&note("ปรับราคาที่ WooCommerce แล้ว "+detail.counts.applied+" รายการ"),
      detail.can_manage&&["failed","pending"].includes(detail.sync?.state)&&btn("ลองอัปเดตหน้าร้านใหม่",()=>run(async()=>{const response=await api("ai/price-jobs/"+detail.id+"/retry-sync",{});setDetail(response.job);if(response.errors.length)throw Error(response.errors.join(" · "));}),false,busy),
      detail.metrics&&h("details",null,h("summary",null,"รายงานผลกระทบ"),note("เพิ่ม "+detail.metrics.projected_increased+" · ลด "+detail.metrics.projected_decreased+" · คงเดิม "+detail.metrics.projected_unchanged),note("ส่วนต่างรวมตามแผน "+formatMinor(BigInt(detail.metrics.projected_difference)*100n,true)+" ฿ · ผลที่ปรับแล้ว "+formatMinor(BigInt(detail.metrics.executed_difference)*100n,true)+" ฿"),detail.metrics.latest_commit_lag!==null&&note("เวลาล่าช้าล่าสุด "+detail.metrics.latest_commit_lag+" วินาที")),
      detail.audit&&h("details",null,h("summary",null,"ประวัติการดำเนินการ"),h(AuditList,{events:detail.audit})),
      detail.approval_expired&&note("กำหนดเวลาที่เสนอผ่านไปหรือใกล้ถึงเวลาเกินกว่าจะอนุมัติได้ กรุณาส่งกลับแก้ไขเพื่อเลือกวันเวลาใหม่"),
      detail.can_manage&&detail.state==="pending_approval"&&box("bar",
        detail.snapshot.excluded.length>0&&h("label",null,h("input",{type:"checkbox",checked:excluded,onChange:e=>setExcluded(e.target.checked)})," รับทราบรายการที่ไม่รวม"),
        detail.items.some(item=>item.warning)&&h("label",null,h("input",{type:"checkbox",checked:warning,onChange:e=>setWarning(e.target.checked)})," รับทราบคำเตือน"),
        detail.items.some(item=>item.same_time_partner)&&h("label",null,h("input",{type:"checkbox",checked:merge,onChange:e=>setMerge(e.target.checked)})," รวมรายการราคาอีกประเภทที่เวลาเดียวกันเป็นการปรับคู่"),
        btn("ส่งกลับแก้ไข",()=>setDecision("changes_requested"),false,busy),btn("ปฏิเสธ",()=>setDecision("rejected"),false,busy),
        btn("ยืนยันอนุมัติ",()=>run(()=>action("approve")),true,busy||detail.approval_expired||detail.accept_new===false||(!warning&&detail.items.some(item=>item.warning))||(!excluded&&detail.snapshot.excluded.length>0)||(!merge&&detail.items.some(item=>item.same_time_partner)))),
      detail.can_manage&&detail.state==="scheduled"&&box("bar",btn("แก้ไขรายการ",()=>setOperation("amend"),false,busy),btn("แก้ไขวันและเวลา",()=>setOperation("reschedule"),false,busy),btn("ยกเลิกการปรับราคาล่วงหน้า",()=>{setDecision("cancel");setInvalidate(false);},false,busy)),
      (detail.can_manage&&["completed","partial_success","sync_pending","sync_failed","needs_review","failed"].includes(detail.state))&&box("bar",
        ["completed","partial_success","sync_pending","sync_failed","needs_review"].includes(detail.state)&&detail.items.some(item=>item.state==="applied")&&btn("ย้อนราคากลับ",()=>setOperation("rollback"),false,busy),
        ["partial_success","failed","needs_review"].includes(detail.state)&&detail.items.some(item=>["blocked","failed","pending"].includes(item.state))&&btn("ตรวจสอบรายการเพื่อดำเนินการใหม่",()=>setOperation("retry"),false,busy)),
      detail.can_manage&&detail.state==="needs_review"&&detail.items.some(item=>item.state==="unknown")&&btn("ตรวจผลคำสั่งเดิม",()=>setDecision("reconcile"),false,busy),
      ["changes_requested","rejected","cancelled"].includes(detail.state)&&(Number(detail.creator)===Number(cfg.userId)||(detail.snapshot?.team&&detail.can_manage))&&link(cfg.workspaceUrl+"&ai=import&revise=1&draft="+encodeURIComponent(detail.draft_id),"เปิดแบบร่างเพื่อแก้ไข"),
      decision&&box("card",h("h3",{ref:decisionHeading,tabIndex:-1},decision==="cancel"?"ยืนยันการยกเลิกการปรับราคาล่วงหน้า":decision==="rejected"?"ยืนยันปฏิเสธรายการ":decision==="reconcile"?"ตรวจผลการบันทึกราคาเดิม":"ส่งกลับแก้ไข"),field("เหตุผล",reason,setReason),decision==="cancel"&&detail.downstream?.length>0&&h("label",null,h("input",{type:"checkbox",checked:invalidate,onChange:e=>setInvalidate(e.target.checked)})," รับทราบว่าจะส่งรายการที่เกี่ยวข้อง "+detail.downstream.length+" รายการไปตรวจสอบใหม่"),box("bar",btn("กลับ",()=>{setDecision("");heading.current?.focus();}),btn("ยืนยัน",()=>run(()=>action(decision)),true,busy||!reason.trim()||(decision==="cancel"&&detail.downstream?.length>0&&!invalidate)))));
    if(jobs===null) return h("p",{className:"ai-note",role:"status"},busy?"กำลังโหลดรายการ…":"ยังไม่สามารถแสดงรายการได้");
    const found=jobs;
    return box("card",notices.length>0&&h("details",null,h("summary",null,"การแจ้งเตือน ("+notices.length+")"),h("ul",null,notices.map(notice=>h("li",{key:notice.id},btn((auditLabels[notice.action]||"อัปเดตรายการ")+" · "+bangkokTime(notice.created_at),()=>run(()=>show(notice.job_id)),false,busy)))),btn("อ่านทั้งหมดแล้ว",()=>run(async()=>setNotices((await api("ai/price-notifications/read",{})).items)),false,busy)),box("bar",field("ค้นหารายการ",query,setQuery,{placeholder:"ชื่อชุด / ไฟล์ / ผู้สร้าง"}),options(filter,setFilter,{"":"ทุกสถานะ",...priceJobStates},"สถานะงานปรับราคา"),box("grow"),btn("ค้นหา / รีเฟรช",()=>run(list),false,busy)),
      h("details",null,h("summary",null,"ตัวกรองเพิ่มเติม"),box("bar",h("label",null,"ประเภทราคา",options(typeFilter,setTypeFilter,{"":"ทุกประเภท",regular:modes.regular,permanent:modes.permanent})),h("label",null,"ช่วงวันที่",options(dateField,setDateField,{effective:"เวลามีผล",processed:"เวลาประมวลผล"})),h("label",null,"เรียงรายการ",options(sort,setSort,{created_desc:"สร้างล่าสุด",created_asc:"สร้างเก่าสุด",effective_asc:"มีผลเร็วที่สุด",effective_desc:"มีผลช้าที่สุด"})),field("ตั้งแต่",from,setFrom,{type:"date"}),field("ถึง",to,setTo,{type:"date"}),cfg.canApprovePrices&&field("หมายเลขผู้สร้าง",creator,setCreator,{inputMode:"numeric"})),btn("ใช้ตัวกรอง",()=>run(list),false,busy)),
      found.length>0&&note("ในหน้านี้: รออนุมัติ "+found.filter(job=>job.state==="pending_approval").length+" · ตั้งเวลาไว้ "+found.filter(job=>job.state==="scheduled").length+" · ต้องตรวจสอบ "+found.filter(job=>job.state==="needs_review").length),
      !found.length?note("ไม่พบรายการปรับราคา"):box("scroll",h("table",null,h("thead",null,h("tr",null,["รายการ","ประเภท","จำนวนสินค้า","เวลามีผล","ผู้สร้าง","สถานะ",""].map(title=>h("th",{key:title,scope:"col"},title)))),
        h("tbody",null,found.map(job=>h("tr",{key:job.id},h("td",null,job.name||job.id),h("td",null,modes[job.type]),h("td",null,job.count),h("td",null,bangkokTime(job.effective_at)),h("td",null,job.creator_name),h("td",null,priceJobStates[job.state]||job.state),h("td",null,btn("ดูรายละเอียด",()=>run(()=>show(job.id)),false,busy))))))),box("bar",btn("ก่อนหน้า",()=>run(()=>list(page-1)),false,busy||page<=1),"หน้า "+page,btn("ถัดไป",()=>run(()=>list(page+1)),false,busy||!more)));
  }
  function GatewayProgress({ job }) {
    const direct=!job.gateway;
    const g = job.gateway || job.progress || {stage:"direct_queued"};
    const pages = job.pages || [];
    const current = pages[job.done];
    const done = pages.filter((page) => page.state !== "pending").length;
    const success = pages.filter((page) => page.state === "ok").length;
    const empty = pages.filter((page) => page.state === "empty").length;
    const failed = pages.filter((page) => page.state === "error").length;
    const stage = g.stage || (g.destination_changed ? "destination_changed" : !g.online ? "offline" :
      g.paused ? "paused" : !g.ai_online ? "ai_offline" : "queued");
    const labels = {
      destination_changed: ["การตั้งค่า Gateway เปลี่ยน", "ยกเลิกงานและเริ่มใหม่ด้วยการตั้งค่าล่าสุด"],
      unpaired: ["รอตั้งค่า Gateway", "เปิด Gateway และตรวจการจับคู่กับเว็บไซต์"],
      offline: ["Gateway ขาดการเชื่อมต่อ", "งานจะรอไว้จนกว่า Gateway จะออนไลน์อีกครั้ง"],
      missing: ["ยังไม่พบหน้านี้ในคิว", "กดลองคิวอีกครั้งเพื่อส่งหน้านี้เข้าคิว"],
      paused: ["Gateway พักการรับงาน", "เปิดโปรแกรม Gateway แล้วกดรับงานต่อ"],
      ai_offline: ["รอ Local AI", "ตรวจสถานะ DGX Spark และ API Key ใน Gateway"],
      structured_table: [current?.method === "price_template" ? "อ่านตารางราคาโดยตรง" : "อ่านตาราง PDF โดยตรง", "กำลังตรวจสอบคอลัมน์และจับคู่กับสินค้าบนเว็บ"],
      queued: ["รอ Gateway รับงาน", "Gateway จะดึงงานไปประมวลผลเมื่อพร้อม"],
      waiting_turn: ["รอคิวก่อนหน้า", "มี " + (g.ahead || 0) + " งานก่อนหน้ากำลังรอหรือประมวลผล"],
      claim_error: ["Gateway รับคิวไม่สำเร็จ", "ระบบจะลองเชื่อมต่อและรับงานใหม่อัตโนมัติ"],
      claimed: ["Gateway จองงานแล้ว", "กำลังรอยืนยันการรับงานและเริ่มอ่านเอกสาร"],
      analyzing: ["DGX Spark กำลังวิเคราะห์", "กำลังรอผล AI ของหน้าปัจจุบัน"],
      reporting: ["กำลังส่งผลกลับเว็บไซต์", "ปลั๊กอินจะตรวจและบันทึกผลของหน้านี้"],
      retry_wait: ["รอลองประมวลผลใหม่", "งานหน้านี้ยังอยู่ในคิว"],
      lease_expired: ["กำลังคืนงานที่ขาดการติดต่อ", "Gateway จะนำหน้านี้กลับเข้าคิวเมื่อติดต่อได้"],
      stale: ["สถานะคิวต้องตรวจสอบ", "กดลองคิวอีกครั้งเพื่อกู้คิวของงานเดิม"]
    };
    labels.direct_queued=["รอประมวลผลเอกสาร","ไฟล์อยู่ในคิวของเว็บไซต์ ระบบจะเริ่มอ่านเมื่อ Worker พร้อม"];
    labels.direct_analyzing=["AI กำลังวิเคราะห์","กำลังรอผลการอ่านและตรวจสอบข้อมูลของหน้าปัจจุบัน"];
    const [title, hint] = labels[stage] || labels.queued;
    const active = ["structured_table", "claimed", "analyzing", "reporting","direct_analyzing"].includes(stage);
    const warn = ["destination_changed","offline","unpaired","ai_offline","claim_error","retry_wait","lease_expired","missing","stale"].includes(stage);
    const elapsed = active && (g.claimed_at || g.phase_at) ? g.server_time - (g.claimed_at || g.phase_at) : !active && g.queued_at ? g.server_time - g.queued_at : null;
    const issue = g.worker_issue === "auth" ? "เว็บไซต์ปฏิเสธสิทธิ์ Gateway" :
      typeof g.worker_issue === "string" && /^http_\d{3}$/.test(g.worker_issue) ? "เว็บไซต์ตอบ HTTP " + g.worker_issue.slice(5) :
      ({network:"เครือข่าย Gateway ขาดการเชื่อมต่อ", timeout:"เว็บไซต์ตอบกลับเกินเวลา", invalid:"ผลตอบกลับเว็บไซต์ไม่ถูกต้อง"})[g.worker_issue];
    return h("section", { className: "ai-job-progress", "aria-label": "ความคืบหน้าการอ่านเอกสาร" },
      h("div", { className: "ai-progress-stage " + (warn ? "ai-progress-warn" : active ? "ai-progress-active" : "") },
        h("div", { className: "ai-progress-status", role: "status" },
          h("span", { className: "ai-progress-dot", "aria-hidden": true }),
          h("strong", null, title),
          h("span", { className: "ai-progress-counter" }, done + " / " + pages.length + " หน้า")
        ),
        note(hint),
        current && h("div", { className: "ai-current-page" },
          h("small", null, active ? "หน้าที่กำลังประมวลผล" : "หน้าที่รอประมวลผล"),
          h("strong", null, current.name || job.name),
          h("span", null, "หน้า " + (current.number || job.done + 1) + " · ลำดับ " + (job.done + 1) + " จาก " + pages.length),
          current.text_source && h("small", null, current.text_source === "pdf_text" ? "ข้อมูลจาก Text Layer ของ PDF" : "ข้อมูลจาก OCR"),
          g.chunk_total > 1 && h("div", { className: "ai-current-chunk" },
            h("strong", null, "ช่วงข้อมูล " + Math.min(g.chunk_done + 1, g.chunk_total) + " / " + g.chunk_total),
            h("progress", { max: g.chunk_total, value: g.chunk_done || 0, "aria-label": "ความคืบหน้าช่วงข้อมูลในหน้า" }),
            g.chunk_from > 0 && active && h("small", null, "บรรทัดต้นฉบับ " + g.chunk_from + "–" + g.chunk_to))
        ),
        h("dl", { className: "ai-progress-details" },
          h("div", null, h("dt", null, active ? (g.claimed_at ? "เวลาประมวลผล" : "เวลาสถานะนี้") : "เวลาที่รอ"), h("dd", null, elapsed === null ? "—" : gatewayDuration(elapsed))),
          !direct&&stage !== "structured_table" && h("div", null, h("dt", null, "ความพยายาม"), h("dd", null, (g.attempt || 0) + " / " + (g.max_attempts || 4))),
          g.retry_at > g.server_time && h("div", null, h("dt", null, "ลองใหม่ใน"), h("dd", null, gatewayDuration(g.retry_at - g.server_time))),
          active && g.timeout && h("div", null, h("dt", null, "เวลารอผล AI"), h("dd", null, gatewayDuration(g.timeout))),
          g.last_seen && g.server_time && h("div", null, h("dt", null, "Gateway ติดต่อล่าสุด"), h("dd", null, gatewayDuration(Math.max(0, g.server_time - g.last_seen)) + " ที่แล้ว"))
        ),
        (g.last_error || issue) && h("p", { className: "ai-error", role: "status" }, g.last_error && active ? "ครั้งก่อน · " + g.last_error : g.last_error || issue)
      ),
      h("div", { className: "ai-progress-counts" },
        h("span", null, "อ่านสำเร็จ ", h("strong", null, success)),
        h("span", null, "ไม่มีรายการ ", h("strong", null, empty)),
        h("span", null, "ต้องตรวจสอบ ", h("strong", null, failed)),
        h("span", null, "พบสินค้า ", h("strong", null, (job.rows || []).length))
      ),
      h("progress", { max: pages.length || 1, value: done, "aria-label": "จำนวนหน้าที่ประมวลผลแล้ว" }),
      h("h3", null, "สถานะทุกหน้า"),
      h("ol", { className: "ai-page-progress-list" }, pages.map((page, i) => {
        const selected = i === job.done && page.state === "pending";
        const label = page.state === "ok" ? "สำเร็จ" : page.state === "empty" ? "ไม่มีรายการ" :
          page.state === "error" ? "อ่านไม่สำเร็จ" : selected ? title : "รอ";
        return h("li", { key: i, className: "ai-page-progress-row" + (selected ? " ai-page-progress-current" : "") },
          h("span", { className: "ai-page-index" }, i + 1),
          h("div", { className: "ai-page-progress-name" }, h("strong", null, page.name || job.name),
            h("small", null, "หน้า " + (page.number || i + 1) + (page.state === "ok" ? " · " + (page.count || 0) + " รายการ" + (page.method === "pdf_retail" ? " · อ่านตารางโดยตรง" : "") : !direct&&page.chunk_total > 1 ? " · " + (page.chunk_done || 0) + "/" + page.chunk_total + " ช่วง" : "")),
            page.error && h("small", { className: "ai-page-error" }, page.error)),
          h("span", { className: "ai-page-status ai-page-status-" + (selected ? "current" : page.state) }, label));
      })),
      note("ปิดหน้านี้ได้หลังอัปโหลดครบ แล้วกลับมาเปิดงานของฉันเพื่อตรวจผล")
    );
  }
  window.SDDAI = function ({ api, cfg }) {
    const [step, setStep] = state(2),
      [busy, B] = state(false),
      [error, E] = state(""),
      [job, J] = state(null),
      [loadingDraft,setLoadingDraft]=state(()=>new URLSearchParams(location.search).has("draft")),
      lock = ref(false);
    const view = new URLSearchParams(location.search).get("ai");
    const settings = view === "settings";
    const management = view === "jobs";
    const ruleSettings = view === "rules";
    const deniedView=(ruleSettings&&!cfg.canApprovePrices)||(settings&&!cfg.canAdminister)||(view==="temporary"&&!cfg.canApprovePrices);
    const legacyTemporary = view === "temporary"&&cfg.canApprovePrices!==false;
    async function run(task) {
      if (lock.current) return;
      lock.current = true;
      B(true);
      E("");
      try {
        await task();
      } catch (e) {
        E(e.message);
      } finally {
        B(false);
        lock.current = false;
      }
    }
    effect(() => {
      if (job?.state !== "running") return;
      const t = setInterval(
        () => run(async () => J(await api("ai/imports/" + job.id))),
        3500,
      );
      return () => clearInterval(t);
    }, [job?.id, job?.state]);
    effect(()=>{
      const params=new URLSearchParams(location.search),draft=params.get("draft");
      if(!draft||management||settings||ruleSettings){setLoadingDraft(false);return;}
      run(async()=>{const current=await api("ai/imports/"+draft);J(current.state==="submitted"&&params.get("revise")==="1"?await api("ai/imports/"+draft+"/price-revise",{revision:current.revision}):current);}).finally(()=>setLoadingDraft(false));
    },[]);
    effect(()=>{if(!job?.id||management||settings||ruleSettings)return;const url=new URL(location.href);url.searchParams.set("draft",job.id);url.searchParams.delete("revise");history.replaceState(null,"",url.href);},[job?.id]);
    const props = {
      api,
      cfg,
      run,
      busy,
      open: J,
      job,
      setStep,
      legacyTemporary,
      home: () => {
        setStep(2);
        J(null);
        const url=new URL(location.href);url.searchParams.delete("draft");url.searchParams.delete("revise");history.replaceState(null,"",url.href);
      },
    };
    return h(
      "div",
      { className: "sdd-app sdd-ai" },
      h(
        "header",
        null,
        h("img", { src: cfg.logo, width: 142, alt: "SoundDD" }),
        h("strong", null, "Stock & Price"),
        box("grow"),
        !cfg.priceStaffOnly && link(cfg.workspaceUrl, "กลับหน้าสินค้า"),
        link(cfg.workspaceUrl + "&ai=jobs", "จัดการการปรับราคา"),
        cfg.canApprovePrices&&link(cfg.workspaceUrl+"&ai=rules","ตั้งค่าการปรับราคา"),
        legacyTemporary&&link(cfg.workspaceUrl+"&ai=import","นำเข้าราคา"),
        management && link(cfg.workspaceUrl + "&ai=import", "นำเข้าราคาใหม่"),
        settings
          ? link(cfg.workspaceUrl + "&ai=import", "นำเข้าราคา")
          : cfg.canAdminister &&
              link(cfg.workspaceUrl + "&ai=settings", "ตั้งค่า AI"),
      ),
      h(
        "main",
        null,
        h("h1", null, settings ? "ตั้งค่า AI Assistant" : management ? "จัดการการปรับราคา" : ruleSettings?"ตั้งค่าการปรับราคา":job?.mode==="temporary"?"นำเข้าโปรชั่วคราวด้วย AI":"นำเข้าราคาด้วย AI"),
        !settings && !management && !ruleSettings &&
          box(
            "steps",
            ...["1  อัปโหลด", "2  ตรวจสอบและแก้ไข", "3  ยืนยัน"].map((t, i) =>
              h(
                "span",
                {
                  key: t,
                  className: i === (job ? step - 1 : 0) ? "ai-current" : "",
                },
                t,
              ),
            ),
          ),
        error &&
          h(
            "div",
            { role: "alert", className: "ai-error" },
            error,
            " · ",
            link(
              location.href,
              "โหลดใหม่",
            ),
          ),
        deniedView ? h("p",{role:"alert",className:"ai-error"},"คุณไม่มีสิทธิ์เปิดหน้านี้") : ruleSettings ? h(PriceRules,props) : management ? h(PriceJobManager,props) : settings
          ? h(Settings, props)
          : loadingDraft ? note("กำลังเปิดแบบร่าง…") : !job
            ? h(Upload, props)
            : job.state === "submitted" ? box("card",h("h2",null,"ส่งรายการแล้ว"),link(cfg.workspaceUrl+"&ai=jobs&price_job="+encodeURIComponent(job.price_job),"ตรวจสถานะรายการ"),btn("กลับหน้างาน",props.home)) : job.state === "review"
              ? h(Review, props)
              : box(
                  "card",
                  h("h2", null, job.name),
                  job.mode!=="temporary"&&job.price_settings?.execution==="scheduled"&&note("กำหนดราคาใหม่ให้มีผล "+bangkokTime(Date.parse(job.price_settings.date+"T"+job.price_settings.time+"+07:00")/1000)),
                  job.state==="running" ? h(GatewayProgress, { job }) : h(wp.element.Fragment, null,
                    stages[job.state] + " · " + job.done + " / " + job.pages.length,
                    h("progress", { max: job.pages.length, value: job.done })
                  ),
                  box(
                    "bar",
                    btn("กลับไปหน้างาน", props.home),
                    job.state === "running" &&
                      btn(
                        job.gateway ? (["queued","waiting_turn","retry_wait","missing","stale","claim_error"].includes(job.gateway.stage) ? "ลองคิวอีกครั้ง" : "ตรวจคิวอีกครั้ง") : "เรียกคิวอีกครั้ง",
                        () =>
                          run(async () =>
                            J(
                              await api("ai/imports/" + job.id + "/resume", {
                                revision: job.revision,
                              }),
                            ),
                          ),
                        false,
                        busy,
                      ),
                    job.state === "running" &&
                      btn(
                        "ยกเลิกงาน",
                        () =>
                          run(async () =>
                            J(
                              await api("ai/imports/" + job.id + "/cancel", {
                                revision: job.revision,
                              }),
                            ),
                          ),
                        false,
                        busy,
                      ),
                  ),
                ),
      ),
    );
  };
})();
