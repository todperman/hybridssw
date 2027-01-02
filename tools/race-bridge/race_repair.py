"""
race_repair: รีสตาร์ตโปรแกรมแข่งให้เอง เมื่อโปรแกรมนั้นอ่านฐานข้อมูลของตัวเองไม่ได้ (API ตอบ 503)

เกิดหลังเครื่องดับแล้วเปิดใหม่: ฐานข้อมูลกู้ตัวเองเสร็จแล้ว แต่โปรแกรมแข่งยังต่อไม่ติดจนกว่าจะรีสตาร์ตทั้งคู่
(28 ธ.ค. 2026 ค้างอยู่ 9 นาทีจนรีสตาร์ตด้วยมือ) ใช้เฉพาะเมื่อ race_bridge อยู่เครื่องเดียวกับโปรแกรมแข่ง

ทำแค่ docker restart ตามชื่อที่ตั้งไว้ ไม่ลบและไม่สร้างอะไร ระหว่างนั้นเวลาจากการ์ดยังเข้าทาง broker ตามปกติ
"""

from __future__ import annotations

import logging
import re
import subprocess
import time
from typing import Callable

DEFAULT = "hyrox-sim-postgres-1, hyrox-sim-backend-1"  # ฐานข้อมูลก่อน แล้วจึงโปรแกรมที่ใช้มัน
WAITS = (60.0, 180.0, 600.0)  # เสียต่อเนื่องนานเท่านี้จึงรีสตาร์ตครั้งที่ 1 2 3 แล้วหยุด ไม่วนรีสตาร์ตไม่รู้จบ
STARTING = 300.0  # ฐานข้อมูลที่ยังกู้ตัวเองไม่เสร็จ (เจอจริง 2 นาที) ให้เวลาก่อน รีสตาร์ตซ้ำจะยิ่งช้า
READY = 120.0
HEALTH = "{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}"

log = logging.getLogger("race-bridge")


def docker(*args: str) -> tuple[bool, str]:
    try:
        done = subprocess.run(["docker", *args], capture_output=True, text=True, encoding="utf-8", errors="replace", stdin=subprocess.DEVNULL, timeout=120)
    except (OSError, subprocess.TimeoutExpired) as error:
        return False, str(error)
    return done.returncode == 0, (done.stdout if done.returncode == 0 else done.stderr).strip()


class Repair:
    def __init__(self, names: str, run: Callable[..., tuple[bool, str]] = docker, clock: Callable[[], float] = time.monotonic, sleep: Callable[[float], None] = time.sleep) -> None:
        self.names = [name.strip() for name in names.split(",") if name.strip()]
        for name in self.names:
            if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.-]*", name):
                raise SystemExit(f"ชื่อ container ใน repair ของ bridge.ini ไม่ถูกต้อง: {name}")
        self.run, self.clock, self.sleep = run, clock, sleep
        self.last: float | None = None  # เวลานาฬิกาที่รีสตาร์ตให้ล่าสุด
        self.good()

    def good(self) -> None:
        """โปรแกรมแข่งตอบปกติ"""
        self.first: float | None = None
        self.due = 0.0
        self.tries = 0
        self.note = ""

    def bad(self, tell: Callable[[str], None]) -> str:
        """เรียกทุกครั้งที่ได้ 503 คืนข้อความบอกคนในสนามว่ากำลังทำอะไร ถึงเวลาแล้วจะรีสตาร์ตและรอจนเสร็จ"""
        now = self.clock()
        if not self.names:
            return "รีสตาร์ตโปรแกรมแข่งกับฐานข้อมูลของมัน"
        if self.first is None:
            self.first, self.due = now, now + WAITS[0]
            self.note = "กำลังรอดู ถ้าไม่หายใน 1 นาทีจะรีสตาร์ตให้เอง"
        if self.tries >= len(WAITS):
            return f"รีสตาร์ตให้แล้ว {self.tries} ครั้งยังไม่หาย ปิดแล้วเปิดเครื่องนี้ใหม่ หรือแจ้งผู้ดูแลโปรแกรมแข่ง"
        if now < self.due:
            return self.note

        states = [self.run("inspect", "-f", HEALTH, name) for name in self.names]
        broken = next((text for ok, text in states if not ok), None)
        if broken is not None:
            self.due, self.note = now + 30, f"รีสตาร์ตให้ไม่ได้ เปิด Docker Desktop บนเครื่องนี้ก่อน ({broken[:160]})"
        elif states[0][1] not in ("healthy", "running") and now - self.first < STARTING:
            self.due, self.note = now + 10, "ฐานข้อมูลกำลังเริ่มทำงาน รอสักครู่"
        else:
            tell("กำลังรีสตาร์ตให้ ใช้เวลาประมาณ 1 นาที")
            self.restart()
        return self.note

    def restart(self) -> None:
        self.tries += 1
        self.last = time.time()
        failed = ""
        for name in self.names:
            log.warning("รีสตาร์ต %s (ครั้งที่ %d) เพราะโปรแกรมแข่งอ่านฐานข้อมูลไม่ได้", name, self.tries)
            ok, text = self.run("restart", "-t", "20", name)
            if not ok:
                failed = f"รีสตาร์ต {name} ไม่สำเร็จ ({text[:160]})"
                log.error(failed)
                break
            until = self.clock() + READY
            while self.clock() < until and self.run("inspect", "-f", HEALTH, name) not in ((True, "healthy"), (True, "running")):
                self.sleep(2)
        if self.tries < len(WAITS):
            self.due = self.clock() + WAITS[self.tries]
        self.note = failed or "รีสตาร์ตให้แล้ว กำลังรอโปรแกรมแข่งกลับมา"
