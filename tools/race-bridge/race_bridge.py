#!/usr/bin/env python3
"""
race_bridge: ส่งการอ่านการ์ดจากวง LAN ของสนามขึ้นเว็บ Hybrid Race

    เครื่องอ่าน ESP32 --MQTT--> เครื่องเก็บข้อมูล --> race_bridge --HTTPS--> hybridssw.srisawan.com

วางบนเครื่องเก็บข้อมูลเอง หรือบนเครื่องกลาง (เช่น Mac) ที่ต่อสาย LAN กับเครื่องนั้นและมีเน็ตอีกทางก็ได้

- ฟัง hyb/reader/+/hit, hyb/reader/+/hb และ hyb/gateway/hb จาก broker ในวง LAN
- ดึงรายการสแกนจาก API อ่านอย่างเดียวของเครื่องเก็บข้อมูล (พอร์ต 18081 หรือ 18080) ทุก 3 วินาที เก็บตกที่ broker ไม่ได้ส่งมา
- รายการเดียวกันที่มาทั้งสองทางนับครั้งเดียว ใช้ทางเดียวก็ได้ เว้น host หรือ url ว่างไว้
- เขียนทุก hit ลงคิวในไฟล์ SQLite ก่อนตอบรับ broker เน็ตหลุดหรือเครื่องดับ ข้อมูลไม่หาย
- ส่งขึ้นเว็บเป็นชุดทุก 1 วินาที ลบออกจากคิวเมื่อเว็บตอบ 200 เท่านั้น ส่งซ้ำได้ เว็บกันซ้ำด้วย r + boot + seq
- ส่งสถานะเครื่องอ่านทุก 30 วินาที และดึงทะเบียนการ์ดมาเก็บเป็น tags.json ทุก 15 วินาที
- โปรแกรมแข่งต่อฐานข้อมูลของตัวเองไม่ได้ (เกิดหลังเครื่องดับ) รีสตาร์ตให้เอง เมื่ออยู่เครื่องเดียวกัน (race_repair.py)
- ลงทะเบียนการ์ดในสนามได้ ซิงก์กับเว็บสองทาง (race_field.py) และเปิดจอผลสดในวง LAN ได้แม้เน็ตหลุด (race_web.py)

ใช้ Python 3.9 ขึ้นไป ไม่ต้องติดตั้งแพ็กเกจเพิ่ม ตั้งค่าใน bridge.ini (ดู bridge.example.ini)
ทุกการเชื่อมต่ออินเทอร์เน็ตเป็นขาออก ไม่ต้องเปิดพอร์ตใด ๆ ที่ router
"""

from __future__ import annotations

import argparse
import configparser
import http.client
import json
import logging
import os
import re
import socket
import sqlite3
import struct
import threading
import time
import urllib.parse
import urllib.request
import webbrowser
from datetime import datetime
from pathlib import Path
from typing import Any

from race_field import Field, point_label
from race_repair import DEFAULT, Repair
from race_web import RaceWeb

VERSION = "race-bridge 2.1"
BATCH = 300
SEND_EVERY = 1.0
HEARTBEAT_EVERY = 30.0
TAGS_EVERY = 15.0  # การ์ดใช้วน เจ้าของเปลี่ยนได้ตลอดวัน
READER_STALE = 45.0
MAX_BACKOFF = 30.0
CONNECT_TIMEOUT = 3.0  # ปกติเชื่อมต่อเสร็จใน 0.1 วินาที นานกว่านี้คือค้าง
CONNECT_TRIES = 4
REUSED_TIMEOUT = 5.0
REPLY_TIMEOUT = 15.0
PULL_EVERY = 3.0
READERS_EVERY = 10.0
PULL_MAX_AGE = 86400.0  # เว็บไม่รับเวลาที่เก่ากว่าหนึ่งวัน ข้อมูลทดสอบของวันก่อนจึงไม่ต้องส่ง

# ชื่อช่องของรายการสแกนในเครื่องเก็บข้อมูล -> ช่องของ hit ชื่อแรกคือชื่อที่เครื่องจริงใช้ (ตรวจ 28 ธ.ค. 2026)
FIELDS = {
    "r": ("readerId", "reader_id", "reader", "deviceId", "device_id", "r"),
    "b": ("minor", "b"),
    "t": ("detectedAt", "detected_at", "scannedAt", "scanned_at", "t"),
    "boot": ("bootId", "boot_id", "boot"),
    "seq": ("sequence", "seq"),
    "rssi": ("rssi",),
    "d": ("durationMs", "duration_ms", "d"),
}

ALREADY_RUNNING = 3  # รหัสจบโปรแกรม ให้ตัวเปิดรู้ว่าไม่ต้องลองใหม่

BROKEN = "โปรแกรมแข่งอ่านฐานข้อมูลของตัวเองไม่ได้"

log = logging.getLogger("race-bridge")


