#!/usr/bin/env python3
"""จัดชุดสำหรับเครื่องเก็บข้อมูล (Windows): dist/race-bridge-windows.zip  ไม่มีโทเคนและข้อมูลของเครื่องนี้ติดไป"""

from __future__ import annotations

import zipfile
from pathlib import Path

HERE = Path(__file__).resolve().parent
FOLDER = "race-bridge"
FILES = ["race_bridge.py", "race_field.py", "race_board.py", "race_web.py", "race_repair.py", "start-windows.cmd", "open-port-windows.cmd"]
# โปรแกรมอยู่เครื่องเดียวกับ Race server จึงต่อที่เครื่องตัวเอง ชื่อใน broker ต่างจาก Mac เปิดพร้อมกันได้ตอนสลับเครื่อง
SETTINGS = {
    "\nhost = 192.168.50.203\n": "\nhost = 127.0.0.1\n",
    "\nurl = http://192.168.50.203:18081\n": "\nurl = http://127.0.0.1:18080\n",
    "\nclient_id = race-bridge\n": "\nclient_id = race-bridge-pc\n",
    "\nport = 8090\n": "\nport = 8095\n",  # 8090 ของเครื่องนั้นมี phpMyAdmin ใช้อยู่ ต้องตรงกับในไฟล์ .cmd ทั้งสอง
}
README = """ตัวส่งข้อมูลแข่ง Hybrid Race สำหรับเครื่อง Race server (Windows)

ครั้งแรก
1. แตกไฟล์ zip ไว้ที่ C:\\race-bridge (อย่าเปิดจากใน zip)
2. ดับเบิลคลิก start-windows.cmd ไฟล์เดียว โปรแกรมทำที่เหลือให้
   - ติดตั้ง Python ถ้ายังไม่มี (ใช้เวลาสองสามนาที)
   - Windows ถามสิทธิ์: กด Yes เพื่อให้เครื่องอื่นในวง LAN เปิดหน้าลงทะเบียนและจอผลสดได้
   - Notepad เปิดขึ้น: วางโทเคนหลังคำว่า token = แล้วกด Ctrl+S โปรแกรมไปต่อเอง
     สร้างโทเคนใบใหม่ให้เครื่องนี้ในหลังบ้าน > งานแข่ง > เปิดงาน > แท็บระบบจับเวลา
   - Windows ถามเรื่อง firewall อีกครั้ง: กดอนุญาต
3. หน้าตรวจระบบเปิดขึ้นเอง ทุกช่องต้องขึ้นว่าใช้ได้ และมี PIN ลงทะเบียนการ์ดอยู่ท้ายหน้า

ใช้งาน
- เปิดหน้าต่างสีดำไว้ตลอดการแข่ง ปิดหน้าต่าง = หยุดส่งข้อมูล ข้อมูลที่ค้างจะส่งต่อเมื่อเปิดใหม่
- เครื่องนี้เปิด      http://127.0.0.1:8095/
- Mac เปิด          http://10.1.13.90:8095/desk   ลงทะเบียนการ์ด
                    http://10.1.13.90:8095/       จอผลสด
- โปรแกรมแข่งอ่านฐานข้อมูลไม่ได้ (error 503 หลังเครื่องดับ) โปรแกรมนี้รีสตาร์ตให้เองใน 1-2 นาที ดูได้ที่หน้าตรวจระบบ
- เครื่องดับแล้วเปิดใหม่ ถ้าหน้าต่างไม่เปิดเองหลังล็อกอิน ให้ดับเบิลคลิก start-windows.cmd อีกครั้ง

ก่อนวันแข่ง
- เลื่อน Windows Update ออกไปหลังวันแข่ง และเสียบ UPS ถ้ามี
- ห้ามส่งต่อไฟล์ bridge.ini ให้ใคร ในไฟล์มีโทเคน
"""


def settings() -> str:
    """bridge.ini จากตัวอย่าง ใส่ที่อยู่ของเครื่องนี้ให้แล้ว เว้นโทเคนไว้"""
    text = (HERE / "bridge.example.ini").read_text(encoding="utf-8")
    for old, new in SETTINGS.items():
        assert text.count(old) == 1, old
        text = text.replace(old, new)
    assert text.count("\ntoken =\n") == 1
    return text


def for_notepad(text: str) -> str:
    """BOM และ CRLF ให้ Notepad ทุกรุ่นอ่านภาษาไทยถูก"""
    return "\ufeff" + text.replace("\n", "\r\n")


def main() -> None:
    target = HERE / "dist" / "race-bridge-windows.zip"
    target.parent.mkdir(exist_ok=True)
    with zipfile.ZipFile(target, "w", zipfile.ZIP_DEFLATED) as pack:
        for path in [HERE / name for name in FILES] + sorted((HERE / "web").iterdir()):
            pack.write(path, f"{FOLDER}/{path.relative_to(HERE).as_posix()}")
        pack.writestr(f"{FOLDER}/bridge.ini", for_notepad(settings()))
        pack.writestr(f"{FOLDER}/README.txt", for_notepad(README))
    print(f"{target}  {target.stat().st_size // 1024} KB")


if __name__ == "__main__":
    main()
