#!/bin/zsh
# ดับเบิลคลิกเพื่อเปิดตัวส่งข้อมูลแข่งบน Mac  ปิดด้วย Control+C
cd "${0:A:h}" || exit 1

if [[ ! -f bridge.ini ]]; then
  cp bridge.example.ini bridge.ini
  echo "สร้าง bridge.ini ให้แล้ว ใส่โทเคนในบรรทัด token แล้วเปิดไฟล์นี้อีกครั้ง"
  open -e bridge.ini
  exit 1
fi

if [[ -z "$HRT_TOKEN" ]] && ! grep -qE '^[[:space:]]*token[[:space:]]*=[[:space:]]*hrt_' bridge.ini; then
  echo "ยังไม่ได้ใส่โทเคน สร้างในหลังบ้าน > งานแข่ง > แท็บระบบจับเวลา แล้ววางในบรรทัด token ของ bridge.ini"
  open -e bridge.ini
  exit 1
fi

# Python ของระบบใช้ใบรับรอง HTTPS ของ Mac ได้เลย ตัวที่ลงเองบางตัวไม่มี
PY=/usr/bin/python3
"$PY" --version >/dev/null 2>&1 || PY=$(command -v python3)

"$PY" race_bridge.py --check
echo
echo "กำลังทำงาน เปิดหน้าต่างนี้ไว้ตลอดการแข่ง (Mac จะไม่หลับเองระหว่างนี้ แต่ห้ามพับจอ)"

# โปรแกรมหยุดเองให้เปิดใหม่ ผู้ใช้กด Control+C ให้จบ
trap 'exit 0' INT
while true; do
  caffeinate -ims "$PY" race_bridge.py
  [[ $? -eq 3 ]] && exit 1
  echo "โปรแกรมหยุด เปิดใหม่ใน 5 วินาที (Control+C เพื่อเลิก)"
  sleep 5
done
