# API ระบบจับเวลา (Race server → เว็บ Hybrid Race)

เอกสารสำหรับผู้พัฒนา Race server ที่อยู่ในวงแลนของสนาม (192.168.50.10)
Race server รับสัญญาณจากเครื่องอ่าน ESP32 ผ่าน MQTT แล้วใช้ API นี้เพื่อ

1. ดึงรายชื่อผู้แข่งตาม BIB ไปผูกกับการ์ด (การ์ด DX-CP101 ตั้ง **Minor = BIB** ทีมคู่ใช้ BIB เดียวกันทั้งสองใบ)
2. ส่งเวลาผ่านประตูระหว่างแข่ง ให้เว็บแสดงผลสด
3. ส่งผลทางการตอนจบ ซึ่งจะทับผลสดของใบนั้น
4. ส่งสถานะเครื่อง (heartbeat) ให้ทีมจัดงานเห็นในแดชบอร์ด

```
เครื่องอ่าน ESP32 ──MQTT──► Race server ──HTTPS (เน็ตสำรอง)──► hybridssw.srisawan.com/api/race-timing/v1
                               │  เก็บคิวไว้ในเครื่องก่อน (store-and-forward)
                               └─ จอในสนามบนวงแลน ใช้รูปจาก start-list ที่ดึงไว้ล่วงหน้า
```

## เริ่มต้น

- **โทเคน**: หลังบ้าน → งานแข่ง → เปิดงาน → แท็บ **ระบบจับเวลา** → **สร้างโทเคน**
  ระบบแสดงโทเคน (ขึ้นต้นด้วย `hrt_`) **ครั้งเดียว** คัดลอกไปตั้งใน Race server ทันที ทำหายให้สร้างใหม่แล้วกด **ยกเลิก** ใบเก่า
  โทเคนหนึ่งใบผูกกับงานเดียว ไม่ต้องใส่ชื่องานใน URL สร้างแยกได้หลายใบ เช่นเครื่องหลักกับเครื่องสำรอง
- **ที่อยู่**: `https://hybridssw.srisawan.com/api/race-timing/v1`
- **ทุกคำขอ** ส่ง `Authorization: Bearer <โทเคน>` และ `Accept: application/json` คำตอบเป็น JSON เสมอ
- ใช้แค่ `GET` กับ `POST` (IIS ของเซิร์ฟเวอร์ไม่รับ PUT/DELETE)
- จำกัด 600 คำขอต่อนาทีต่อโทเคน เกินได้ `429` ให้รอตาม `Retry-After` แล้วส่งต่อ

```bash
export HRT_TOKEN='hrt_...'
export HRT_URL='https://hybridssw.srisawan.com/api/race-timing/v1'
```

## เวลาและนาฬิกา

- เครื่องอ่านทุกตัวตั้งเวลาจาก NTP ของ Race server (192.168.50.10:123) และ Race server ตั้งเวลาจากอินเทอร์เน็ต
- ส่งเวลาเป็น ISO 8601 พร้อมเขตเวลาและมิลลิวินาที เช่น `2027-01-09T07:30:00.250+07:00` หรือ `2027-01-09T00:30:00.250Z`
- ทุกคำตอบมี `server_time` ไว้เทียบนาฬิกา ถ้าต่างเกิน 1 วินาทีให้ตรวจ NTP ของ Race server
- เวลาที่ห่างจากวันแข่งเกินช่วง (ก่อน 1 วัน หลัง 2 วัน) ถูกปัดตกเป็น `time_out_of_range`

## จุดจับเวลา (checkpoint)

| รหัส | ความหมาย |
|---|---|
| `START` | ประตูปล่อยตัว (START A/B) |
| `ST1-IN` … `ST8-IN` | เข้าสถานีที่ 1–8 (IN-A / IN-B) |
| `ST1-OUT` … `ST8-OUT` | ออกสถานีที่ 1–8 (OUT-A / OUT-B) |
| `FINISH` | เส้นชัย (FINISH A/B) |

