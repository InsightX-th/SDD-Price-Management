# ตรวจความพร้อมก่อนเปิดใช้ AI Price Import และ Scheduled Price Management

**สถานะ ณ 23 ธันวาคม 2569:** พัฒนาบน workspace และตรวจสอบใน Local ที่แยกจากร้านจริงแล้ว ยังไม่อนุญาตเปิดใช้งาน Production เพราะไม่มี Staging ที่ได้รับอนุญาตสำหรับยืนยันการเชื่อมต่อและ UAT ตามข้อกำหนด

## ข้อกำหนดธุรกิจที่ยืนยันแล้ว

- ราคาปกติและราคาโปรถาวร รองรับการปรับทันทีและกำหนดเวลาในอนาคตแยกจากกัน ราคาโปรถาวรไม่มีวันหมดอายุ ทั้งสองประเภทร่วมหน้าอัปโหลดเดียวกับโปรชั่วคราวเดิมสำหรับ Manager/Admin โดยโปรชั่วคราวใช้วันเริ่ม–วันสิ้นสุดและการคืนราคาตาม workflow เดิม
- กฎราคาเดิมของ SoundDD ใช้จำนวนเต็มบาทไม่เกิน 15 หลัก แสดงราคาและส่วนต่างด้วยทศนิยมสองตำแหน่ง เช่น `1,250.00` ไม่ปัดเศษสตางค์จากไฟล์เข้าเป็นจำนวนเต็ม
- ให้สิทธิ์ Staff เป็นรายบัญชีผ่าน capability `sdd_prepare_price_import` ในหน้าแก้ไขผู้ใช้ WordPress โดย Administrator ขอบเขตผลิตภัณฑ์ยังใช้สิทธิ์อ่านสินค้าและเจ้าของเดิม Staff ไม่ได้รับสิทธิ์แก้ราคา WooCommerce เพิ่ม ผู้ดูแลส่งลิงก์หน้าจัดเตรียมราคาจากหน้าแก้ไขผู้ใช้ได้แม้บัญชีเป็น Subscriber
- Manager และ Admin ใช้ capability ของ Price Management เดิมสำหรับการอนุมัติ ยืนยัน จัดการกฎ ยกเลิก แก้กำหนดเวลา ลองใหม่ และย้อนราคา
- เวลาราคาใหม่เป็น Asia/Bangkok (UTC+7) เก็บเป็น UTC epoch กำหนดเวลาขั้นต่ำและ grace ตาม Business Rules ป้องกันการปรับก่อนกำหนด

## การตรวจสอบบน Local WP dev-sdd

- อัปเดตปลั๊กอินที่ติดตั้งใน `dev-sdd/app/public/wp-content/plugins/sdd-stock-price` วันที่ 22 ธันวาคม 2569 โดยสำรองปลั๊กอินเดิมนอก web root ก่อนสลับไฟล์ runtime 16 ไฟล์
- วันที่ 23 ธันวาคม 2569 อัปเดตผลแก้ไขรอบเทียบ Production ไปยัง dev-sdd อีกครั้ง ไฟล์ runtime ของปลั๊กอินทั้ง 16 ไฟล์ตรงกับ workspace ทุกไบต์ ตรวจ PHP/JavaScript syntax ก่อนสลับไฟล์ และเก็บชุดสำรองเดิมไว้ที่ `dev-sdd/sdd-plugin-backups/price-parity-20261223-092435`
- ตรวจไฟล์ติดตั้งตรงกับ workspace และ Nginx loopback ส่ง JavaScript ที่ตรง checksum; ตรวจ schema version `3` จากฐาน Local ของ dev-sdd แบบ read-only หลังการเปิดใช้ ไม่มีการรันชุดทดสอบเปลี่ยนราคาบนฐานข้อมูล dev-sdd
- เลือกปรับทันที/ตั้งเวลาล่วงหน้าได้ตั้งแต่หน้าอัปโหลด การเลือกถูกบันทึกใน draft และแสดงต่อบนหน้ากำลังอ่านและหน้า Review ก่อนยืนยัน
- Direct AI และ Gateway แสดงความคืบหน้าเฉพาะตามข้อมูลจริงจาก worker พร้อมชื่อไฟล์ หน้าปัจจุบัน ผลรายหน้า และจำนวนสินค้า
- ตัวเลือกประเภทราคาและเวลามีผลเป็นการ์ดที่ใช้ native radio ขนาด 18px, keyboard focus, selected state และ responsive 1 คอลัมน์บนมือถือ; ตรวจจาก Browser จริงและอัปเดต assets ของ dev-sdd แล้ว

## ตรวจเทียบระบบเดิมบน Production และสเปก S1–S9 (23 ธันวาคม 2569)