def hit_id(hit: dict) -> str:
    """กุญแจกันซ้ำ กติกาเดียวกับฝั่งเว็บ"""
    if hit.get("boot") is not None and hit.get("seq") is not None:
        return f"{hit.get('r')}:{hit['boot']}:{hit['seq']}"
    return f"{hit.get('r')}:{hit.get('b')}:{hit.get('t')}"


def epoch_ms(value: Any) -> int | None:
    """เวลาเป็นมิลลิวินาทีแบบ Unix รับตัวเลขหรือ ISO 8601 ที่บอกเขตเวลา เวลาที่ไม่บอกเขตไม่เดา"""
    if isinstance(value, bool) or value is None:
        return None
    try:
        number = float(value)
        return round(number if number > 1e11 else number * 1000)
    except (TypeError, ValueError):
        pass
    try:
        at = datetime.fromisoformat(re.sub(r"\.(\d+)", lambda m: "." + m[1][:6].ljust(6, "0"), str(value).strip().replace("Z", "+00:00")))
    except ValueError:
        return None
    return round(at.timestamp() * 1000) if at.tzinfo else None


def to_hit(row: Any) -> dict | None:
    """แปลงหนึ่งรายการจาก API ของเครื่องเก็บข้อมูลเป็น hit อ่านไม่ออกคืน None"""
    if not isinstance(row, dict):
        return None
    hit = {key: next((row[n] for n in names if row.get(n) is not None), None) for key, names in FIELDS.items()}
    hit["t"] = epoch_ms(hit["t"])
    if not hit["r"] or hit["b"] is None or hit["t"] is None:
        return None
    return {k: v for k, v in hit.items() if v is not None}


def windows_ready() -> None:
    """Windows: ไม่ให้เครื่องและจอหลับระหว่างทำงาน และปิด QuickEdit ที่ทำให้โปรแกรมค้างเมื่อเผลอคลิกในหน้าต่าง"""
    if os.name != "nt":
        return
    try:
        import ctypes

        kernel = ctypes.windll.kernel32
        kernel.SetThreadExecutionState(ctypes.c_uint32(0x80000000 | 0x1 | 0x2))
        kernel.GetStdHandle.restype = ctypes.c_void_p
        console, mode = ctypes.c_void_p(kernel.GetStdHandle(-10)), ctypes.c_uint32()
        if kernel.GetConsoleMode(console, ctypes.byref(mode)):
            kernel.SetConsoleMode(console, ctypes.c_uint32((mode.value | 0x80) & ~0x40))
    except (OSError, AttributeError) as error:
        log.warning("ตั้งค่าหน้าต่าง Windows ไม่ได้: %s ตั้งเครื่องไม่ให้หลับเอง", error)


class Queue:
    """คิวในไฟล์ SQLite ใช้ได้จากหลายเธรด"""

    def __init__(self, path: str) -> None:
        self.lock = threading.Lock()
        self.db = sqlite3.connect(path, check_same_thread=False)
        self.db.execute("PRAGMA journal_mode=WAL")
        self.db.execute("PRAGMA synchronous=FULL")
        self.db.execute("CREATE TABLE IF NOT EXISTS hits (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL)")
        self.db.execute("CREATE TABLE IF NOT EXISTS rejected (id INTEGER PRIMARY KEY, body TEXT NOT NULL, reason TEXT NOT NULL, at REAL NOT NULL)")
        self.db.execute("CREATE TABLE IF NOT EXISTS seen (id TEXT PRIMARY KEY) WITHOUT ROWID")
        self.db.commit()

    def put(self, *hits: dict) -> int:
        """เก็บเฉพาะรายการที่ยังไม่เคยเห็น คืนจำนวนที่เก็บใหม่"""
        new = 0
        with self.lock, self.db:
            for hit in hits:
                if self.db.execute("INSERT OR IGNORE INTO seen VALUES (?)", (hit_id(hit),)).rowcount:
                    self.db.execute("INSERT INTO hits (body) VALUES (?)", (json.dumps(hit, separators=(",", ":")),))
                    new += 1
        return new

    def take(self, limit: int) -> list[tuple[int, dict]]:
        with self.lock:
            rows = self.db.execute("SELECT id, body FROM hits ORDER BY id LIMIT ?", (limit,)).fetchall()
        return [(i, json.loads(body)) for i, body in rows]

    def done(self, sent: list[tuple[int, dict]], rejected: dict[int, str]) -> None:
        """ลบชุดที่ส่งแล้ว รายการที่เว็บปัดตกย้ายไปตาราง rejected ไว้ตรวจ"""
        with self.lock, self.db:
            for index, reason in rejected.items():
                if index < len(sent):
                    row, hit = sent[index]
                    self.db.execute("INSERT OR REPLACE INTO rejected VALUES (?, ?, ?, ?)", (row, json.dumps(hit), reason, time.time()))
            self.db.executemany("DELETE FROM hits WHERE id = ?", [(row,) for row, _ in sent])

    def size(self) -> int:
        with self.lock:
            return self.db.execute("SELECT COUNT(*) FROM hits").fetchone()[0]

    def waiting(self) -> set[str]:
        """รายการที่ยังไม่ขึ้นเว็บ"""
        return {hit_id(hit) for _, hit in self.take(5000)}


