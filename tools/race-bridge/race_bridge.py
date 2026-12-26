#!/usr/bin/env python3
"""
race_bridge: ส่งการอ่านการ์ดจากวง LAN ของสนามขึ้นเว็บ Hybrid Race

    เครื่องอ่าน ESP32 --MQTT--> broker --> race_bridge --HTTPS ผ่าน SIM--> hybridssw.srisawan.com

- ฟัง hyb/reader/+/hit และ hyb/reader/+/hb จาก broker ในวง LAN
- เขียนทุก hit ลงคิวในไฟล์ SQLite ก่อนตอบรับ broker เน็ตหลุดหรือเครื่องดับ ข้อมูลไม่หาย
- ส่งขึ้นเว็บเป็นชุดทุก 1 วินาที ลบออกจากคิวเมื่อเว็บตอบ 200 เท่านั้น ส่งซ้ำได้ เว็บกันซ้ำด้วย r + boot + seq
- ส่งสถานะเครื่องอ่านทุก 30 วินาที และดึงทะเบียนการ์ดมาเก็บเป็น tags.json ทุก 15 วินาที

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
import socket
import sqlite3
import struct
import threading
import time
import urllib.error
import urllib.request
from datetime import datetime
from pathlib import Path

VERSION = "race-bridge 1.1"
BATCH = 300
SEND_EVERY = 1.0
HEARTBEAT_EVERY = 30.0
TAGS_EVERY = 15.0  # การ์ดใช้วน เจ้าของเปลี่ยนได้ตลอดวัน
READER_STALE = 45.0
MAX_BACKOFF = 30.0

log = logging.getLogger("race-bridge")


class Queue:
    """คิวในไฟล์ SQLite ใช้ได้จากหลายเธรด"""

    def __init__(self, path: str) -> None:
        self.lock = threading.Lock()
        self.db = sqlite3.connect(path, check_same_thread=False)
        self.db.execute("PRAGMA journal_mode=WAL")
        self.db.execute("PRAGMA synchronous=FULL")
        self.db.execute("CREATE TABLE IF NOT EXISTS hits (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL)")
        self.db.execute("CREATE TABLE IF NOT EXISTS rejected (id INTEGER PRIMARY KEY, body TEXT NOT NULL, reason TEXT NOT NULL, at REAL NOT NULL)")
        self.db.commit()

    def put(self, hit: dict) -> None:
        with self.lock, self.db:
            self.db.execute("INSERT INTO hits (body) VALUES (?)", (json.dumps(hit, separators=(",", ":")),))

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
    def __init__(self, url: str, token: str) -> None:
        self.url, self.token = url.rstrip("/"), token

    def call(self, method: str, path: str, body: dict | None = None, headers: dict | None = None) -> tuple[int, dict, dict]:
        """คืน (รหัส, JSON, headers) เชื่อมต่อไม่ได้หรือหมดเวลาโยน OSError"""
        request = urllib.request.Request(
            f"{self.url}/{path}",
            method=method,
            data=json.dumps(body, separators=(",", ":")).encode() if body is not None else None,
            headers={"Authorization": f"Bearer {self.token}", "Accept": "application/json", "Content-Type": "application/json", "User-Agent": VERSION, **(headers or {})},
        )
        try:
            with urllib.request.urlopen(request, timeout=15) as response:
                return response.status, json.loads(response.read() or b"{}"), dict(response.headers)
        except http.client.HTTPException as error:
            raise OSError(f"การตอบกลับขาดกลางทาง: {error!r}") from error
        except urllib.error.HTTPError as error:
            raw = error.read()
            try:
                data = json.loads(raw or b"{}")
            except ValueError:
                data = {}
            return error.code, data, dict(error.headers)


class Bridge:
    def __init__(self, config: configparser.ConfigParser, folder: Path) -> None:
        mqtt, web = config["mqtt"], config["web"]
        self.mqtt = Mqtt(mqtt.get("host", "127.0.0.1"), mqtt.getint("port", 1884), mqtt.get("client_id", "race-bridge"), mqtt.get("username", ""), mqtt.get("password", ""))
        token = os.environ.get("HRT_TOKEN") or web.get("token", "")
        if not token.startswith("hrt_"):
            raise SystemExit("ยังไม่ได้ใส่โทเคน (hrt_...) ใน bridge.ini สร้างได้ในหลังบ้าน หน้างานแข่ง แท็บระบบจับเวลา")
        self.web = Web(web.get("url", "https://hybridssw.srisawan.com/api/race-timing/v1"), token)
        self.queue = Queue(str(folder / "queue.sqlite"))
        self.tags_file = folder / "tags.json"
        self.readers: dict[str, float] = {}
        self.lock = threading.Lock()
        self.stop = threading.Event()
        self.backoff = 1.0

    # --- ขารับ: broker ในวง LAN ---

    def listen(self) -> None:
        while not self.stop.is_set():
            try:
                self.mqtt.connect(["hyb/reader/+/hit", "hyb/reader/+/hb"])
                log.info("ต่อ broker %s:%s แล้ว", self.mqtt.host, self.mqtt.port)
                pinged = time.monotonic()
                while not self.stop.is_set():
                    kind, body = self.mqtt.read(5)
                    if kind & 0xF0 == 0x30:
                        self.receive(kind, body)
                    if time.monotonic() - pinged > 15:
                        self.mqtt.send(0xC0)
                        pinged = time.monotonic()
            except (OSError, AssertionError, IndexError, struct.error) as error:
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
                    self.queue.put(hit)
                    # ใช้เวลาที่อ่านจริง ข้อความที่ค้างใน broker จึงไม่ทำให้เครื่องที่ดับไปแล้วดูออนไลน์
                    seen = min(seen, float(hit["t"]) / 1000)
                except (ValueError, TypeError, KeyError, AttributeError):
                    log.warning("hit ผิดรูปแบบจาก %s: %r", reader, payload[:120])
            with self.lock:
                self.readers[reader] = max(seen, self.readers.get(reader, 0))

        # ตอบรับหลังเขียนลงดิสก์แล้วเท่านั้น ถ้าเขียนไม่สำเร็จ broker จะส่งมาใหม่
        if packet_id:
            self.mqtt.send(0x40, packet_id)

    # --- ขาส่ง: เว็บ ผ่านอินเทอร์เน็ตของ SIM ---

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
                log.warning("ส่งไม่ได้: %s คิวค้าง %d รายการ ลองใหม่ใน %.0f วินาที", error, self.queue.size(), wait)
                continue

            if status == 200:
                self.backoff = 1.0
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

    def run(self) -> None:
        threads = [threading.Thread(target=job, daemon=True) for job in (self.listen, self.upload, self.status)]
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
        """ตรวจก่อนวันแข่ง: โทเคนถูก เวลาเครื่องตรง และต่อ broker ได้"""
        ok = True
        try:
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
            print(f"เว็บ      ต่อไม่ได้: {error}")
        try:
            # ใช้ชื่ออื่นและไม่จำ session จะได้ไม่เตะตัวที่กำลังทำงานอยู่
            self.mqtt.client_id += "-check"
            self.mqtt.connect([], clean=True)
            print(f"broker    ต่อ {self.mqtt.host}:{self.mqtt.port} ได้")
        except (OSError, IndexError) as error:
            ok = False
            print(f"broker    ต่อไม่ได้: {error}")
        finally:
            self.mqtt.close()
        print(f"คิว        ค้างส่ง {self.queue.size()} รายการ")
        return ok


def main() -> None:
    parser = argparse.ArgumentParser(description="ส่งการอ่านการ์ดจากวง LAN ของสนามขึ้นเว็บ Hybrid Race")
    parser.add_argument("--config", default=str(Path(__file__).with_name("bridge.ini")))
    parser.add_argument("--check", action="store_true", help="ตรวจการเชื่อมต่อแล้วจบ")
    args = parser.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")

    config = configparser.ConfigParser(interpolation=None)
    if not config.read(args.config, encoding="utf-8"):
        raise SystemExit(f"ไม่พบ {args.config} คัดลอกจาก bridge.example.ini แล้วใส่โทเคน")
    for section in ("mqtt", "web"):
        if section not in config:
            config[section] = {}

    bridge = Bridge(config, Path(args.config).resolve().parent)
    if args.check:
        raise SystemExit(0 if bridge.check() else 1)
    bridge.run()


if __name__ == "__main__":
    main()