เปิดแท็บ WordPress Production ที่ผู้ใช้ล็อกอินไว้โดยอ่านอย่างเดียว ตรวจหน้าการนำเข้าราคา รวมสามตัวเลือกเดิม, หน้า AI Assistant (Direct API), หน้าจัดการสินค้า, ปฏิทินโปรชั่วคราว, Cloudflare Purge Cache และหน้าตั้งค่าการใช้งาน ตรวจไฟล์ public assets ทั้งสี่ไฟล์ (`assets/ai.js`, `assets/ai.css`, `assets/app.js`, `assets/app.css`) จาก Production ตรงทุกไบต์กับสำเนาปลั๊กอินเดิมก่อนอัปเดต Local จึงใช้เป็นหลักฐานอ้างอิงสำหรับ workflow เดิม หน้า Production แสดงว่ายังไม่มีงานของผู้ใช้ จึงตรวจขั้นประมวลผลและแก้ราคาโดยใช้ WordPress/WooCommerce และฐานข้อมูลแยกใน Local ไม่มีการส่งงานหรือเปลี่ยนข้อมูล/การตั้งค่าบน Production

| หน้าตามข้อกำหนด | ผลการทบทวนและแก้ไข |
|---|---|
| S1 นำเข้า | คงโครงสร้างสองคอลัมน์ การลากไฟล์/วางภาพ และงานของฉันจาก Production; เพิ่มตัวเลือกเวลาของราคาปกติ/โปรถาวรพร้อมคำอธิบาย โดยคงตัวเลือกโปรชั่วคราวและวันเริ่ม–สิ้นสุดเดิม |
| S2 ตรวจสอบและตั้งเวลา | คงตัวอ่านต้นฉบับ การจับคู่ SKU การตรวจทีละแถวและ keyboard navigation; แยกสถานะพร้อม, คำเตือน, ข้อผิดพลาด, ขัดแย้ง, ไม่เปลี่ยน, ไม่รวม และรายการซ้ำ; ข้อผิดพลาดจาก preview ระบุแถวและ SKU; แสดงเกณฑ์เตือนและเวลาขั้นต่ำจากกฎจริง |
| S3 ยืนยัน | แยกจำนวน no-change/excluded/warnings, ให้เปิดรายการรายละเอียดเมื่อจำเป็น, ปรับคำอธิบายผลราคาโปรถาวรตาม immediate/scheduled และกลับมาตรวจใหม่เมื่อ server ปฏิเสธ snapshot 409 |
| S4 ส่งรายการและผลจริง | คง deep link, refresh, idempotent confirmation, แยกจำนวนสำเร็จและล้มเหลวกับสถานะ cache; ป้ายและข้อมูล Direct progress ระบุไฟล์และหน้าจริง |
| S5 จัดการการปรับราคา | เพิ่มค้นหาผู้สร้างและเรียงตามเวลาสร้างหรือเวลามีผล, ตัวกรองและจำนวนในหน้าปัจจุบันมีขอบเขตตามสิทธิ์ |
| S6 รายละเอียด | ค้นหาและกรองรายการสินค้าตามสถานะ แบ่งหน้า 25 รายการ พร้อมต้นฉบับ timeline, CSV, ชื่อผู้ทำรายการ ประวัติ และผลกระทบราคา |
| S7 อนุมัติ | แสดงคำเตือนและปิดการอนุมัติเมื่อเลยกำหนดหรือเหลือเวลาน้อยกว่ากฎขั้นต่ำ; reviewer สามารถส่งกลับแก้ไข; Staff ไม่มีสิทธิ์อนุมัติ |
| S8 Business Rules | เพิ่มประวัติการเปลี่ยนกฎและการควบคุมงานจาก audit จริง พร้อมผู้ดำเนินการ เวลา ค่าก่อนและหลัง เฉพาะ Manager/Admin |
| S9 Conflict/Retry/Rollback/Cancel | เลือกปรับทันทีหรือกำหนดเวลาล่วงหน้าสำหรับ retry/rollback ได้; การแก้ไขงานตั้งเวลาใช้กำหนดเวลาใหม่และตรวจสรุปก่อนยืนยัน |

หน้าและ workflow ที่มีอยู่เดิมนอก S1–S9 รวมถึงการตั้งค่า AI, catalog/stock, ปฏิทิน/คืนโปร, การนำเข้า CSV, audit, Debug, Cloudflare, การตั้งค่าแบรนด์ ใช้ assets/app.js และ assets/app.css เดิมเป็นหลัก การเปลี่ยน app.js มีเฉพาะการแสดงลิงก์และเปิด AI workspace ตามสิทธิ์ Staff เท่านั้น ทวนการทำงานด้วยชุด regression ของระบบเดิม เนื้อหาและข้อมูลจริงของร่าง Production ที่ไม่มีอยู่ยังตรวจหน้าจอจาก Production โดยตรงไม่ได้ และต้องตรวจกับข้อมูลที่ได้รับอนุญาตใน Staging

ผลทดสอบซ้ำของวันที่ 23 ธันวาคม 2569

- WordPress/WooCommerce: 102 lifecycle checks, 64 acceptance checks, 55 legacy AI import checks, 63 Gateway checks และ 44 regression checks ของโปร/การแก้ไขราคาเดิม
- Node: 106 ผ่าน ไม่มี failure (สี่ browser suites รันแยกด้วย browser fixture และผ่านทั้งหมด)
- Browser: ทดสอบ Admin, Staff, 13 job states, scheduled retry, rule history พร้อมเปลี่ยนและคืนค่ากฎในฐานทดสอบ, การนำเข้าโปรชั่วคราว และ Direct current page, WCAG automated checks และ reflow บนมือถือ
- โหลดหน้าจอระบบเดิมจริงบน Local ได้แก่ AI Assistant, รายการสินค้า, ปฏิทินโปร, Cloudflare, การตั้งค่า และ Debug ผ่าน หลังแก้ UI รายละเอียดและตัวกรอง
- PHP document/AI: 27 checks ผ่าน รวมไฟล์และการป้องกัน payload ที่ไม่อนุญาต