class Mqtt:
    """ตัวรับ MQTT 3.1.1 เท่าที่ต้องใช้: CONNECT แบบจำ session, SUBSCRIBE QoS 1, PUBACK หลังเก็บแล้ว, PING"""

    def __init__(self, host: str, port: int, client_id: str, username: str = "", password: str = "") -> None:
        self.host, self.port, self.client_id = host, port, client_id
        self.username, self.password = username, password
        self.sock: socket.socket | None = None
        self.buffer = b""

    @staticmethod
    def _text(value: str) -> bytes:
        raw = value.encode()
        return struct.pack("!H", len(raw)) + raw

    @staticmethod
    def _packet(kind: int, body: bytes) -> bytes:
        size, length = b"", len(body)
        while True:
            length, digit = divmod(length, 128)
            size += bytes([digit | (0x80 if length else 0)])
            if not length:
                return bytes([kind]) + size + body

    def connect(self, topics: list[str], keepalive: int = 30, clean: bool = False) -> None:
        self.close()
        self.buffer = b""
        self.sock = socket.create_connection((self.host, self.port), timeout=10)
        # clean session = 0: broker เก็บข้อความให้ระหว่างที่โปรแกรมนี้รีสตาร์ต
        flags = (0x80 if self.username else 0) | (0x40 if self.password else 0) | (0x02 if clean else 0)
        body = self._text("MQTT") + bytes([4, flags]) + struct.pack("!H", keepalive) + self._text(self.client_id)
        body += (self._text(self.username) if self.username else b"") + (self._text(self.password) if self.password else b"")
        self.sock.sendall(self._packet(0x10, body))
        kind, answer = self.read(10)
        if kind != 0x20 or answer[1] != 0:
            raise ConnectionError(f"broker ปฏิเสธการเชื่อมต่อ (รหัส {answer[1] if len(answer) > 1 else '?'})")
        if topics:
            self.sock.sendall(self._packet(0x82, struct.pack("!H", 1) + b"".join(self._text(t) + b"\x01" for t in topics)))

    def read(self, timeout: float) -> tuple[int, bytes]:
        """อ่านหนึ่งแพ็กเก็ต หมดเวลาแล้วยังไม่มีอะไรคืน (0, b'')"""
        deadline = time.monotonic() + timeout
        while True:
            packet = self._parse()
            if packet:
                return packet
            left = deadline - time.monotonic()
            if left <= 0:
                return 0, b""
            assert self.sock is not None
            self.sock.settimeout(left)
            try:
                chunk = self.sock.recv(65536)
            except (socket.timeout, TimeoutError):
                return 0, b""
            if not chunk:
                raise ConnectionError("broker ปิดการเชื่อมต่อ")
            self.buffer += chunk

    def _parse(self) -> tuple[int, bytes] | None:
        length, shift, pos = 0, 0, 1
        while True:
            if len(self.buffer) <= pos:
                return None
            digit = self.buffer[pos]
            length |= (digit & 0x7F) << shift
            pos, shift = pos + 1, shift + 7
            if not digit & 0x80:
                break
            if shift > 21:
                raise ConnectionError("แพ็กเก็ต MQTT ผิดรูปแบบ")
        if len(self.buffer) < pos + length:
            return None
        packet = self.buffer[0], self.buffer[pos : pos + length]
        self.buffer = self.buffer[pos + length :]
        return packet

    def send(self, kind: int, body: bytes = b"") -> None:
        assert self.sock is not None
        self.sock.settimeout(10)
        self.sock.sendall(self._packet(kind, body))

    def close(self) -> None:
        if self.sock:
            try:
                self.sock.close()
            finally:
                self.sock = None


