# Production Checklist v29 Stable Release

## Railway Variables ที่ต้องมี
- `APP_ENV=production`
- `APP_DEBUG=false`
- `APP_URL=https://raikhaisaengstrawberrydemo-production.up.railway.app`

## Social Login Variables
ใส่เมื่อพร้อมใช้งานจริง
- `GOOGLE_CLIENT_ID`
- `GOOGLE_CLIENT_SECRET`
- `GOOGLE_REDIRECT_URI=https://raikhaisaengstrawberrydemo-production.up.railway.app/auth/google/callback`
- `FACEBOOK_CLIENT_ID`
- `FACEBOOK_CLIENT_SECRET`
- `FACEBOOK_REDIRECT_URI=https://raikhaisaengstrawberrydemo-production.up.railway.app/auth/facebook/callback`
- `LINE_CLIENT_ID`
- `LINE_CLIENT_SECRET`
- `LINE_REDIRECT_URI=https://raikhaisaengstrawberrydemo-production.up.railway.app/auth/line/callback`

## ก่อน Deploy
1. เข้า Admin > Backup / Export แล้ว Export ข้อมูลสำคัญ
2. ตรวจ `APP_DEBUG=false`
3. ตรวจ `APP_ENV=production` · ข้อมูลตัวอย่างใส่ได้เฉพาะเครื่องทดสอบ
4. Commit และ Push GitHub ให้เรียบร้อย

## หลัง Deploy
```bash
php artisan optimize:clear
php artisan migrate --force
php artisan storage:link
php artisan photos:make-private
```

`photos:make-private` ย้ายรูปพนักงานและรูปลูกค้าที่อัปโหลดไว้ก่อนเวอร์ชันนี้ไปที่เก็บส่วนตัว รันซ้ำได้ · ที่เก็บถาวรของเซิร์ฟเวอร์ต้องรวม `storage/app/private` ด้วย

ห้ามรัน `db:seed` บนเว็บจริง

ครั้งแรกครั้งเดียว: สร้างแอดมินสูงสุด ระบบจะให้พิมพ์รหัสผ่านเอง ห้ามใส่รหัสในคำสั่ง
```bash
php artisan admin:create owner@example.test
```
ถ้าฐานข้อมูลนี้เคยใส่ข้อมูลตัวอย่างมาก่อน ให้เริ่มจากฐานข้อมูลเปล่า หรือเปลี่ยนรหัสและปิดบัญชีตัวอย่างทุกบัญชีก่อนเปิดเว็บ

## ทดสอบหลัง Deploy
- หน้าแรก / หน้าสินค้า / รายละเอียดสินค้า เปิดได้
- Login Member/Admin/Super Admin ได้
- Admin > สินค้า: แก้สินค้าแล้วกลับหน้าเดิม/เลื่อนตำแหน่งล่าสุดได้
- Admin > โฆษณา / โปรโมชั่น: แก้รูปข้างโปรโมชั่น ข้อความ ปุ่ม ลิงก์ได้
- Admin > Activity Log: หลังแก้ข้อมูลสำคัญต้องมีประวัติขึ้น
- Admin > Backup / Export: ดาวน์โหลด CSV ได้
- Admin > Social Login Status: Callback URL แสดงถูกต้อง
- Checkout: VAT + ค่าส่ง คำนวณถูกต้อง
- จังหวัด/อำเภอ/ตำบล/ไปรษณีย์ โหลดได้
- ยกเลิกออเดอร์แล้วคืน Stock แค่ครั้งเดียว
- Login ผิดเกิน 5 ครั้ง ถูกหน่วงชั่วคราว
- ไม่ขึ้น Chrome “Send anyway” หลังบันทึกฟอร์ม


## ตรวจหลัง v29.1
- [ ] หน้ารายละเอียดสินค้า ปุ่ม − / + กดง่ายและเหมือนหน้าตะกร้า
- [ ] Footer map ปักตำแหน่ง 18.854859, 98.561256
- [ ] เบอร์คุณตี๋เป็น 089-265-5685

## V4 Checklist

- [ ] ทดสอบเซ็นลายเซ็นบนมือถือ
- [ ] ทดสอบพิมพ์ใบงาน A4 และ Save as PDF
- [ ] ทดสอบ QR Code เปิด Google Maps
- [ ] ทดสอบปุ่มโทรบนมือถือ
- [ ] ทดสอบปุ่ม LINE เมื่อมี/ไม่มี LINE ID
- [ ] ทดสอบ GPS Check-in เมื่อ Browser อนุญาต/ไม่อนุญาต Location
- [ ] ทดสอบ Dashboard งานนัดสำรวจพรุ่งนี้
- [ ] ทดสอบ Dashboard งานเริ่มพรุ่งนี้
- [ ] ทดสอบงานเกินกำหนด
- [ ] ทดสอบประวัติการเปลี่ยนสถานะใบงาน


## V6 - ระบบพนักงาน / ค่าแรง / เงินเบิก
- เพิ่มพนักงานและประเภทพนักงาน
- เพิ่มค่าแรงแบบ Dropdown 360/400/420/500/550 และแก้ไขได้
- เพิ่มเข้างาน/ออกงานพร้อมรูปและ GPS
- 07:31 เป็นต้นไปถือว่าสาย
- หัวหน้าช่างสรุปจำนวนแรง 1 / 0.75 / 0.5 / 0 ตามสภาพหน้างาน
- เพิ่มเงินเบิกและกันเบิกเกิน 1,000 ต่อรอบ
- เพิ่มรอบจ่าย 1-15 และ 16-สิ้นเดือน
- เพิ่มปฏิทินวันหยุด/เงินเบิก/รอบจ่าย