หลักฐานรอบนี้อยู่ที่ `outputs/price-import-production-evidence/parity-results.txt` พร้อมภาพ Local `price-detail-partial.png` และ `price-rules-history.png`.

## หลักฐานการทดสอบ Local

ใช้ WordPress/WooCommerce ที่คัดลอกเฉพาะไฟล์โปรแกรมลงในพื้นที่ชั่วคราว ฐานข้อมูล MySQL socket-only ชื่อ `sdd_test`, `sdd_recovery_qa` และ `sdd_migration_qa` สร้างบัญชีและสินค้าทดสอบขึ้นใหม่ ไม่มีการเชื่อมต่อฐานข้อมูลหรือเปลี่ยนราคาของร้านจริง ปิด HTTP ภายนอกในชุด fixture

| ชุดทดสอบ | ผลที่ตรวจได้ |
|---|---|
| Node client regressions `node --test tests/*.cjs` | 106 ผ่านรวม price table และ Direct progress tests; Browser fixture 4 ชุดรันแยกด้วย Playwright |
| `tests/browser-price-updates.cjs` | ผ่านบน WordPress ที่รันจริง อัปโหลด CSV จับคู่ ตรวจราคาและส่วนต่าง 200.00 ตั้งเวลา เปิดกลับหลัง refresh ยกเลิก แสดงตารางที่ viewport 320/390/720/768px โดยหน้าไม่ล้นทั้งหน้า, keyboard focus, invalid date และ lost HTTP response replay |
| `tests/browser-price-staff.cjs` | ผ่านบัญชี Subscriber ที่ได้รับ capability โดยตรง เข้าเฉพาะ workspace SoundDD, submit เพื่อรออนุมัติ, หน้าจัดการสินค้า WooCommerce ถูกปฏิเสธ และ REST mutation 18 เส้นทางตอบ 403 |
| `tests/browser-price-temporary.cjs` | เลือกโปรชั่วคราวจากหน้า upload เดียวกัน, ส่ง legacy mode จริง, Direct queue แสดงไฟล์/หน้าและยกเลิกได้ |
| `tests/browser-price-management.cjs` | สร้าง job จริงครบ 13 สถานะใน Local; UI แสดงสถานะ, partial/retry, report download, loading/filter/error state และ axe audits ผ่าน |
| `tests/local-price-updates.php` | 102 assertions ผ่านการทดสอบราคา/เวลา/Staff/อนุมัติ/ความสัมพันธ์ราคา/ราคาโปรถาวร/การลบและแก้ราคาคู่/รวมงานต่างประเภท ณ เวลาเดียวกัน/ยกเลิกและ downstream/แก้กำหนดเวลา/Rollback/กฎและต้นทุน/คำสั่งซ้ำ และ order snapshot รวม email queue dedupe, failure retry และ in-app notices |
| `tests/local-price-acceptance.php` | 64 checks ผ่านรอบล่าสุด ครอบคลุม validation/duplicates/exclusions, permissions/source, replay/conflict, active sale impact, reports/filter, late approval/execution, real database lock fault/retry, outbox, publication feed, AI recommendation/fallback, rules/history และ schema preservation |
| `tests/local-price-race.php` | ผ่านสอง process แข่งขันยืนยัน ผู้ชนะหนึ่งรายการ; cancel กับ worker claim ได้ terminal outcome ที่สอดคล้องกับราคาจริง |
| `tests/local-price-recovery.php` | ผ่านการตัดการเชื่อมต่อ MySQL ใน transaction และหลัง commit; unknown operation ถูกพิสูจน์และ fence; committed result ไม่เขียนซ้ำ |
| `tests/local-price-migration.php` | ยืนยันจาก baseline commit `50e07b5` ที่ติดตั้งใน DB ใหม่จริง แล้วสลับเป็นโค้ดปัจจุบัน: schema additive, legacy reviewed draft, product/sale/order snapshot คงอยู่ และ worker process ใหม่ commit job ครั้งเดียว |
| `tests/local-price-scheduler.php` | ผ่าน Action Scheduler ผ่าน PHP process อิสระโดยไม่มี browser/session ของผู้สร้าง และ WooCommerce cart session เดิมคำนวณราคาใหม่เมื่อโหลดอีกครั้ง |
| `tests/local-price-load.php`, `tests/local-price-checkout-load.php` | 500 สินค้าจริง, 5 งาน ณ 00:00 Bangkok (ฉีดเวลา worker), commit ครบใน **58.1 วินาที** (setup 59.45s, preview/approval 8.13s) พร้อม PHP process แยกสร้างคำสั่งซื้อ WooCommerce 276 รายการ ยอด 1,000 จำนวน 132 และ 1,200 จำนวน 144 ทุก order snapshot คงเดิม; ไม่มี external cache/payment gateway |
| `tests/local-price-read-performance.php` | หลังลดการอ่าน product ซ้ำภายใน canonical lock และ bulk prime scope: single 500-row batch preview 4.8s, confirm 5.36s, worker 42.26s และ commit ครบ 500 รายการ; p95 จาก 12 cold-runtime reads list 187ms, full 500-row detail 327.7ms; ก่อนปรับปรุง worker 65.2s และ list 507ms. ต้องยืนยัน SLA infra จริงใน Staging |
| `tests/local-ai-import.php`, `tests/local-ai-gateway.php` | ผ่านการนำเข้าด้วย AI fixture transport, การจับคู่, ยืนยัน, Gateway lease/retry และผลล่าช้า; Direct worker รายงาน queued/actual current page และบันทึกวัน/เวลาตั้งแต่ upload; การรวม exact duplicate ถูกปรับตามสเปก |
| `tests/local-priority-one.php`, `tests/local-priority-two-three.php`, `tests/local-promotion-import.php`, `tests/local-writer-connection-loss.php` | ผ่าน regression ของโปรเดิม การคืนราคา/คิว และ transaction loss (รันทดสอบตามเงื่อนไข fixture ของแต่ละชุด) |
| `tests/ai-documents.php`, `tests/ai-client.php` | ผ่าน BOM, leading zero ทั้งข้อความและรูปแบบ Excel, formula cached result, external relationship, file type, exact source และ schema คำแนะนำ AI |
| `tests/cache-health-route.php`, `tests/cache-queue-safety.php`, `tests/cache-url-targets.php`, `tests/cloudflare-connection.php`, `tests/publication-diagnostics.php`, `tests/catalog-performance.php` | ผ่านชุด offline/cache/security/report regressions ที่มีอยู่ |