class Web:
    """
    เว็บจริงผ่านอินเทอร์เน็ต ใช้การเชื่อมต่อเดิมซ้ำ เพราะ Wi-Fi บางที่ค้างตอนเริ่มเชื่อมต่อใหม่เป็นพัก ๆ
    ค้างหรือหลุดแล้วต่อใหม่ทันที ส่งซ้ำได้ เว็บกันซ้ำด้วย id ของ hit
    """

    def __init__(self, url: str, token: str) -> None:
        self.url, self.token = url.rstrip("/"), token
        parts = urllib.parse.urlsplit(self.url)
        self.secure, self.host, self.port, self.base = parts.scheme != "http", parts.hostname or "", parts.port, parts.path
        self.idle: list[http.client.HTTPConnection] = []
        self.lock = threading.Lock()

    def connect(self) -> http.client.HTTPConnection:
        kind = http.client.HTTPSConnection if self.secure else http.client.HTTPConnection
        for left in range(CONNECT_TRIES - 1, -1, -1):
            connection = kind(self.host, self.port, timeout=CONNECT_TIMEOUT)
            try:
                connection.connect()
                connection.sock.settimeout(REPLY_TIMEOUT)
                return connection
            except OSError as error:
                connection.close()
                if not left or not isinstance(error, socket.timeout):  # ไม่มีเน็ตเลย ให้คิวรอตามปกติ
                    raise
        raise AssertionError

    def call(self, method: str, path: str, body: dict | None = None, headers: dict | None = None) -> tuple[int, dict, dict]:
        """คืน (รหัส, JSON, headers) เชื่อมต่อไม่ได้หรือหมดเวลาโยน OSError"""
        data = json.dumps(body, separators=(",", ":")).encode() if body is not None else None
        headers = {"Authorization": f"Bearer {self.token}", "Accept": "application/json", "Content-Type": "application/json", "User-Agent": VERSION, **(headers or {})}
        while True:
            with self.lock:
                connection = self.idle.pop() if self.idle else None
            reused = connection is not None
            connection = connection or self.connect()
            try:
                if reused:
                    connection.sock.settimeout(REUSED_TIMEOUT)
                connection.request(method, f"{self.base}/{path}", data, headers)
                response = connection.getresponse()
                raw = response.read()
            except (OSError, http.client.HTTPException) as error:
                connection.close()
                if reused:  # เว็บปิดการเชื่อมต่อเก่าไปแล้ว ลองเส้นถัดไปหรือเปิดใหม่
                    continue
                raise error if isinstance(error, OSError) else OSError(f"การตอบกลับขาดกลางทาง: {error!r}") from error
            if response.will_close:
                connection.close()
            else:
                with self.lock:
                    self.idle.append(connection)
            try:
                return response.status, json.loads(raw or b"{}"), dict(response.headers)
            except ValueError:
                if response.status == 200:
                    raise
                return response.status, {}, dict(response.headers)


class Source:
    """API อ่านอย่างเดียวของเครื่องเก็บข้อมูลในวง LAN"""

    def __init__(self, url: str, group: str) -> None:
        self.url, self.group = url.rstrip("/"), group
        self.http = urllib.request.build_opener(urllib.request.ProxyHandler({}))  # อยู่ในวง LAN ไม่ผ่าน proxy ของเครื่อง

    def get(self, path: str) -> Any:
        """โยน OSError เมื่อต่อไม่ได้ และ ValueError เมื่อคำตอบไม่ใช่ JSON"""
        try:
            with self.http.open(f"{self.url}{path}", timeout=5) as response:
                return json.loads(response.read())
        except http.client.HTTPException as error:
            raise OSError(f"การตอบกลับขาดกลางทาง: {error!r}") from error

    def readers(self) -> dict[str, float]:
        """เครื่องอ่านทุกตัวที่เคยออนไลน์ และเวลาที่เห็นล่าสุด (วินาทีแบบ Unix)"""
        data = self.get("/api/readers/status")
        boards = data.get("boards") if isinstance(data, dict) else None
        seen = {str(b["readerId"]): epoch_ms(b.get("lastSeenAt")) for b in boards or [] if isinstance(b, dict) and b.get("readerId")}
        return {reader: at / 1000 for reader, at in seen.items() if at}

    def rows(self) -> list:
        """รายการสแกนล่าสุด ValueError เมื่อคำตอบไม่ใช่แบบที่รู้จัก"""
        data = self.get("/api/laps/dashboard")
        if isinstance(data, dict) and self.group not in data and isinstance(data.get("data"), dict):
            data = data["data"]
        rows = data.get(self.group) if isinstance(data, dict) else None
        if not isinstance(rows, list):
            raise ValueError(f"ไม่พบกลุ่ม {self.group} มีแต่ {', '.join(data) if isinstance(data, dict) else type(data).__name__}")
        return rows