- เลน A/B เป็นแค่เครื่องอ่าน ให้ใส่ในช่อง `reader` เช่น `ST3-IN-B` ส่วน `checkpoint` ใช้รหัสในตาราง
- รหัสอื่น (เช่นประตูเข้าออกโซน) ส่งได้ เว็บเก็บไว้ แต่ไม่ใช้นับความคืบหน้า รหัสต้องเป็นตัวพิมพ์ใหญ่ ตัวเลข `-` หรือ `_` ไม่เกิน 32 ตัว
- ลำดับสถานีจริงดูได้จาก `GET race`

**เว็บคำนวณผลสดอย่างไร** (Race server ไม่ต้องกรองให้)

- ออกตัว = `START` ครั้ง **สุดท้าย** ก่อนผ่านประตูถัดไป (ยืนรอในคอกปล่อยตัวเครื่องอ่านเห็นหลายครั้ง)
- ประตูอื่นใช้ครั้ง **แรก** หลังออกตัว (เลน A กับ B อ่านซ้ำกันไม่เป็นไร)
- วิ่ง n = `STn-IN` ลบ `ST(n-1)-OUT` (หรือ `START`) · สถานี n = `STn-OUT` ลบ `STn-IN` · ช่วงสุดท้าย = `FINISH` ลบ `ST8-OUT`
- อันดับนับในประเภทเดียวกัน: เข้าเส้นชัยเรียงตามเวลา ที่ยังวิ่งอยู่เรียงตามประตูล่าสุดที่ผ่าน

## GET /race

ข้อมูลงาน จุดจับเวลา ประเภท และเวลาเซิร์ฟเวอร์

```bash
curl -s "$HRT_URL/race" -H "Authorization: Bearer $HRT_TOKEN" -H 'Accept: application/json'
```

```json
{
  "data": {
    "race": { "slug": "hybrid-race-1", "title": "Srisawan Hybrid Race ครั้งที่ 1", "starts_at": "2027-01-09T07:30:00.000+07:00", "timezone": "Asia/Bangkok", "results_final": false },
    "checkpoints": [ { "code": "START", "kind": "start", "label": "ออกตัว", "station": null, "order": 0 }, { "code": "ST1-IN", "kind": "in", "label": "เข้า SkiErg", "station": "SkiErg", "order": 1 } ],
    "categories": [ { "id": 1, "name": "เดี่ยว ชาย", "team_size": 1, "gender_rule": "male", "youth": false } ],
    "server_time": "2027-01-09T06:00:00.120+07:00"
  }
}
```

## GET /start-list

ใบสมัครที่ **ชำระแล้ว** ทั้งหมด หนึ่งรายการต่อหนึ่ง BIB ไม่มีอีเมล เบอร์โทร หรือข้อมูลสุขภาพ

```bash
curl -s "$HRT_URL/start-list" -H "Authorization: Bearer $HRT_TOKEN" -H 'Accept: application/json' -D headers.txt
```

```json
{
  "data": [
    {
      "reference": "HR1-7K2Q", "bib": "12", "card_minor": 12,
      "category_id": 3, "category": "คู่ ผสม", "team_size": 2, "team_name": "ฟ้าใส",
      "display_name": "ฟ้าใส", "checked_in": true,
      "athletes": [
        { "position": 1, "first_name": "สมชาย", "last_name": "ใจดี", "nickname": "ชาย", "gender": "male", "birth_year": 1995,
          "photo_url": "https://hybridssw.srisawan.com/media/races/athletes/…jpg", "run_5k_minutes": 28 },
        { "position": 2, "first_name": "สมหญิง", "last_name": "รักดี", "nickname": null, "gender": "female", "birth_year": 1997,
          "photo_url": null, "run_5k_minutes": 32 }
      ]
    }
  ],
  "meta": { "count": 1, "missing_bib": 0, "generated_at": "2027-01-09T06:00:00.000+07:00" }
}
```