หลักฐานภาพหน้าจอจาก Browser จริงเก็บที่ `outputs/price-import-production-evidence/price-review-desktop.png` และ `price-review-mobile.png` ข้อมูลในภาพเป็น SKU สังเคราะห์ในฐานข้อมูล Local

## Acceptance Criteria ตามสเปก T01–T70

**Local ผ่าน** หมายถึง expected outcome ที่ทดสอบได้ใน Local มีหลักฐานผ่าน ส่วน **Local ผ่าน / Staging** ระบุกรณีที่ต้องยืนยันซ้ำกับระบบจริงตามเงื่อนไขในคอลัมน์หลักฐาน การทดสอบ provider และ cache ด้วย fixture มีขอบเขตเฉพาะ Local

| ID | ผล | หลักฐาน / สิ่งที่ต้องตรวจเพิ่ม |
|---|---|---|
| T01 | Local ผ่าน | immediate ผ่าน approved worker, actual DB, event เดียว |
| T02 | Local ผ่าน | scheduled regular, no early activation, due commit |
| T03 | Local ผ่าน | immediate permanent sale ไม่มี expiry |
| T04 | Local ผ่าน | scheduled permanent sale ไม่มี expiry |
| T05 | Local ผ่าน | Staff ทั้งสอง type × immediate/scheduled ต้องรอ approval และผ่านการอนุมัติจริงใน WooCommerce |
| T06 | Local ผ่าน | Staff browser submit ผ่าน, WooCommerce product editor ถูกปฏิเสธ และ REST mutation 18 เส้นทางรวม confirm/reject/return/retry/rollback/rules/controls ตอบ 403 |
| T07 | Local ผ่าน | Administrator และ shop_manager ใช้ module capabilities เดียวกัน |
| T08 | Local ผ่าน | สองบัญชี Staff แยกกันถูกปฏิเสธ raw source, job, report, timeline และ catalog search ข้าม scope |
| T09 | Local ผ่าน | Bangkok 30 ธ.ค. 00:00 = 29 ธ.ค. 17:00Z |
| T10 | Local ผ่าน | invalid date/time, past และ below lead ถูกปฏิเสธจาก server; browser แสดง error และไม่เข้าสู่ confirmation |
| T11 | Local ผ่าน | CSV BOM, leading zeros แบบ text/Excel numeric format, multi-sheet ที่คอลัมน์และ header ต่างกัน และ manual mapping คงตำแหน่งต้นฉบับ |
| T12 | Local ผ่าน | MIME mismatch, corrupt archive, cached formula, external relationships, macro, embedded object, archive traversal, oversized compressed entry และ CSV row ถูกปฏิเสธ |
| T13 | Local ผ่าน | unknown/ambiguous SKU, manual matching และ deterministic column fallback ผ่าน |
| T14 | Local ผ่าน / Staging | ผล AI ที่สร้าง product ID/SKU และราคาเองถูกตรวจจาก source; output ที่ขอเขียนราคา/provider timeout ถูกปฏิเสธ และ manual mapping ยังใช้ได้; Staging ตรวจ provider จริง |
| T15 | Local ผ่าน | exact duplicate รวมหนึ่งรายการพร้อม source refs และ canonical event เดียว |
| T16 | Local ผ่าน | duplicate target ที่ราคาต่างกันทั้งสองแถวถูก block; ไม่มี last-row wins |
| T17 | Local ผ่าน | null, 0, negative, fractional baht, overflow, exponent, invalid comma ถูก block; ราคา 15 หลักพอดีตรวจและเก็บ exact |
| T18 | Local ผ่าน | no-change ถูก skip ด้วยเหตุผล; batch ผสมยังเปลี่ยนเฉพาะ valid row และ no-change ไม่เกิด event |
| T19 | Local ผ่าน | regular ต่ำกว่า sale ถูก block จนมี paired correction ที่ valid |
| T20 | Local ผ่าน | sale >= regular ถูกปฏิเสธใน regression |
| T21 | Local ผ่าน / Staging | จำลอง regular increase ที่มี active permanent sale: selling price คงเดิมและ preview ไม่ reserve/mutate; Staging ตรวจ dynamic pricing filters ของร้าน |
| T22 | Local ผ่าน | add/remove permanent sale, nullable WC representation |
| T23 | Local ผ่าน | atomic linked regular/sale, rollback คู่ |
| T24 | Local ผ่าน | exact threshold 30% เตือนและต้อง acknowledgement; 29.9% ไม่เตือน |
| T25 | Local ผ่าน / Staging | exact COGS, missing/below-cost warning และ block policy ผ่าน; Staging ตรวจต้นทุนและฐานภาษีจริง |
| T26 | Local ผ่าน | mixed valid/no-change/error: ต้อง acknowledge exclusion, valid row เท่านั้นที่ apply และ excluded ไม่เป็น failed |
| T27 | Local ผ่าน | backend no_actionable, browser ปิดปุ่มตรวจสรุปเมื่อพร้อม 0 รายการ |
| T28 | Local ผ่าน | ตารางจริงแสดง `+200.00` และ format สองตำแหน่ง; ทวน negative/no-change/huge amount |
| T29 | Local ผ่าน | sequence same product different time, projected baseline |
| T30 | Local ผ่าน | concurrent admins ได้ unique reservation หนึ่งรายการ |
| T31 | Local ผ่าน | กลุ่มต่างประเภทเวลาเดียวกันต้องยืนยันรวม explicitly supersede เดิมและ commit คู่พร้อมกัน |
| T32 | Local ผ่าน | current 1,000, projected 1,100, new 1,250 => difference 150 |
| T33 | Local ผ่าน | cancel downstream acknowledgement/invalidation และ atomic reschedule |
| T34 | Local ผ่าน | native WooCommerce guard; direct meta change ที่อยู่นอก guard ตรวจพบ preflight และไม่ overwrite |
| T35 | Local ผ่าน | competing confirmations หนึ่งผู้ชนะ; stale snapshot 409 และไม่มี write |
| T36 | Local ผ่าน | process claim/cancel หนึ่ง consistent terminal outcome |
| T37 | Local ผ่าน | reschedule/approved amendment สร้าง revision ใหม่, validate/confirm และเก็บ original intent |
| T38 | Local ผ่าน | approval หลังเวลามีผลถูกปฏิเสธ ราคาเดิมคงอยู่ และสามารถส่งกลับเพื่อแก้ไขกำหนดเวลา |
| T39 | Local ผ่าน | rule version invalidation และ approver capability revocation ก่อน execution ถูก block |
| T40 | Local ผ่าน | deleted product ในงานผสม blocked; independent row สำเร็จ; native price change และ projected revision ตรวจซ้ำ |
| T41 | Local ผ่าน | duplicate worker delivery ไม่เขียนซ้ำ |
| T42 | Local ผ่าน | actual connection loss ก่อน/หลัง commit และ reconcile receipt |
| T43 | Local ผ่าน | worker ภายใน grace ทำงานด้วยเวลา server ที่ฉีดได้ และแสดง actual timestamp/commit lag |
| T44 | Local ผ่าน | ล่าช้าเกิน grace ไป needs_review ไม่มี mutation |
| T45 | Local ผ่าน | real MySQL operation-lock fault จาก DB session แยกใช้ retry budget 5 ครั้ง; สินค้าอื่น commit และ eligible retry สำเร็จครั้งเดียว |
| T46 | Local ผ่าน / Staging | actual durable cache outbox ถูก fault-inject หลัง commit; sync_failed, sync-only retry และ dry-run unverified ถูกแยกจากราคา; Staging ทดสอบ Cloudflare และ storefront latency จริง |
| T47 | Local ผ่าน / Staging | out-of-order worker delivery ไม่เขียนทับราคาใหม่ และ real publication feed ส่ง revision ที่เรียงถูกต้อง; Staging ตรวจ consumer ภายนอก |
| T48 | Local ผ่าน | order total เดิมคงอยู่หลังเปลี่ยนราคา |
| T49 | Local ผ่าน / Staging | WooCommerce cart session recalculated และ actual checkout order creation ภายใต้ concurrent price update ผ่าน 276 รายการ; Staging ตรวจ storefront customer review/payment extensions จริง |
| T50 | Local ผ่าน | compensation transaction และ immutable job history |
| T51 | Local ผ่าน | later price revision รวมถึงเปลี่ยนราคากลับมาเป็นจำนวนเดิม (ABA) ป้องกัน rollback |
| T52 | Local ผ่าน | rollback linked กู้ sale/regular พร้อมกัน และ typed removal |
| T53 | Local ผ่าน | blocked/failed item สร้าง reviewed linked retry ใหม่; applied item ปฏิเสธ และ history เดิมคงอยู่ |
| T54 | Local ผ่าน | idempotency replay backend และ browser สูญเสีย response หลัง server ยืนยัน: retry ได้ job ID เดิมและ reservation เดียว |
| T55 | Local ผ่าน / Staging | in-app notice, email dedupe/failure retry โดยราคาเดิมที่ commit คงอยู่; Staging ทวน SMTP delivery |
| T56 | Local ผ่าน | CSV formula neutralized, excluded rows พร้อมเหตุผล, item sync state, cross-account deny และ Staff margin redaction |
| T57 | Local ผ่าน / Staging | keyboard focus เข้า/กลับ confirmation, keyboard-scrollable table, desktop/320/390/720/768px reflow (รวมพื้นที่ layout เทียบเท่า 200% ที่ 1440px) และ axe-core WCAG บนหน้าจอจริงผ่าน; ทดสอบ assistive technology และ browser zoom จริงกับ target OS/browser ใน UAT |
| T58 | Local ผ่าน | real browser ตั้งวันตั้งแต่ upload และคงค่าใน review, schedule/cancel/reload, 13 actual job statuses, empty row/job filters, loading/error, disabled zero actionable และ lost-response feedback; Direct current-file/page status |
| T59 | Local ผ่าน / Staging | midnight 500 items/5 jobs ใน 58.1s ขณะสร้าง 276 orders จริง; single batch 500 commit ครบใน 42.26s หลัง optimize; p95 list 187ms, full detail 327.7ms; Staging วัด production-like throughput, cache propagation และ end-to-end SLA |
| T60 | Local ผ่าน / Staging | baseline commit จริง → current schema บน DB แยก, product/sale/draft/orders คงอยู่, process ใหม่ทำ approved job และ recovery connection loss ผ่าน; Staging ตรวจ rolling deployment ของ host จริง |
| T61 | Local ผ่าน | stale reviewed snapshot คืน 409 และราคาแก้ล่าสุดคงอยู่; version/hash guard และ concurrent tests ผ่าน |
| T62 | Local ผ่าน / Staging | legacy temporary promotion regressions และ WooCommerce core VAT 7% ผ่าน; Staging ตรวจ pricing/tax extensions ของร้าน |
| T63 | Local ผ่าน | manager capabilities, rule change/audit และ Staff GET/POST management scope ถูกปฏิเสธจาก server |
| T64 | Local ผ่าน | เจ้าของ draft และ relevant approved source เข้าถึงได้; foreign Staff raw source/job/timeline/search/report ไม่ได้ |
| T65 | Local ผ่าน | mixed terminal states, applied/blocked/failed และ excluded/no-change แยกจำนวนถูกต้อง; reconciliation และ retry tests ผ่าน |
| T66 | Local ผ่าน | Action Scheduler worker process ทำงานโดยไม่มี browser/session |
| T67 | Local ผ่าน / Staging | active sale simulation before/after, selling price unchanged, zero preview mutation/reservation; Staging ตรวจ extension-specific prices |
| T68 | Local ผ่าน / Staging | comparable COGS precision, additive variation COGS 600.75, VAT 7%, missing cost และ Staff margin redaction ผ่าน; Staging ตรวจ actual cost integrations |
| T69 | Local ผ่าน / Staging | actual advisory endpoint บน test transport, allowlisted output, rejected injected write และ timeout ไม่แก้ราคา; Staging ตรวจ Direct/Gateway จริง |
| T70 | Local ผ่าน | named group, scope, type/status/creator/effective/processed date filters, exact projected/executed report และ CSV |

