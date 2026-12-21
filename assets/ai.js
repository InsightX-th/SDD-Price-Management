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
  };
  const box = (cls, ...children) =>
    h("div", { className: "ai-" + cls }, ...children);
  const btn = (label, onClick, primary = false, disabled = false) =>
    h(
      "button",
      {
        type: "button",
        className: primary ? "sdd-primary" : "",
        onClick,
        disabled,
      },
      label,
    );
  const note = (t) => t && h("p", { className: "ai-note" }, t);
  const money = (n) =>
    n !== null && n !== undefined && n !== "" && Number.isFinite(Number(n))
      ? Number(n).toLocaleString("th-TH") + " ฿"
      : "—";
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
  const options = (v, set, opts) =>
    h(
      "select",
      { value: v, onChange: (e) => set(e.target.value) },
      Object.entries(opts).map(([value, name]) =>
        h("option", { key: value, value }, name),
      ),
    );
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
      return (await worker.recognize(canvas)).data.text.trim();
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
      S({ ...s, [k]: v });
      setDirty(true);
      mark(false);
      R({});
    };
    const tests = {
      connection: "Connection",
      model: "Model · ภาษาไทย",
      ...(!s.ocr && { vision: "Vision" }),
      json: "Structured JSON",
      ...(s.ocr ? { ocr: "Document Extraction · OCR + AI" } : { document: "Document Extraction" }),
    };
    const canTest = !dirty && (isGateway ? gateway?.ready && gateway?.online && !gateway?.paused : s.has_key);
    async function testOne(test) {
      setRunningTest(test);
      try {
        const started = performance.now();
        const text = test === "ocr" ? await sampleText(cfg) : undefined;
        let result;
        if (isGateway) {
          const task = await api("ai/gateway/test", { test, text });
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
          result = await api("ai/test", { test, text });
        }
        result.ms = Math.round(performance.now() - started);
        R((prev) => ({ ...prev, [test]: result }));
      } catch (err) {
        R((prev) => ({ ...prev, [test]: { ok: false, message: err.message, ms: 0 } }));
      } finally { setRunningTest(""); }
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
          !gateway?.download && note("Gateway สามารถติดตั้งจากไฟล์ DMG ในชุด Release Candidate"),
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
          " อ่านภาพและ PDF ด้วย OCR ไทย / อังกฤษในเบราว์เซอร์",
        ),
        note(
          s.ocr
            ? "ส่งเฉพาะข้อความ OCR ให้โมเดล ไม่ต้องใช้ Vision กรุณาตรวจตัวเลขกับภาพต้นฉบับ"
            : "ส่งภาพให้โมเดลโดยตรง ต้องรองรับ Vision",
        ),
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
                S(await api("ai/settings", s));
                setDirty(false);
                mark(true);
                R({});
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
          dirty
            ? "บันทึกการตั้งค่าก่อนทดสอบ"
            : "ทดสอบกับค่าที่บันทึกล่าสุด ใช้ข้อมูลตัวอย่างเท่านั้น",
        ),
        results.connection?.models?.length > 0 &&
          h(
            "label",
            null,
            "เลือก Model ID จากเซิร์ฟเวอร์",
            h(
              "select",
              {
                value: results.connection.models.includes(s.model)
                  ? s.model
                  : "",
                onChange: (e) => set("model")(e.target.value),
              },
              h("option", { value: "", disabled: true }, "เลือกโมเดล"),
              results.connection.models.map((id) =>
                h("option", { key: id, value: id }, id),
              ),
            ),
          ),
        btn("ทดสอบทั้งหมด", () => run(async () => {
          R({}); for (const test of Object.keys(tests)) await testOne(test);
        }), true, busy || !canTest),
        Object.entries(tests).map(([test, name]) =>
          h("div", { key: test, className: "ai-test" },
            btn("Test " + name, () => run(() => testOne(test)), false, busy || !canTest),
            runningTest === test && h("span", { role: "status" }, "กำลังทดสอบ…"),
            results[test] && h("span", {
                className: results[test].ok ? "ai-ok" : "ai-error",
              }, results[test].message + " · " + results[test].ms + " ms")
          )
        ),
        note("OpenAI Compatible · ครั้งละ 1 งาน · เก็บเอกสารและร่าง 7 วัน"),
      ),
    );
  }
  async function* pages(file, cfg) {
    if (!/\.pdf$/i.test(file.name)) {
      yield file;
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
        const page = await doc.getPage(i),
          v = page.getViewport({ scale: 1 }),
          viewport = page.getViewport({
            scale: 2200 / Math.max(v.width, v.height),
          });
        const canvas = document.createElement("canvas");
        canvas.width = viewport.width;
        canvas.height = viewport.height;
        await page.render({ canvasContext: canvas.getContext("2d"), viewport })
          .promise;
        const blob = await new Promise((res) =>
          canvas.toBlob(res, "image/jpeg", 0.96),
        );
        if (!blob) throw Error("แปลง PDF ไม่สำเร็จ");
        yield new File([blob], "page.jpg", { type: "image/jpeg" });
        page.cleanup();
      }
    } finally {
      await doc.destroy();
    }
  }
  function Upload({ api, cfg, run, busy, open }) {
    const [ocr, setOCR] = state(false);
    const [list, L] = state([]),
      [files, F] = state([]),
      [mode, M] = state("temporary"),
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
      setPendingDelete([]);
      setDeleteFeedback(
        "ลบแล้ว " + result.deleted.length + " งาน" +
        (result.failed.length ? " · ลบไม่สำเร็จ " + result.failed.length + " งาน — " +
          result.failed.map((f) => (list.find((j) => j.id === f.id)?.name || f.id) + " (" + f.message + ")").join(" · ") : "")
      );
    }
    const [gatewayStatus, setGatewayStatus] = state(null);
    const input = ref(null);
    const add = (fs) => {
      const added = Array.from(fs);
      F((prev) => prev.concat(added));
    };
    effect(() => {
      run(async () => {
        const v = await api("ai/imports");
        L(v.jobs);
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
      });
      let worker;
      try {
        for (const [index, file] of files.entries()) {
          let page = 0;
          P("กำลังเตรียม " + file.name);
          for await (const part of pages(file, cfg)) {
            P("กำลังอัปโหลด " + file.name + " · หน้า " + ++page);
            const form = new FormData();
            form.append("file", part);
            form.append("original", file.name);
            form.append("fileIndex", index);
            form.append("page", page);
            if (job.ocr && !/\.(xlsx|csv)$/i.test(part.name)) {
              P(
                "กำลังอ่าน OCR " +
                  file.name +
                  " · หน้า " +
                  page +
                  " กรุณาเปิดหน้านี้ไว้",
              );
              worker ??= await ocrWorker(cfg);
              form.append("ocr", await readImage(worker, part));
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
        ocr &&
          note(
            "โหมด OCR ในเครื่อง · เปิดหน้านี้ไว้จนกว่าจะอ่านและอัปโหลดครบทุกหน้า",
          ),
        enabled === false &&
          note("ยังไม่ได้เปิด AI กรุณาตั้งค่าการเชื่อมต่อก่อนวิเคราะห์"),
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
        h("label", null, "ประเภทการปรับราคา", options(mode, M, modes)),
        note("ใช้ราคาจากช่องทาง Website / End User เท่านั้น"),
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
          busy || !enabled || !files.length || (gatewayStatus && !gatewayStatus.ready),
        ),
        progress,
      ),
      box(
        "card",
        h("h2", null, "งานของฉัน"),
        note("เอกสารและร่างหมดอายุหลังอัปโหลด 7 วัน"),
        list.length === 0 && "ยังไม่มีงาน",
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
  function Source({ job, r, api, busy, retry }) {
    const [page, P] = state(r?.page || 0),
      [src, S] = state(null),
      [zoom, Z] = state(100),
      [error, E] = state("");
    const target = ref(null);
    effect(() => {
      P(r?.page || 0);
    }, [r?.page, r?.model, r?.sku]);
    effect(() => {
      let live = true;
      S(null);
      E("");
      api("ai/imports/" + job.id + "/pages/" + page)
        .then((v) => {
          if (live) S(v);
        })
        .catch((e) => {
          if (live) E(e.message);
        });
      return () => {
        live = false;
      };
    }, [page]);
    const active = page === r?.page,
      meta = job.pages[page],
      b = active && r.box;
    const focus = () =>
      target.current?.scrollIntoView({ block: "nearest", inline: "nearest" });
    effect(() => {
      focus();
    }, [src, r, zoom]);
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
          ),
        ),
        btn("−", () => Z(Math.max(50, zoom - 25))),
        zoom + "%",
        btn("+", () => Z(Math.min(300, zoom + 25))),
      ),
      ["error", "empty"].includes(meta.state) &&
        box(
          "bar",
          meta.error || "AI ไม่พบสินค้าในหน้านี้",
          btn("อ่านหน้านี้ใหม่", () => retry(page), false, busy),
        ),
      !active && r && btn("กลับหน้าสินค้าที่เลือก", () => P(r.page)),
      src?.image &&
        note(
          b
            ? "กรอบราคาที่ AI ระบุ โปรดเทียบตัวเลขกับชื่อรุ่น"
            : "ตรวจสอบราคาจากภาพเต็มหน้า",
        ),
      box(
        "paper",
        error ||
          (!src
            ? "กำลังอ่านต้นฉบับ…"
            : src.image
              ? h(
                  "div",
                  { style: { position: "relative", width: zoom + "%" } },
                  h("img", { src: src.image, alt: meta.name, onLoad: focus }),
                  b &&
                    h("mark", {
                      ref: target,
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
                        { key: n },
                        h("th", null, n),
                        cells.map((value, i) => {
                          const hit =
                            active && r.line === +n && r.col === i + 1;
                          return h(
                            "td",
                            {
                              key: i,
                              ref: hit ? target : null,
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
  function ProductPicker({ row, rows, index, api, busy, pick }) {
    const [show, toggle] = state(false),
      [q, setQuery] = state(row.model || row.sku || ""),
      [page, setPage] = state(1),
      [result, setResult] = state(null),
      [loading, setLoading] = state(false),
      [error, setError] = state(""),
      [verifiedPrice, setVerifiedPrice] = state(false);
    const needsKindConfirmation = restrictedKind(row);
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
    if (row.product?.id && !show && !needsKindConfirmation)
      return btn(
        "เปลี่ยนสินค้า",
        () => {
          toggle(true);
          requestAnimationFrame(() => searchField.current?.select());
        },
        false,
        busy,
      );
    return box(
      "picker",
      box(
        "bar",
        h("strong", null, "ค้นหาสินค้าใน WooCommerce"),
        row.product?.id && !needsKindConfirmation && btn("ปิด", () => toggle(false)),
      ),
      box(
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
      box(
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
      h(
        "div",
        { role: "status" },
        error ||
          (result && !result.items.length
            ? "ไม่พบสินค้าที่เลือกได้ในหน้านี้ ลองใช้บางส่วนของชื่อ รุ่น หรือรหัสสินค้า"
            : result
              ? "พบ " + result.items.length + " รายการในหน้านี้"
              : "แก้คำค้นจากเอกสารแล้วกด Enter หรือค้นหา"),
      ),
      needsKindConfirmation && result?.items.length > 0 &&
        h("label", { className: "ai-kind-confirm" },
          h("input", {
            type: "checkbox", checked: verifiedPrice, disabled: busy,
            onChange: (e) => setVerifiedPrice(e.target.checked),
          }),
          " ตรวจต้นฉบับแล้ว ราคาที่จะปรับเป็นราคาขายตรงของสินค้าที่เลือก ใช้ได้โดยไม่มีเงื่อนไขเพิ่มเติม"
        ),
      result &&
        box(
          "matches",
          result.items.map((p) => {
            const other = rows.findIndex(
              (v, k) =>
                k !== index && v.product?.id === p.id && v.state !== "skip",
            );
            const reason = p.blocked
              ? "มีโปรชั่วคราวที่ยังไม่ปิด"
              : other >= 0
                ? "ใช้แล้วในแถว " + (other + 1)
                : p.id === row.product?.id && !needsKindConfirmation && row.state !== "skip"
                  ? "เลือกอยู่"
                  : "";
            return h(
              "button",
              {
                key: p.id,
                type: "button",
                disabled: busy || !!reason || (needsKindConfirmation && !verifiedPrice),
                onClick: () => {
                  toggle(false);
                  pick(p, needsKindConfirmation && verifiedPrice);
                },
              },
              h("strong", null, p.name),
              p.variation && h("span", null, p.variation),
              h(
                "span",
                null,
                "SKU " +
                  (p.sku || "—") +
                  " · #" +
                  p.id +
                  " · " +
                  money(p.current),
              ),
              h("b", null, reason || "เลือกสินค้านี้"),
            );
          }),
        ),
      result &&
        (page > 1 || result.more) &&
        box(
          "bar",
          btn("ก่อนหน้า", () => search(page - 1), false, page === 1),
          "หน้า " + page,
          btn("ถัดไป", () => search(page + 1), false, !result.more),
        ),
    );
  }
  function Review({ job, open, run, api, busy, cfg, home, setStep }) {
    const [i, I] = state(0),
      [edit, D] = state(null),
      [filter, F] = state(""),
      [summary, U] = state(""),
      [progress, P] = state(""),
      [query, T] = state("");
    const input = ref(),
      lock = ref(false),
      timer = ref(),
      generation = ref(0);
    const base = "ai/imports/" + job.id + "/",
      rows = job.rows,
      r = rows[i],
      d = edit || r,
      product = d?.product;
    const ready = rows.filter((v) => v.state === "reviewed"),
      saved = rows.filter((v) => v.state === "saved");
    const editable = r && canMatch(r) && !restrictedKind(r);
    const reviewCard = ref(null);
    function pick(p, overrideKind = false) {
      // Use the explicit product and classification for this request; the server
      // returns a fresh draft before any price can be reviewed.
      run(() => save({ picked: p.id, overrideKind }));
    }
    function change(patch) {
      generation.current++;
      D({ ...d, ...patch, state: "draft", error: "" });
    }
    function move(n) {
      I(n);
      D(null);
    }
    function openRow(n) {
      select(n);
      reviewCard.current?.scrollIntoView({ block: "start", behavior: "smooth" });
    }
    async function save({
      review = false,
      skip = false,
      next = null,
      picked = null,
      overrideKind = false,
    } = {}) {
      if (lock.current) return;
      clearTimeout(timer.current);
      lock.current = true;
      const gen = generation.current;
      try {
        const result = await api(base + "rows/" + i, {
          revision: job.revision,
          price: d.price,
          start: d.start,
          end: d.end,
          product: picked ?? product?.id ?? 0,
          overrideKind,
          review,
          skip,
        });
        open(result);
        if (gen !== generation.current) return;
        D(null);
        if (next !== null) move(next);
        else if ((review || skip) && !result.rows[i].error) {
          const n = result.rows.findIndex(
            (v, k) => k > i && v.state === "draft",
          );
          if (n >= 0) move(n);
        }
      } finally {
        lock.current = false;
      }
    }
    effect(() => {
      if (!edit) return;
      const warn = (e) => {
        e.preventDefault();
        e.returnValue = "";
      };
      window.addEventListener("beforeunload", warn);
      timer.current = setTimeout(() => run(() => save()), 800);
      return () => {
        clearTimeout(timer.current);
        window.removeEventListener("beforeunload", warn);
      };
    }, [edit, job.revision]);
    function select(n) {
      if (!busy && rows[n]) edit ? run(() => save({ next: n })) : move(n);
    }
    effect(() => {
      const keys = (e) => {
        if (
          busy ||
          summary ||
          e.isComposing ||
          e.ctrlKey ||
          e.metaKey ||
          e.altKey
        )
          return;
        if (e.key === "Escape" && edit) {
          D(null);
          return;
        }
        if (e.target === input.current && e.key === "Enter") {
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
          select(i + (e.key === "ArrowDown" ? 1 : -1));
        }
        if (!editable) return;
        if (e.key === "e") input.current?.focus();
        if (e.key === "s") run(() => save({ skip: true }));
        if (e.key === "Enter") run(() => save({ review: true }));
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
      h("span", null, "ข้าม " + rows.filter((v) => v.state === "skip").length),
      h("span", null, "บันทึกแล้ว " + saved.length),
      h(
        "span",
        null,
        "มีข้อสังเกต " + rows.filter((v) => v.error || v.warning).length,
      ),
    );
    if (summary)
      return box(
        "card",
        h(
          "h2",
          null,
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
                  "AI อ่านได้",
                  "ก่อนปรับ",
                  "ราคาที่อนุมัติ",
                  "รายละเอียด",
                ].map((t) => h("th", { key: t }, t)),
              ),
            ),
            h(
              "tbody",
              null,
              (summary === "result"
                ? rows.map((row, index) => ({ row, index }))
                : targets
              ).map(({ row: v, index }) =>
                h(
                  "tr",
                  { key: index },
                  h("td", null, v.product?.name || v.model),
                  h("td", null, v.ai),
                  h("td", null, money(v.product?.current)),
                  h("td", null, money(v.price)),
                  h(
                    "td",
                    null,
                    v.error || states[v.state],
                    v.promotion && " · " + v.promotion,
                    job.mode === "temporary" &&
                      note(
                        v.start + " — " + v.end + " · หลังจบประมาณ " + after(v),
                      ),
                    v.op && note(v.op),
                  ),
                ),
              ),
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
    const val = Number(d?.price?.replaceAll(",", "")),
      delta = val - Number(product?.current);
    return h(
      wp.element.Fragment,
      null,
      box(
        "bar",
        counts,
        box("grow"),
        edit ? "กำลังแก้ไข…" : "บันทึกร่างแล้ว",
        btn("กลับหน้างาน", home, false, busy || !!edit),
      ),
      job.pages.some((p) => p.state !== "ok") &&
        note("บางหน้าอ่านไม่ได้หรือไม่มีรายการ ตรวจสอบในเมนูหน้าเอกสาร"),
      box(
        "split",
        h(Source, { job, r, api, busy: busy || !!edit, retry }),
        h("div", { className: "ai-card", ref: reviewCard },
          d
            ? h(
                wp.element.Fragment,
                null,
                box(
                  "bar",
                  btn("←", () => select(i - 1), false, busy || !i),
                  options(
                    i,
                    (n) => select(+n),
                    rows.map(
                      (v, k) =>
                        k +
                        1 +
                        " · " +
                        (v.model || v.sku) +
                        " · " +
                        states[v.state],
                    ),
                  ),
                  btn(
                    "→",
                    () => select(i + 1),
                    false,
                    busy || i >= rows.length - 1,
                  ),
                ),
                h("h2", null, [d.brand, d.model].join(" ") || d.sku),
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
                h(
                  "strong",
                  null,
                  product?.id
                    ? product.name +
                        " · " +
                        product.sku +
                        " (#" +
                        product.id +
                        ")"
                    : "ยังไม่ได้จับคู่สินค้า",
                ),
                note(product?.id && "จับคู่จาก " + d.method),
                canMatch(r) &&
                  h(ProductPicker, {
                    key: i,
                    row: d,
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
                    "ราคาบนเว็บ",
                    h("strong", null, money(product?.current)),
                  ),
                  box(
                    "value",
                    "ราคาปกติ",
                    h("strong", null, money(product?.base?.regular_price)),
                  ),
                  box(
                    "value",
                    "AI อ่านได้",
                    h(
                      "strong",
                      null,
                      /^\d+$/.test(d.ai) ? money(d.ai) : d.ai || "—",
                    ),
                  ),
                ),
                field(
                  "ราคาที่จะปรับ (บาท)",
                  d.price,
                  (price) => change({ price }),
                  {
                    className: "ai-price",
                    inputMode: "decimal",
                    ref: input,
                    disabled: !editable,
                    readOnly: busy,
                    onFocus: (e) => e.target.select(),
                  },
                ),
                box(
                  "bar",
                  d.price !== d.ai && "แก้ไขจากค่า AI",
                  editable &&
                    btn(
                      "คืนค่า AI",
                      () => change({ price: d.ai }),
                      false,
                      busy,
                    ),
                  product?.id &&
                    val > 0 &&
                    Number.isFinite(delta) &&
                    "ต่าง " +
                      money(delta) +
                      (Number(product.current) > 0
                        ? " (" +
                          ((100 * delta) / product.current).toFixed(1) +
                          "%)"
                        : ""),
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
                job.mode === "temporary" &&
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
                      after(d),
                  ),
                job.mode === "permanent" &&
                  note("บันทึกทันทีและล้างตารางโปรเดิม"),
                product?.current > 0 &&
                  Math.abs(delta) * 100 >=
                    cfg.warningPercent * product.current &&
                  note(
                    "⚠ ราคาเปลี่ยนเกินเกณฑ์ " +
                      cfg.warningPercent +
                      "% โปรดตรวจอีกครั้ง",
                  ),
                note(d.warning),
                product?.blocked && note("พบโปรชั่วคราวที่ยังไม่ปิด"),
                d.error && h("p", { className: "ai-error" }, d.error),
                editable &&
                  box(
                    "bar",
                    btn(
                      "ข้าม",
                      () => run(() => save({ skip: true })),
                      false,
                      busy,
                    ),
                    btn(
                      "บันทึกร่าง",
                      () => run(() => save()),
                      false,
                      busy || !edit,
                    ),
                    btn(
                      "✓ ตรวจแล้วและถัดไป",
                      () => run(() => save({ review: true })),
                      true,
                      busy || !product?.id,
                    ),
                  ),
                note(
                  "Enter ตรวจแล้ว · E แก้ราคา · S ข้าม · Esc ยกเลิกการพิมพ์",
                ),
              )
            : "ไม่พบสินค้า ลองอ่านหน้าที่มีปัญหาใหม่",
        ),
      ),
      box(
        "card",
        box(
          "bar",
          field("ค้นหารายการ", query, T),
          options(filter, F, {
            "": "ทุกสถานะ",
            unmatched: "ยังไม่จับคู่ (" + rows.filter(unmatched).length + ")",
            ...states,
          }),
          box("grow"),
          cfg.canRollback &&
            btn(
              "ตรวจสอบการย้อนกลับ",
              () => U("rollback"),
              false,
              busy ||
                !!edit ||
                !rows.some((v) => ["saved", "undoing"].includes(v.state)),
            ),
          btn(
            "ดูสรุปและยืนยัน " + ready.length + " รายการ",
            () => U("confirm"),
            true,
            busy ||
              !!edit ||
              !rows.some((v) => ["reviewed", "writing"].includes(v.state)),
          ),
        ),
        box(
          "list",
          rows.map(
            (v, k) =>
              (!filter ||
                filter === v.state ||
                (filter === "unmatched" && unmatched(v))) &&
              [v.model, v.sku, v.product?.name, v.product?.sku, v.product?.id]
                .join(" ")
                .toLowerCase()
                .includes(query.toLowerCase()) &&
              h(
                "button",
                {
                  key: k,
                  "aria-pressed": i === k,
                  disabled: busy,
                  onClick: () => openRow(k),
                },
                h("span", null, k + 1 + ". " + (v.model || v.sku)),
                h("span", null, v.price || "—"),
                h(
                  "span",
                  null,
                  unmatched(v)
                    ? "ค้นหาสินค้า" + (v.state === "skip" ? " · ข้าม" : "")
                    : states[v.state] + (v.error ? " ⚠" : ""),
                ),
              ),
          ),
        ),
      ),
    );
  }
  window.SDDAI = function ({ api, cfg }) {
    const [step, setStep] = state(2),
      [busy, B] = state(false),
      [error, E] = state(""),
      [job, J] = state(null),
      lock = ref(false);
    const settings =
      new URLSearchParams(location.search).get("ai") === "settings";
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
    const props = {
      api,
      cfg,
      run,
      busy,
      open: J,
      job,
      setStep,
      home: () => {
        setStep(2);
        J(null);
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
        link(cfg.workspaceUrl, "กลับหน้าสินค้า"),
        settings
          ? link(cfg.workspaceUrl + "&ai=import", "นำเข้าราคา")
          : cfg.canAdminister &&
              link(cfg.workspaceUrl + "&ai=settings", "ตั้งค่า AI"),
      ),
      h(
        "main",
        null,
        h("h1", null, settings ? "ตั้งค่า AI Assistant" : "นำเข้าราคาด้วย AI"),
        !settings &&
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
              cfg.workspaceUrl + "&ai=" + (settings ? "settings" : "import"),
              "โหลดใหม่",
            ),
          ),
        settings
          ? h(Settings, props)
          : !job
            ? h(Upload, props)
            : job.state === "review"
              ? h(Review, props)
              : box(
                  "card",
                  h("h2", null, job.name),
                  job.gateway && h("div", { className: "ai-gateway-panel", role: "status" },
                    h("strong", null, job.gateway.destination_changed ? "การตั้งค่า Gateway เปลี่ยน" :
                      !job.gateway.online ? "รอ AI Gateway เชื่อมต่อ" :
                      job.gateway.paused ? "Gateway พักการทำงาน" :
                      !job.gateway.ai_online ? "Gateway กำลังตรวจการเชื่อมต่อ Local AI" :
                      "ส่งเอกสารไปประมวลผลผ่าน Gateway"),
                    note(job.gateway.destination_changed ? "ยกเลิกงานและเริ่มใหม่ด้วยการตั้งค่าล่าสุด" :
                      "ปิดหน้านี้แล้วกลับมาเปิดงานของฉันได้หลังอัปโหลดครบ")),
                  stages[job.state] +
                    " · " +
                    job.done +
                    " / " +
                    job.pages.length,
                  h("progress", { max: job.pages.length, value: job.done }),
                  box(
                    "bar",
                    btn("กลับไปหน้างาน", props.home),
                    job.state === "running" &&
                      btn(
                        "เรียกคิวอีกครั้ง",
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