- `card_minor` = BIB เป็นตัวเลข (BIB ที่ไม่ใช่ตัวเลขได้ `null`) ตั้งค่านี้เป็น Minor ของการ์ดทุกใบในทีม
- `missing_bib` = ใบที่ชำระแล้วแต่ยังไม่มี BIB (ออก BIB ในหลังบ้าน หน้าใบสมัคร)
- `run_5k_minutes` = เวลาวิ่ง 5 กม. ปกติที่ผู้แข่งกรอกตอนสมัคร (นาที) ใช้จัดรอบปล่อยตัวได้ เด็กอาจเว้นว่าง
- ดาวน์โหลดรูปจาก `photo_url` เก็บไว้ใน Race server ก่อนวันแข่ง (จอในสนามอยู่บนวงแลนที่ไม่มีเน็ต)
- รองรับ ETag: ส่ง `If-None-Match: <ETag ครั้งก่อน>` ถ้ารายชื่อไม่เปลี่ยนได้ `304` ดึงซ้ำได้ทุก 1–5 นาที (มีคนเช็กอินหรือออก BIB เพิ่มระหว่างวัน)

## POST /passings

เวลาผ่านประตู ส่งเป็นชุด ครั้งละไม่เกิน 500 รายการ แนะนำทุก 1–2 วินาทีระหว่างแข่ง

```bash
curl -s -X POST "$HRT_URL/passings" -H "Authorization: Bearer $HRT_TOKEN" -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{
  "passings": [
    { "id": "rs1-000123", "bib": "12", "checkpoint": "ST3-IN", "at": "2027-01-09T07:52:10.250+07:00", "reader": "ST3-IN-B", "card": "minor-12", "rssi": -61 }
  ]
}'
```

| ช่อง | | |
|---|---|---|
| `id` | บังคับ | รหัสของการอ่านครั้งนั้น **ต้องไม่เปลี่ยน** เมื่อส่งซ้ำ ตัวอักษร ตัวเลข `. _ : -` ไม่เกิน 64 ตัว |
| `bib` | บังคับ | BIB (= Minor ของการ์ด) |
| `checkpoint` | บังคับ | รหัสจุดจับเวลา |
| `at` | บังคับ | เวลาที่ผ่านประตู ISO 8601 |
| `reader` `card` `rssi` | ไม่บังคับ | เครื่องอ่าน รหัสการ์ด ความแรงสัญญาณ (เก็บไว้ตรวจย้อนหลัง) |

```json
{ "accepted": 1, "duplicates": 0, "rejected": [], "unmatched_bibs": [], "server_time": "2027-01-09T07:52:11.002+07:00" }
```

- **ส่งซ้ำได้เสมอ** รายการที่ `id` ซ้ำนับเป็น `duplicates` ไม่ใช่ error ส่งคิวทั้งก้อนใหม่หลังเน็ตกลับมาได้เลย
- ลบออกจากคิวเมื่อได้ `200` เท่านั้น ถ้าได้ `5xx` หรือเชื่อมต่อไม่ได้ ให้รอแล้วส่งชุดเดิมใหม่ (เพิ่มเวลารอทีละเท่า สูงสุด 30 วินาที)
- รายการที่ผิดถูกปัดตก **ทีละรายการ** ที่เหลือเก็บตามปกติ เหตุผลใน `rejected[].reason`: `invalid_id` `invalid_bib` `invalid_checkpoint` `invalid_time` `time_out_of_range` รายการที่ถูกปัดตกส่งซ้ำก็ไม่ผ่าน ให้ลบออกจากคิวแล้วบันทึกไว้
- `unmatched_bibs` = BIB ที่ยังไม่ตรงกับใบที่ชำระแล้ว เว็บเก็บไว้ (ออก BIB ทีหลังก็ผูกให้เอง) และแสดงเตือนในแดชบอร์ด

## POST /results

ผลทางการที่ Race server คำนวณแล้ว ส่งทั้งงานหรือบางส่วนก็ได้ เขียนทับผลเดิมของ BIB นั้น ส่งซ้ำได้