## Production release gates

| Gate | สถานะก่อนปล่อย |
|---|---|
| Discovery และ integration/compatibility decisions | บันทึกใน `docs/plans/ai-price-import-production.md` แล้ว |
| Real DB/worker/permission lifecycle | Local integration 102 + 64 checks, actual browser และ worker ผ่าน; ทวน Staging requirements ก่อน release |
| Additive migration และ preservation | Local baseline 0.8.2 จาก commit จริง → current migration และ restart ผ่าน; Staging dry-run representative store DB และ rolling deployment |
| Exact money, relationships, timeline, auth | Local cases หลักผ่าน; ทวนขอบเขตกระบวนการราคาและ role configuration ของร้านจริง |
| Approval/revision/idempotency/locking/recovery | Local concurrency, MySQL connection-loss, browser lost-response replay และ real lock fault/retry ผ่าน; Staging ทวน deployment จริง |
| Scheduling/SLA | Local independent scheduler, timezone, missed grace, 500 งานพร้อม checkout 58.1s และ single batch 500 หลัง optimize 42.26s; Staging วัด healthy/peak SLO และ external propagation |
| Storefront/cart/checkout/order/cache/index | WooCommerce core cart, concurrent checkout orders, historical order และ real publication feed/outbox ผ่าน Local; Cloudflare, channel consumers, dynamic pricing, customer review และ payment จริงตรวจ Staging |
| Audit, reports, retry, rollback, configuration, alerts | Local core flows, email dedupe/failure retry, in-app notices, named group/filters, scope, CSV exclusion และ monetary report ผ่าน; ทดสอบ SMTP และธุรกิจจริงใน Staging |
| Security review | Local capability, cross-account scope, REST nonce, safe CSV, malicious archive/formula, AI advisory/fallback และ 18 denied Staff mutations ผ่าน; ทวน identity setup และ actual provider/native integration บน Staging |
| UI E2E/accessibility/responsive | Local Browser Admin/Staff และ 13 status screens ผ่าน; axe-core WCAG automated ไม่มี violations (native control contrast 7.06–12.32:1), keyboard focus และ responsive reflow ผ่าน; UAT ตรวจ assistive technology และ actual browser zoom |
| Load/failure/monitoring | 500 actual WooCommerce updates พร้อม 276 orders และ fault/concurrency/reconciliation ผ่าน Local; ต้องวัด production-like checkout/cache latency และระบบ alert/on-call จริงบน Staging |
| Business UAT/staging sign-off | **รอ Staging ที่ได้รับอนุญาต** |
| No unresolved critical release gates | **ยังไม่ผ่าน** |

