#!/usr/bin/env python3
"""คัดสไตล์จอผลสดและโต๊ะลงทะเบียนจาก resources/css/app.css มาไว้ใน web/site.css หน้าในสนามจึงหน้าตาเดียวกับเว็บ
แก้ app.css แล้วรันไฟล์นี้อีกครั้ง (--check = แค่ตรวจว่าตรงกัน)"""

import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
CSS = (HERE / "../../resources/css/app.css").resolve()
# (เริ่มที่, จบก่อนถึง)
PARTS = [
    (".monitor-page {", ".monitor-live {"),
    (".monitor-live-dot {", ".monitor-link {"),
    (".monitor-state {", "/* ตัวเลขหลักของหน้า"),
    ("/* จอในสนาม:", "/* ---------- แผนที่สนาม"),
]


def build() -> str:
    css = CSS.read_text(encoding="utf-8")
    found = ["/* สร้างจาก resources/css/app.css ด้วย site_css.py ห้ามแก้ที่นี่ */"]
    for start, end in PARTS:
        at = css.index(start)
        found.append(css[at : css.index(end, at)].strip())
    return "\n\n".join(found) + "\n"


if __name__ == "__main__":
    target = HERE / "web" / "site.css"
    if "--check" in sys.argv:
        raise SystemExit(0 if target.read_text(encoding="utf-8") == build() else "web/site.css ไม่ตรงกับ app.css รัน python3 tools/race-bridge/site_css.py")
    target.write_text(build(), encoding="utf-8")