```bash
curl -s -X POST "$HRT_URL/results" -H "Authorization: Bearer $HRT_TOKEN" -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{
  "final": true,
  "results": [
    { "bib": "12", "status": "finished", "total_ms": 3615250, "penalty_ms": 15000, "rank_category": 1,
      "splits": { "ST1-IN": 182000, "ST1-OUT": 401000, "FINISH": 3615250 } },
    { "bib": "31", "status": "dsq", "note": "ข้ามสถานี Sled Push" }
  ]
}'
```

- `status`: `finished` `dnf` `dsq` `dns` · `finished` ต้องมี `total_ms` (รวมเวลาปรับโทษแล้ว)
- `splits`: เวลาสะสมจากออกตัวถึงแต่ละจุด (มิลลิวินาที) คีย์เป็นรหัสจุดจับเวลา ไม่ส่ง = ใช้เวลาจากประตูของเว็บ
- `rank_category`: อันดับในประเภท (ไม่ส่ง = เว็บเรียงจากเวลาให้)
- `final`: `true` = หน้าผลเปลี่ยนเป็น **ผลทางการ** · `false` = กลับเป็นผลสด · ไม่ส่ง = คงเดิม
- ครั้งละไม่เกิน 1,000 รายการ คำตอบ: `{ "saved": 2, "unmatched_bibs": [], "final": true }`
- งานนี้ให้รางวัลตามรุ่นเท่านั้น ไม่แยกกลุ่มอายุ (`rank_age_group` ส่งได้แต่ไม่ใช้)

## POST /heartbeat

สถานะเครื่อง ส่งทุก 30 วินาที เกิน 90 วินาทีแดชบอร์ดขึ้นว่า **ขาดการติดต่อ**

```bash
curl -s -X POST "$HRT_URL/heartbeat" -H "Authorization: Bearer $HRT_TOKEN" -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{ "readers_online": 22, "readers_total": 24, "queue_size": 0, "last_read_at": "2027-01-09T07:52:10+07:00", "software": "race-server 1.0" }'
```

ทุกช่องไม่บังคับ: `readers_online` `readers_total` `queue_size` (รายการค้างส่ง) `last_read_at` `clock_offset_ms` `software` `note`

## รหัสตอบกลับ

| รหัส | ความหมาย | ทำอย่างไร |
|---|---|---|
| 200 | สำเร็จ | ลบรายการที่ส่งออกจากคิว |
| 304 | รายชื่อไม่เปลี่ยน (start-list) | ใช้รายชื่อเดิม |
| 401 `invalid_token` | โทเคนผิดหรือถูกยกเลิก | สร้างโทเคนใหม่ในหลังบ้าน **ไม่ต้อง** ส่งซ้ำวนไป |
| 422 | รูปแบบคำขอผิด (`errors` บอกช่อง) | แก้โปรแกรม ส่งชุดเดิมซ้ำจะได้ 422 อีก |
| 429 | ส่งถี่เกิน | รอตาม `Retry-After` |
| 5xx / เชื่อมต่อไม่ได้ | เซิร์ฟเวอร์หรือเน็ตมีปัญหา | เก็บคิวไว้ ส่งใหม่ภายหลัง |

## หน้าที่แสดงผล

- **ผลสดสาธารณะ** `https://hybridssw.srisawan.com/race/hybrid-race-1/live` รีเฟรชเองทุก 5 วินาที เลือกประเภท ค้นชื่อหรือ BIB แตะเพื่อดูเวลาแต่ละช่วง
- **จอในสนาม** เพิ่ม `?screen=1` ตัวใหญ่ วนประเภททุก 15 วินาที และรายการผ่านประตูล่าสุดพร้อมรูป (ต้องออกเน็ตได้ ถ้าจออยู่บนวงแลนอย่างเดียวให้ใช้หน้าจอของ Race server)
- **แดชบอร์ดทีมจัดงาน** `/race/hybrid-race-1/monitor` (ต้องล็อกอินหลังบ้าน) ส่วน **ระบบจับเวลา** บอกว่า Race server เชื่อมต่ออยู่ไหม เครื่องอ่านออนไลน์กี่ตัว ข้อมูลถึงเว็บช้ากี่วินาที BIB ที่ไม่ตรงใบสมัคร และคนอยู่ช่วงไหนของสนาม