## Operational runbook

### ก่อนเปิดใช้งาน

1. สำรองฐานข้อมูลและโค้ด Production แล้วตรวจขนาดตาราง InnoDB และสิทธิ์ WordPress ของทั้งสามกลุ่มใน Staging โดยเฉพาะ `sdd_prepare_price_import`, `sdd_view_products`, `sdd_bulk_edit`, `sdd_rollback`, `sdd_manage_settings` และ WooCommerce product capabilities
2. ติดตั้ง schema แบบ additive (`sdd_price_jobs`, `sdd_price_items`, `sdd_price_audit`, `sdd_price_notifications` ภายใต้ prefix ของเว็บไซต์) ให้สัมพันธ์กับ schema ราคาที่มีอยู่ ไม่มีการแปลงหรือล้างราคาเดิม ตรวจ unique key และ status indexes รวมถึง upgrade จากฐาน 0.8.2
3. ค่าเริ่มต้นของระบบใหม่บน environment Production/Staging พักรับ submission ใหม่ (`accept_new=false`) และยังให้ job ที่ได้รับอนุมัติไว้ทำงาน (`execute=true`) หลังผ่าน gates ให้ Manager/Admin เปิดเฉพาะหน้าควบคุมงานราคาใน `จัดการการปรับราคา → ตั้งค่าการปรับราคา`
4. ตรวจเวลาระบบ (NTP), Asia/Bangkok, PHP >=8.2, WooCommerce >=10, Zip, SimpleXML, fileinfo, mbstring, database locks, Action Scheduler และ WP-Cron runner ที่ไม่พึ่ง request จาก browser
5. ตั้ง runner ของโฮสต์ให้ตรวจ WP-Cron/Action Scheduler อย่างน้อยทุกนาที เช่น `wp cron event run --due-now --path=/path/to/wordpress --quiet` ตามนโยบายโฮสต์ ไม่เปิด runner สองระบบที่แก้ข้อมูลด้วยคำสั่ง SQL โดยตรง หากใช้ Action Scheduler runner แยก ให้รวม `sdd_price_update_execute` และคิว cache/feed เดิมตามรูปแบบที่โฮสต์รองรับ
6. Direct AI บน Production ต้องใช้ HTTPS. เก็บ `SDD_AI_KEY`/`SDD_AI_URL` ผ่าน configuration/secret management เดิม หลีกเลี่ยง HTTP ข้ามเครือข่าย; สำหรับ API private HTTPS ที่องค์กรอนุญาตโดยชัดเจน สามารถกำหนด `SDD_AI_ALLOW_PRIVATE_URL=true` พร้อม pin URL ใน `SDD_AI_URL`; Local AI Gateway ใช้กลไก pairing เดิม
7. ตรวจ Cloudflare configuration และ purge mode. โหมด hybrid นำงาน `price_update` เข้าคิวอัตโนมัติ หากใช้ manual/dry-run หรือปิด dispatch หน้าจอจะแสดงสถานะ sync ตามจริง ต้องทวนราคาที่ storefront เสมอหลัง purge acceptance
8. กำหนด warning %, lead, grace, COGS basis, missing-cost policy, email notifications ตามธุรกิจ ค่า margin ใช้ COGS ของ WooCommerce เมื่อเปิดฟีเจอร์และยืนยันฐานเปรียบเทียบได้เท่านั้น อัตราภาษีฐานเดี่ยวที่ไม่ compound คำนวณเป็น minor units; กรณีภาษีซับซ้อนที่ไม่สามารถเทียบฐานให้ครบต้องแสดง unavailable

