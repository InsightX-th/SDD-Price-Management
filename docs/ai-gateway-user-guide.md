# SoundDD AI Gateway — v0.8.1-rc.1

Gateway เป็นโปรแกรมสำหรับ macOS Apple Silicon (macOS 13 ขึ้นไป) เพื่อให้เว็บไซต์ที่ใช้ HTTPS ติดต่อ AI บนเครือข่ายของ Mac ผ่านคิวของ SoundDD Stock & Price เดิม

## ติดตั้งบน Local dev-sdd

1. อัปเกรดปลั๊กอินจาก ZIP ของ v0.8.1-rc.1
2. เปิด Stock & Price → ตั้งค่า AI → เลือก Local AI Gateway → บันทึกการตั้งค่า
3. กดดาวน์โหลด Gateway (.dmg) หรือเปิด DMG จากชุดทดสอบ ลาก SoundDD AI Gateway.app ไปยัง Applications
4. กดสร้างรหัสเชื่อมต่อบนปลั๊กอิน จากนั้นกด **คัดลอกข้อมูลเชื่อมต่อ** แล้วกด **วางข้อมูลเชื่อมต่อ** บน Gateway และเชื่อมต่อเว็บไซต์ ตรวจว่า Website เป็น http://localhost:10018 สำหรับ Local
5. กรอก API Base URL ของ DGX Spark (ค่าเริ่มต้น http://172.16.84.14:20128/v1) และ API Key ที่มีอยู่ กดทดสอบและเริ่มใช้งาน อนุญาต Local Network หาก macOS แสดงข้อความขอสิทธิ์
6. เปิดอัตโนมัติเมื่อเข้าสู่ระบบ Mac หากต้องการ และอนุญาตใน System Settings → Login Items ตามที่ระบบแสดง
7. กลับไปที่ปลั๊กอิน ตรวจสถานะ Online/Local AI จากนั้น Test Connection และเลือก Model ID ที่ API ส่งกลับมา (ค่าเดิม prod/Qwen4-35B-FP8) บันทึก แล้วทดสอบแต่ละขั้นหรือกดทดสอบทั้งหมด

ไฟล์ RC ภายในเครื่องใช้ Ad-hoc Signing สำหรับทดสอบ Local เท่านั้น การแจกจ่ายให้เปิดได้ตามมาตรฐาน Gatekeeper ต้องมี Developer ID และ Notarization ก่อน Stable Release

## การใช้งาน

- อัปโหลด Vendor Price List จากหน้า AI Price Import ตามเดิม เมื่ออัปโหลดและเตรียม OCR ครบแล้ว สามารถปิดหน้าและกลับมาตรวจร่างภายใน 7 วัน
- หาก Gateway Offline หรือ Local AI ไม่พร้อม งานจะรออยู่ในคิว เมื่อเชื่อมต่อได้จะเริ่มประมวลผลทีละหน้า
- Gateway รับเฉพาะงานประมวลผล AI และส่งผลกลับ ปลั๊กอินตรวจ JSON จับคู่สินค้า แสดงเอกสารเทียบราคา และให้แอดมินแก้ไข/ยืนยันรายแถว
- ขณะประมวลผลสามารถกดพักรับงานใหม่จาก Menu Bar งานที่รับแล้วจะทำให้เสร็จ
- หากเกิด Timeout หรือปัญหาการเชื่อมต่อ งานจะลองใหม่ตามระยะเวลาที่กำหนด เมื่อจองงานหมดอายุ ระบบจะคืนงานเข้าคิวและปฏิเสธผลจากการจองครั้งก่อน
- เมื่อต้องเปลี่ยน Mac ให้ยกเลิกการเชื่อมต่ออุปกรณ์จากหน้าตั้งค่า AI ของเว็บไซต์ก่อนจับคู่ใหม่ งานที่ใช้ปลายทางเดิมอาจต้องสร้างใหม่
- API Key และ Gateway Token เก็บใน macOS Keychain รหัสจับคู่มีอายุ 10 นาทีและใช้ครั้งเดียว

## Smoke Test จริง (Local เท่านั้น)

1. ตรวจ Gateway และ DGX Spark ว่าสถานะ Online จากหน้า AI Settings
2. ทดสอบ Connection, Model ภาษาไทย, Structured JSON และ OCR + AI หรือ Vision ตามโหมดที่เลือก
3. อัปโหลดภาพตัวอย่างที่มีราคาขายอย่างชัดเจน ตรวจจำนวนแถวและตัวเลขกับเอกสาร
4. ปิด Gateway หนึ่งครั้งก่อนวิเคราะห์ ตรวจว่าอยู่ในคิว จากนั้นเปิด Gateway และตรวจว่าดำเนินงานต่อ
5. ทดลองแก้ราคาและจับคู่สินค้าบนร่าง ตรวจผลโดยยังไม่ยืนยันราคาจริง
6. เมื่อต้องการทดสอบการยืนยันและย้อนราคา ให้ใช้สินค้า Local ที่สร้างเพื่อทดสอบโดยเฉพาะ
7. ตรวจว่า Direct API เดิมยังเลือกใช้งานได้

ไม่ใช้ข้อมูลผู้ขายในการทดสอบระบบจำลอง และไม่เผยแพร่รุ่น Production จนกว่าการทดสอบ DGX Spark จริงและการลงนามแอปสำหรับแจกจ่ายจะผ่าน

## สำหรับการพัฒนาและแพ็กเกจ

- `gateway/build.sh` คอมไพล์ SwiftUI เป็น Apple Silicon app และสร้าง DMG ใน `outputs/gateway/`
- `SDD_GATEWAY_APP_ONLY=1 gateway/build.sh` สร้างเฉพาะ .app สำหรับทดสอบ
- หากมี Developer ID ให้กำหนด `SDD_GATEWAY_SIGN_IDENTITY` แล้วใช้กระบวนการ Notarization ขององค์กรก่อนแจกจ่าย
- `gateway/package-plugin.sh` สร้าง ZIP ปลั๊กอินที่รวม DMG สำหรับติดตั้งจากหน้า AI Settings
- `tests/local-ai-gateway.php` และ `tests/local-ai-import.php` ใช้ฐานข้อมูลสังเคราะห์ `sdd_test` ที่แยกจากร้านจริงเท่านั้น
- `gateway/Tests/TransportSmoke.swift` และ `mock-ai.py` ใช้ทดสอบ HTTP ระหว่าง native client, WordPress Local และ Mock AI บน loopback