class Bridge:
    def __init__(self, config: configparser.ConfigParser, folder: Path) -> None:
        mqtt, web, api, lan = config["mqtt"], config["web"], config["api"], config["lan"]
        self.mqtt = Mqtt(mqtt.get("host", "127.0.0.1"), mqtt.getint("port", 1884), mqtt.get("client_id", "race-bridge"), mqtt.get("username", ""), mqtt.get("password", ""))
        self.source = Source(api["url"], api.get("group", "") or "logs") if api.get("url", "").strip() else None
        if not self.mqtt.host and not self.source:
            raise SystemExit("ยังไม่ได้บอกว่าจะรับข้อมูลจากไหน ใส่ host ใน [mqtt] หรือ url ใน [api] ของ bridge.ini")
        # สั่ง Docker ได้เฉพาะเครื่องตัวเอง โปรแกรมแข่งอยู่เครื่องอื่นจึงไม่ทำอะไร
        here = self.source and urllib.parse.urlsplit(self.source.url).hostname in ("127.0.0.1", "localhost")
        self.repair = Repair(api.get("repair", DEFAULT) if here else "")
        token = os.environ.get("HRT_TOKEN") or web.get("token", "")
        self.web = Web(web.get("url", "https://hybridssw.srisawan.com/api/race-timing/v1"), token)
        self.queue = Queue(str(folder / "queue.sqlite"))
        self.tags_file = folder / "tags.json"
        self.field = Field(folder, self.web)
        self.lan = (lan.get("listen", "0.0.0.0"), lan.getint("port", 8090), lan.get("pin", "").strip()) if lan.getboolean("enabled", True) else None
        self.links = {"mqtt": "ยังไม่ได้ต่อ", "source": "ยังไม่ได้ต่อ", "upload": ""}
        self.readers: dict[str, float] = {}
        self.boots: dict[str, str] = {}  # รหัสการเปิดเครื่องของตัวอ่าน -> เลขเครื่องอ่าน
        self.lock = threading.Lock()
        self.stop = threading.Event()
        self.backoff = 1.0

    # --- ขารับ: broker ในวง LAN ---

    def listen(self) -> None:
        while not self.stop.is_set():
            try:
                self.mqtt.connect(["hyb/reader/+/hit", "hyb/reader/+/hb", "hyb/gateway/hb"])
                log.info("ต่อ broker %s:%s แล้ว", self.mqtt.host, self.mqtt.port)
                self.links["mqtt"] = ""
                pinged = time.monotonic()
                while not self.stop.is_set():
                    kind, body = self.mqtt.read(5)
                    if kind & 0xF0 == 0x30:
                        self.receive(kind, body)
                    if time.monotonic() - pinged > 15:
                        self.mqtt.send(0xC0)
                        pinged = time.monotonic()
            except (OSError, AssertionError, IndexError, struct.error) as error:
                self.links["mqtt"] = str(error)
                log.warning("broker: %s ลองใหม่ใน 2 วินาที", error)
                self.stop.wait(2)
        self.mqtt.close()

    def receive(self, kind: int, body: bytes) -> None:
        size = struct.unpack("!H", body[:2])[0]
        topic, rest = body[2 : 2 + size].decode(errors="replace"), body[2 + size :]
        packet_id, payload = (rest[:2], rest[2:]) if kind & 0x06 else (b"", rest)
        parts = topic.split("/")

        if len(parts) == 4:
            reader, what, seen = parts[2], parts[3], time.time()
            if what == "hit":
                try:
                    hit = json.loads(payload)
                    hit.setdefault("r", reader)
                    self.take_in([hit])
                    # ใช้เวลาที่อ่านจริง ข้อความที่ค้างใน broker จึงไม่ทำให้เครื่องที่ดับไปแล้วดูออนไลน์
                    seen = min(seen, float(hit["t"]) / 1000)
                    if hit.get("boot") is not None:
                        self.boots[str(hit["boot"])] = str(hit["r"])
                except (ValueError, TypeError, KeyError, AttributeError):
                    log.warning("hit ผิดรูปแบบจาก %s: %r", reader, payload[:120])
            with self.lock:
                self.readers[reader] = max(seen, self.readers.get(reader, 0))

        elif topic == "hyb/gateway/hb" and not kind & 0x01:
            self.alive(payload)

        # ตอบรับหลังเขียนลงดิสก์แล้วเท่านั้น ถ้าเขียนไม่สำเร็จ broker จะส่งมาใหม่
        if packet_id:
            self.mqtt.send(0x40, packet_id)

    def alive(self, payload: bytes) -> None:
        """สัญญาณชีพของชุดเครื่องอ่าน ไม่บอกเลขเครื่อง จับคู่ด้วยรหัสการเปิดเครื่องที่เห็นใน hit จึงรู้ว่ายังทำงานแม้ไม่มีใครแตะการ์ด"""
        try:
            scanner = json.loads(payload).get("scanner") or {}
            reader = self.boots.get(str(scanner.get("boot"))) if scanner.get("fresh") else None
        except (ValueError, AttributeError):
            return
        if reader:
            self.saw({reader: time.time()})

    def take_in(self, hits: list[dict]) -> int:
        """ลงคิวส่งเว็บก่อนเสมอ แล้วจึงให้จอในสนาม"""
        new = self.queue.put(*hits)
        self.field.add_hits([(hit_id(hit), hit) for hit in hits])
        return new

    # --- ขารับ: ดึงจาก API ของเครื่องเก็บข้อมูล ---

    def pull(self) -> None:
        assert self.source is not None
        state = None
        next_look = 0.0
        while not self.stop.is_set():
            try:
                note, new = self.pull_once()
                self.repair.good()
                if new:
                    log.info("ดึงจากเครื่องเก็บข้อมูลได้รายการใหม่ %d", new)
            except (OSError, ValueError) as error:
                note = f"เครื่องเก็บข้อมูล {self.source.url}: {error}"
                if getattr(error, "code", None) == 503:
                    self.links["source"] = note = f"{BROKEN} {self.repair.bad(self.repairing)}"
            self.links["source"] = note
            # บอกเฉพาะตอนที่เปลี่ยน ไม่อย่างนั้นข้อความเดิมจะขึ้นทุก 3 วินาที
            if note != state:
                log.warning("%s", note) if note else log.info("ดึงจาก %s ได้แล้ว", self.source.url)
                state = note
            if time.monotonic() >= next_look:
                next_look = time.monotonic() + READERS_EVERY
                try:
                    self.saw(self.source.readers())
                except (OSError, ValueError) as error:
                    log.debug("อ่านสถานะเครื่องอ่านไม่ได้: %s", error)
            self.stop.wait(PULL_EVERY)

    def repairing(self, text: str) -> None:
        self.links["source"] = f"{BROKEN} {text}"

    def saw(self, readers: dict[str, float]) -> None:
        with self.lock:
            for reader, at in readers.items():
                self.readers[reader] = max(min(time.time(), at), self.readers.get(reader, 0))

    def pull_once(self) -> tuple[str, int]:
        assert self.source is not None
        rows = self.source.rows()
        hits = [to_hit(row) for row in rows]
        fresh = [h for h in hits if h and h["t"] / 1000 > time.time() - PULL_MAX_AGE]
        new = self.take_in(sorted(fresh, key=lambda h: h["t"]))
        for h in fresh:
            self.saw({str(h["r"]): h["t"] / 1000})
        bad = [row for row, h in zip(rows, hits) if h is None]
        if bad:
            shape = ", ".join(bad[0]) if isinstance(bad[0], dict) else repr(bad[0])[:80]
            return f"อ่านรายการสแกนไม่ออก {len(bad)} จาก {len(rows)} ช่องที่มี: {shape}", new
        return "", new

    # --- ขาส่ง: เว็บ ผ่านอินเทอร์เน็ต ---

    def upload(self) -> None:
        wait = SEND_EVERY
        while not self.stop.wait(wait):
            wait = SEND_EVERY
            batch = self.queue.take(BATCH)
            if not batch:
                continue
            try:
                status, data, headers = self.web.call("POST", "hits", {"hits": [hit for _, hit in batch]})
            except (OSError, ValueError) as error:
                self.backoff = min(MAX_BACKOFF, self.backoff * 2)
                wait = self.backoff
                self.links["upload"] = str(error)
                log.warning("ส่งไม่ได้: %s คิวค้าง %d รายการ ลองใหม่ใน %.0f วินาที", error, self.queue.size(), wait)
                continue

            if status == 200:
                self.backoff = 1.0
                self.links["upload"] = ""
                rejected = {r["index"]: r["reason"] for r in data.get("rejected", [])}
                self.queue.done(batch, rejected)
                log.info("ส่ง %d รายการ รับ %s ซ้ำ %s ปัดตก %d ค้าง %d", len(batch), data.get("accepted"), data.get("duplicates"), len(rejected), self.queue.size())
                for key, text in (("unmatched_minors", "การ์ดยังไม่ลงทะเบียน"), ("unmapped_readers", "เครื่องอ่านยังไม่จับคู่สถานี")):
                    if data.get(key):
                        log.warning("%s: %s", text, ", ".join(map(str, data[key][:10])))
                if len(batch) == BATCH:
                    wait = 0.05  # ยังมีคิวค้าง ไล่ส่งต่อทันที
            elif status == 429:
                wait = float(headers.get("Retry-After") or headers.get("retry-after") or 5)
            elif status == 422 and len(batch) > 0:
                log.error("เว็บบอกว่ารูปแบบข้อมูลผิด: %s ย้ายชุดนี้ไปตาราง rejected", data.get("message"))
                self.queue.done(batch, {i: "http_422" for i in range(len(batch))})
            else:
                wait = MAX_BACKOFF
                self.links["upload"] = f"เว็บตอบ {status}"
                log.error("เว็บตอบ %s %s เก็บคิวไว้ (%d รายการ)%s", status, data.get("code", ""), self.queue.size(), " ตรวจโทเคนใน bridge.ini" if status == 401 else "")

    def status(self) -> None:
        next_beat = next_tags = 0.0
        etag = ""
        while not self.stop.wait(0.5):
            now = time.monotonic()
            try:
                if now >= next_beat:
                    next_beat = now + HEARTBEAT_EVERY
                    self.beat()
                if now >= next_tags:
                    next_tags = now + TAGS_EVERY
                    etag = self.pull_tags(etag)
            except (OSError, ValueError) as error:
                log.debug("ส่งสถานะไม่ได้: %s", error)

    def beat(self) -> None:
        with self.lock:
            seen = dict(self.readers)
        readers = [
            {"id": r, "online": time.time() - at < READER_STALE, "last_seen_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(at))}
            for r, at in sorted(seen.items())
        ]
        body = {"queue_size": self.queue.size(), "software": VERSION, "readers": readers}
        self.web.call("POST", "heartbeat", body)

    def pull_tags(self, etag: str) -> str:
        """ทะเบียน Minor ชื่อ BIB และประวัติการถือการ์ดจากเว็บ เก็บเป็นไฟล์ให้ระบบในวง LAN อ่าน เน็ตหลุดก็ใช้ชุดล่าสุดได้"""
        status, data, headers = self.web.call("GET", "tags", headers={"If-None-Match": etag} if etag else {})
        if status != 200:
            return etag
        temp = self.tags_file.with_suffix(".tmp")
        temp.write_text(json.dumps(data, ensure_ascii=False, indent=1), encoding="utf-8")
        temp.replace(self.tags_file)
        log.info("ทะเบียนการ์ดใหม่ %s ใบ -> %s", data.get("count"), self.tags_file.name)
        return headers.get("ETag") or headers.get("Etag") or headers.get("etag") or ""

    def only_one(self) -> None:
        """เปิดสองหน้าต่างจะแย่ง broker กันจนหลุดสลับไปมา ตัวที่สองจึงไม่ทำงาน"""
        self.lock_file = open(self.tags_file.with_name("bridge.lock"), "a+")
        try:
            try:
                import fcntl

                fcntl.flock(self.lock_file, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except ImportError:  # Windows
                import msvcrt

                self.lock_file.seek(0)
                msvcrt.locking(self.lock_file.fileno(), msvcrt.LK_NBLCK, 1)
        except OSError:
            print("ตัวส่งเปิดอยู่แล้วในอีกหน้าต่าง ใช้หน้าต่างนั้นต่อได้เลย")
            raise SystemExit(ALREADY_RUNNING)

    # --- หน้าเว็บในวง LAN ---

    def system(self) -> dict:
        """หน้าตรวจระบบ"""
        with self.lock:
            readers = dict(self.readers)
        view = self.field.view()
        points = view[0]["race"]["readers"] if view else {}
        fixed = f"  รีสตาร์ตโปรแกรมแข่งให้ล่าสุด {time.strftime('%H:%M', time.localtime(self.repair.last))} น." if self.repair.last else ""
        return {
            "version": VERSION, "now_ms": int(time.time() * 1000),
            "race": view[0]["race"]["title"] if view else None,
            "links": [
                {"name": "ข้อความสดจากเครื่องอ่าน", "detail": f"MQTT {self.mqtt.host}:{self.mqtt.port}", "used": bool(self.mqtt.host), "error": self.links["mqtt"]},
                {"name": "ข้อมูลในเครื่องเก็บข้อมูล", "detail": self.source.url + fixed if self.source else "", "used": bool(self.source), "error": self.links["source"]},
                {"name": "ส่งเวลาขึ้นเว็บ", "detail": f"ค้างส่ง {self.queue.size()} รายการ", "used": True, "error": self.links["upload"]},
                {"name": "ซิงก์ทะเบียนการ์ดกับเว็บ", "detail": f"ค้างส่ง {len(self.field.ops('pending'))} รายการ", "used": True, "error": self.field.web_error},
            ],
            "readers": [{
                "code": code, "point": point_label(view[1], points[code]) if points.get(code) else None,
                # สถานะเครื่องอ่านที่ไม่มีใครแตะการ์ดมาจากโปรแกรมแข่ง ถามไม่ได้ = ยังไม่ทราบ ไม่ใช่เสีย
                "online": True if time.time() - readers.get(code, 0) < READER_STALE else None if self.source and self.links["source"] else False,
                "seen_ms": int(readers[code] * 1000) if code in readers else None,
            } for code in sorted(set(readers) | set(points))],
            "reads": self.field.recent(self.queue.waiting()),
        }

    def serve(self) -> RaceWeb | None:
        if not self.lan:
            return None
        try:
            site = RaceWeb(*self.lan, self.field, self.system)
        except OSError as error:
            # จอในสนามเปิดไม่ได้ก็ยังต้องส่งเวลาขึ้นเว็บต่อ
            log.error("เปิดหน้าเว็บในวง LAN ที่พอร์ต %s ไม่ได้: %s เปลี่ยน port ใน [lan] ของ bridge.ini", self.lan[1], error)
            return None
        threading.Thread(target=site.serve_forever, daemon=True).start()
        print("\nหน้าเว็บในสนาม เปิดจากเครื่องไหนในวง LAN ก็ได้")
        for address in site.addresses():
            print(f"  จอผลสด         {address}/\n  ลงทะเบียนการ์ด   {address}/desk\n  ตรวจระบบ       {address}/status")
        print(f"  PIN ลงทะเบียนการ์ด  {site.pin}\n", flush=True)
        return site

    def run(self, open_page: bool = False) -> None:
        if not self.web.token.startswith("hrt_"):
            raise SystemExit("ยังไม่ได้ใส่โทเคน (hrt_...) ใน bridge.ini สร้างได้ในหลังบ้าน หน้างานแข่ง แท็บระบบจับเวลา")
        self.only_one()
        windows_ready()
        site = self.serve()
        if site and open_page:
            webbrowser.open(f"http://127.0.0.1:{site.server_address[1]}/status")
        jobs = [self.upload, self.status, lambda: self.field.work(self.stop), lambda: self.field.work_photos(self.stop)] + ([self.listen] if self.mqtt.host else []) + ([self.pull] if self.source else [])
        threads = [threading.Thread(target=job, daemon=True) for job in jobs]
        for thread in threads:
            thread.start()
        try:
            while all(thread.is_alive() for thread in threads):
                time.sleep(0.5)
            raise SystemExit("งานย่อยหยุดทำงาน ปิดโปรแกรมให้ตัวดูแลเปิดใหม่")
        except KeyboardInterrupt:
            log.info("ปิดโปรแกรม คิวค้าง %d รายการ จะส่งต่อเมื่อเปิดใหม่", self.queue.size())
        finally:
            self.stop.set()

    def check(self) -> bool:
        """ตรวจก่อนวันแข่ง: โทเคนถูก เวลาเครื่องตรง และรับข้อมูลจากวง LAN ได้อย่างน้อยหนึ่งทาง"""
        ok = True
        try:
            if not self.web.token.startswith("hrt_"):
                raise ValueError("ยังไม่ได้ใส่โทเคนใน bridge.ini")
            before = time.time()
            status, data, _ = self.web.call("GET", "race")
            if status == 200:
                race = data["data"]
                offset = datetime.fromisoformat(race["server_time"]).timestamp() - (before + time.time()) / 2
                print(f"เว็บ      ใช้ได้ งาน {race['race']['title']}")
                print(f"นาฬิกา    ต่างจากเว็บ {offset:+.1f} วินาที" + ("" if abs(offset) < 2 else "  <-- ตั้งเวลาเครื่องใหม่ก่อนแข่ง"))
                unmapped = [r["id"] for r in race.get("readers", []) if not r["checkpoint"]]
                print(f"เครื่องอ่าน {len(race.get('readers', []))} ตัวในเว็บ" + (f" ยังไม่จับคู่: {', '.join(unmapped)}" if unmapped else ""))
                ok = abs(offset) < 2
            else:
                ok = False
                print(f"เว็บ      ตอบ {status} {data.get('message', '')}")
        except (OSError, ValueError, KeyError) as error:
            ok = False
            print(f"เว็บ      ยังใช้ไม่ได้: {error}")
        lan = [check() for wanted, check in ((self.mqtt.host, self.check_mqtt), (self.source, self.check_source)) if wanted]
        print(f"คิว        ค้างส่ง {self.queue.size()} รายการ")
        return ok and any(lan)

    def check_mqtt(self) -> bool:
        try:
            # ใช้ชื่ออื่นและไม่จำ session จะได้ไม่เตะตัวที่กำลังทำงานอยู่
            self.mqtt.client_id += "-check"
            self.mqtt.connect([], clean=True)
            print(f"broker    ต่อ {self.mqtt.host}:{self.mqtt.port} ได้")
            return True
        except (OSError, IndexError) as error:
            print(f"broker    ต่อ {self.mqtt.host}:{self.mqtt.port} ไม่ได้: {error}")
            return False
        finally:
            self.mqtt.close()

    def check_source(self) -> bool:
        """อ่านอย่างเดียว ไม่เก็บเข้าคิว"""
        assert self.source is not None
        try:
            rows = self.source.rows()
        except (OSError, ValueError) as error:
            print(f"API ดึง    {self.source.url} ใช้ไม่ได้: {error}")
            return False
        hits = [h for h in map(to_hit, rows) if h]
        print(f"API ดึง    {self.source.url} ได้ {len(rows)} รายการ อ่านออก {len(hits)}")
        if hits:
            last = max(hits, key=lambda h: h["t"])
            print(f"          ล่าสุด การ์ด {last['b']} ที่ {last['r']} เวลา {datetime.fromtimestamp(last['t'] / 1000):%d/%m/%Y %H:%M:%S}")
        elif rows:
            print(f"          ช่องที่มี: {', '.join(rows[0]) if isinstance(rows[0], dict) else rows[0]!r}")
        return bool(hits) or not rows


def main() -> None:
    parser = argparse.ArgumentParser(description="ส่งการอ่านการ์ดจากวง LAN ของสนามขึ้นเว็บ Hybrid Race")
    parser.add_argument("--config", default=str(Path(__file__).with_name("bridge.ini")))
    parser.add_argument("--check", action="store_true", help="ตรวจการเชื่อมต่อแล้วจบ")
    parser.add_argument("--open", action="store_true", help="เปิดหน้าตรวจระบบในเบราว์เซอร์เมื่อพร้อม")
    args = parser.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")

    config = configparser.ConfigParser(interpolation=None)
    if not config.read(args.config, encoding="utf-8-sig"):  # Notepad ของ Windows ใส่ BOM ให้
        raise SystemExit(f"ไม่พบ {args.config} คัดลอกจาก bridge.example.ini แล้วใส่โทเคน")
    for section in ("mqtt", "api", "web", "lan"):
        if section not in config:
            config[section] = {}

    bridge = Bridge(config, Path(args.config).resolve().parent)
    if args.check:
        raise SystemExit(0 if bridge.check() else 1)
    bridge.run(args.open)


if __name__ == "__main__":
    main()