### ตรวจคิวและเหตุขัดข้อง

- เจ้าของงานด้านธุรกิจ: Manager/Admin ของ SoundDD. เจ้าของด้านปฏิบัติการ: ผู้ดูแล WordPress/hosting และผู้ดูแล Cloudflare/Gateway ที่ได้รับมอบหมาย (ต้องระบุชื่อ/ช่องทาง on-call จริงก่อน release)
- ตรวจหน้า `ตั้งค่าการปรับราคา → สถานะงานอัตโนมัติ`: เวลาตรวจคิวและ worker ล่าสุด, จำนวนงานถึงกำหนด, lag สูงสุด, queue state และข้อผิดพลาด notification. ตั้ง monitoring ภายนอกแจ้งเมื่อ scan/worker ไม่อัปเดตหรือ lag เกิน SLA รวมทั้ง queue status failed/sync_failed/needs_review
- สถานะ `scheduled` ยังไม่เปลี่ยนราคา จนถึง effective instant; `processing` ห้าม cancel/edit; `applied` เป็นผล commit WooCommerce; `sync_pending`/`sync_failed` แสดงว่าบางราคา commit แล้ว แต่ storefront sync ยังไม่ยืนยันสำเร็จทั้งหมด
- หากราคา/สิทธิ์/ต้นทุน/กฎเปลี่ยนหลัง review: เปิด needs_review, ตรวจ timeline และ snapshot; สร้าง revision ใหม่พร้อม authorization ไม่เปลี่ยน expected baseline หรือ operation UUID เพื่อบังคับผ่าน
- หากขาดการเชื่อมต่อ MySQL: ตรวจ receipt ใน Writer. ห้ามส่งคำสั่งเก่าซ้ำด้วย UUID ใหม่ก่อนพิสูจน์ผล ใช้ `ตรวจผลคำสั่งเดิม` เพื่อ reconcile หรือ fence คำสั่งที่พิสูจน์ได้ว่าไม่ commit; retry เป็น revision ใหม่สำหรับรายการที่ eligible เท่านั้น
- หากแคชผิดพลาดหลัง commit ให้ใช้ `ลองอัปเดตหน้าร้านใหม่` หรือหน้าคิว Cloudflare ตามนโยบายเดิม ซึ่งทำ retry เฉพาะ sync. ห้าม reapply ราคาเพื่อแก้ cache
- หากต้องพักรับงานใหม่ ใช้ `accept_new=false`; งาน approved เดิมยังเดินต่อได้. หากต้องพัก worker ใช้ `execute=false`; คิวและ approvals คงอยู่ ทวน overdue และ needs_review ก่อน resume. การพักเกิน grace ไม่มีการ backdate หรือ apply อัตโนมัติ
- การย้อนราคาต้องสร้าง compensation ใหม่ เห็นราคาเดิมจริง/current/target, ผ่าน validation version และเหตุผล; หากมีการแก้ราคาภายหลังให้ตรวจ conflict. ห้ามลบ price event หรือแก้ใบสั่งซื้อเดิม
- ใช้ retention เดิมของ raw AI draft (7 วัน) และ business history (90 วันสำหรับ terminal ที่ไม่เป็น dependency ของงานที่ยังดำเนินอยู่). สิทธิ์แยกตามบัญชี/scope; เก็บ source coordinates/hash แม้ raw file หมดอายุ

### Checklist การทดสอบบน Staging หลังได้รับอนุญาต

- [ ] Clone ที่ได้รับอนุญาตและ synthetic SKU ไม่กระทบร้านจริง; backup และ migration dry-run สำเร็จ
- [ ] Admin และ Manager ทุก action เหมือนกันใน module; Staff submit ทั้งสอง mode/type, REST denial, cross-user/source/report/timeline และ revoke ก่อน due
- [ ] Import CSV/XLSX หลาย sheet, invalid files, zip bomb, duplicate conflict, stale mapping และ provider outage; ทดสอบ Direct/Gateway จริงโดยใช้ข้อมูลที่ได้รับอนุญาต
- [ ] Midnight actual scheduling, simultaneous jobs, cold start, downtime grace, worker restart, clock drift, cancel/approval race, rolling deployment
- [ ] ราคา authoritative ถูกต้องก่อน/หลัง effective, actual listing/detail, search/index/feed/channel, Cloudflare purge latency, cart/customer review/checkout/payment snapshots และ existing pricing/promotions/tax semantics
- [ ] Margin จากต้นทุนจริงโดยใช้ฐาน net ที่เทียบกันได้, warnings/approval, report accuracy, notifications/email และ alerting จริง
- [ ] Worst supported workload 500 แถว + concurrent checkout, วัด lag และ propagation target (≤60s ตามที่เสนอ) และ p95 API. ระบุ SLA ที่ยืนยันได้จาก infrastructure จริง
- [ ] Browser E2E ทุก state/role/transition, desktop/tablet/mobile, keyboard, focus, screen reader, zoom 200%, Thai text และตัวเลขใหญ่; แก้ P0/P1 ทั้งหมด
- [ ] ทดสอบ rollback/retry/reconcile, sync-only retry และ operational pause/resume; ทดสอบ deployment rollback โดยไม่ทิ้ง approved jobs
- [ ] Business UAT + operational readiness sign-off และ authorized controlled production smoke บน SKU ที่กำหนด

ห้ามเปิด submission บน Production จนทุก critical gate ผ่าน พร้อมหลักฐานและการอนุมัติจากเจ้าของระบบ
