"""
race_web: หน้าเว็บในวง LAN ของสนาม เปิดจากเครื่องไหนในวงก็ได้ ไม่ต้องใช้อินเทอร์เน็ต

/        จอผลสด หน้าตาเดียวกับจอบนเว็บ อัปเดตทันทีที่เครื่องอ่านเห็นการ์ด
/desk    ลงทะเบียนและรับคืนการ์ด ต้องใส่ PIN
/status  ตรวจระบบ: เครื่องอ่าน การอ่านล่าสุด และการส่งขึ้นเว็บ

PIN ตั้งเองใน bridge.ini หรือปล่อยว่างให้โปรแกรมสร้างให้ ดูได้ในหน้าต่างของโปรแกรม
"""

from __future__ import annotations

import base64
import hashlib
import hmac
import http.server
import ipaddress
import json
import logging
import os
import re
import secrets
import socket
import threading
import time
from http.cookies import CookieError, SimpleCookie
from pathlib import Path
from typing import Any, Callable

from race_field import Field, image_type, new_pin

FILES = {
    "/": ("screen.html", "text/html; charset=utf-8"),
    "/desk": ("desk.html", "text/html; charset=utf-8"),
    "/status": ("status.html", "text/html; charset=utf-8"),
    "/live.js": ("live.js", "text/javascript; charset=utf-8"),
    "/screen.js": ("screen.js", "text/javascript; charset=utf-8"),
    "/desk.js": ("desk.js", "text/javascript; charset=utf-8"),
    "/status.js": ("status.js", "text/javascript; charset=utf-8"),
    "/base.css": ("base.css", "text/css; charset=utf-8"),
    "/site.css": ("site.css", "text/css; charset=utf-8"),
    "/brand-light.png": ("brand-light.png", "image/png"),
}
SESSION_HOURS = 16
TRIES, TRIES_WINDOW = 8, 300.0
BODY_MAX = 10_000

log = logging.getLogger("race-bridge")


class RaceWeb(http.server.ThreadingHTTPServer):
    daemon_threads = True
    allow_reuse_address = os.name != "nt"  # บน Windows ค่านี้ทำให้สองโปรแกรมเปิดพอร์ตเดียวกันได้โดยไม่เตือน

    def __init__(self, listen: str, port: int, pin: str, field: Field, system: Callable[[], dict]) -> None:
        self.field, self.system = field, system
        self.pin = pin or field.secret("pin", new_pin)
        # เปลี่ยน PIN แล้วทุกโต๊ะต้องเข้าใหม่
        self.key = hashlib.sha256(f"{field.secret('key', lambda: secrets.token_hex(32))}|{self.pin}".encode()).digest()
        self.tries: dict[str, list[float]] = {}
        self.guard = threading.Lock()
        self.pages = Path(__file__).with_name("web")
        super().__init__((listen, port), Handler)

    def handle_error(self, request: Any, address: Any) -> None:
        log.debug("หน้าเว็บในวง LAN: ผู้ใช้ปิดการเชื่อมต่อ", exc_info=True)

    def allowed(self, address: str) -> bool:
        """PIN ผิดหลายครั้งต้องรอ กันการเดาเลข"""
        with self.guard:
            recent = [t for t in self.tries.get(address, []) if time.monotonic() - t < TRIES_WINDOW]
            self.tries[address] = recent
            return len(recent) < TRIES

    def failed(self, address: str) -> None:
        with self.guard:
            self.tries.setdefault(address, []).append(time.monotonic())

    def sign(self, name: str) -> str:
        body = base64.urlsafe_b64encode(json.dumps([name, int(time.time()) + SESSION_HOURS * 3600]).encode()).decode().rstrip("=")
        return body + "." + hmac.new(self.key, body.encode(), hashlib.sha256).hexdigest()

    def operator(self, cookie: str) -> str | None:
        body, _, signature = cookie.partition(".")
        if not hmac.compare_digest(hmac.new(self.key, body.encode(), hashlib.sha256).hexdigest(), signature):
            return None
        name, until = json.loads(base64.urlsafe_b64decode(body + "=" * (-len(body) % 4)))
        return name if until > time.time() else None

    def addresses(self) -> list[str]:
        """ที่อยู่ที่เครื่องอื่นในวงเปิดได้"""
        port = self.server_address[1]
        found = {self.server_address[0]} if self.server_address[0] not in ("0.0.0.0", "") else set()
        if not found:
            for target in ("10.1.13.90", "192.168.50.203", "192.168.1.1", "1.1.1.1"):
                with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as probe:  # ไม่ได้ส่งข้อมูลออกไป แค่ถามว่าจะใช้ช่องไหน
                    try:
                        probe.connect((target, 9))
                        found.add(probe.getsockname()[0])
                    except OSError:
                        pass
        return [f"http://{ip}:{port}" for ip in sorted(found - {"127.0.0.1"})] or [f"http://127.0.0.1:{port}"]


class Handler(http.server.BaseHTTPRequestHandler):
    server: RaceWeb
    protocol_version = "HTTP/1.1"
    timeout = 60

    def log_message(self, format: str, *args: Any) -> None:
        pass

    # --- ตอบ ---

    def reply(self, status: int, body: bytes, kind: str, **headers: str) -> None:
        self.send_response(status)
        self.send_header("Content-Type", kind)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("X-Content-Type-Options", "nosniff")
        self.send_header("X-Frame-Options", "DENY")
        self.send_header("Referrer-Policy", "no-referrer")
        self.send_header("Content-Security-Policy", "default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'")
        self.send_header("Cache-Control", headers.pop("Cache_Control", "no-store"))
        for name, value in headers.items():
            self.send_header(name.replace("_", "-"), value)
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(body)

    def json(self, data: dict, status: int = 200, **headers: str) -> None:
        self.reply(status, json.dumps(data, ensure_ascii=False, separators=(",", ":")).encode(), "application/json; charset=utf-8", **headers)

    # --- ใครเรียก ---

    def trusted_host(self) -> bool:
        """รับเฉพาะที่เปิดด้วย IP หรือชื่อเครื่อง กันเว็บอื่นหลอกเบราว์เซอร์ให้เข้ามาทางชื่อโดเมน"""
        host = re.sub(r":\d+$", "", self.headers.get("Host", "")).strip("[]").lower()
        try:
            ipaddress.ip_address(host)
            return True
        except ValueError:
            return host == "localhost" or host.endswith(".local") or host == socket.gethostname().lower()

    def who(self) -> str | None:
        try:
            cookie = SimpleCookie(self.headers.get("Cookie", "")).get("desk")
            return self.server.operator(cookie.value) if cookie else None
        except (CookieError, ValueError, TypeError):
            return None

    # --- เส้นทาง ---

    def do_HEAD(self) -> None:
        self.do_GET()

    def do_GET(self) -> None:
        path = self.path.split("?")[0]
        field = self.server.field
        if not self.trusted_host():
            return self.reply(403, "เปิดด้วย IP ของเครื่องนี้".encode(), "text/plain; charset=utf-8")
        if path in FILES:
            name, kind = FILES[path]
            return self.reply(200, (self.server.pages / name).read_bytes(), kind, Cache_Control="no-cache")
        if re.fullmatch(r"/photo/[0-9a-f]{40}\.img", path):
            try:
                raw = (field.photos / path[7:]).read_bytes()
            except OSError:
                return self.json({"message": "ไม่มีรูปนี้"}, 404)
            return self.reply(200, raw, image_type(raw) or "application/octet-stream", Cache_Control="max-age=86400")
        if path == "/api/screen":
            return self.json(field.screen())
        if path == "/api/status":
            local = self.client_address[0] in ("127.0.0.1", "::1")
            return self.json({**self.server.system(), "addresses": self.server.addresses(), "pin": self.server.pin if local else None})
        if path == "/api/desk":
            name = self.who()
            return self.json({**field.desk(), "operator": name}) if name else self.json({"message": "ใส่ PIN ก่อน"}, 401)
        if path == "/events":
            return self.events()
        self.json({"message": "ไม่มีหน้านี้"}, 404)

    def events(self) -> None:
        """บอกหน้าเว็บทันทีที่มีอะไรเปลี่ยน (Server-Sent Events) หน้าเว็บจึงไม่ต้องถามซ้ำ ๆ"""
        field = self.server.field
        self.send_response(200)
        self.send_header("Content-Type", "text/event-stream")
        self.send_header("Cache-Control", "no-store")
        self.send_header("Connection", "close")
        self.end_headers()
        self.close_connection = True
        seen = -1
        while True:
            with field.changed:
                if field.version == seen:
                    field.changed.wait(10)
                fresh, seen = field.version != seen, field.version
            self.wfile.write(f"data: {seen}\n\n".encode() if fresh else b": ok\n\n")
            self.wfile.flush()
            # การ์ดหลายใบผ่านประตูพร้อมกันรวมเป็นการอัปเดตครั้งเดียว
            time.sleep(0.15)

    def do_POST(self) -> None:
        path = self.path.split("?")[0]
        length = int(self.headers.get("Content-Length") or 0) if (self.headers.get("Content-Length") or "0").isdigit() else BODY_MAX + 1
        if length > BODY_MAX:
            self.close_connection = True
            return self.json({"message": "ข้อมูลยาวเกินไป"}, 413)
        raw = self.rfile.read(length)
        origin = self.headers.get("Origin")
        if not self.trusted_host() or (origin and origin.split("//")[-1] != self.headers.get("Host")) or not self.headers.get("Content-Type", "").startswith("application/json"):
            return self.json({"message": "คำขอนี้ไม่ได้มาจากหน้าเว็บของสนาม"}, 403)
        try:
            body = json.loads(raw)
            assert isinstance(body, dict)
        except (ValueError, AssertionError):
            return self.json({"message": "ข้อมูลผิดรูปแบบ"}, 400)

        if path == "/api/login":
            return self.login(body)
        name = self.who()
        if not name:
            return self.json({"message": "ใส่ PIN ก่อน"}, 401)
        if path == "/api/logout":
            return self.json({"ok": True}, Set_Cookie="desk=; Path=/; Max-Age=0; HttpOnly; SameSite=Strict")
        field = self.server.field
        if path == "/api/issue":
            return self.json(field.settle(str(body.get("id")), body.get("again") is True, name))
        if path == "/api/card":
            minor = str(body.get("minor", "")).strip()
            if not minor.isascii() or not minor.isdigit() or body.get("action") not in ("register", "return"):
                return self.json({"status": "refused", "message": "เลขการ์ดต้องเป็นตัวเลข"})
            position = body.get("position")
            return self.json(field.submit(body["action"], int(minor[:9]), str(body.get("reference") or "") or None, position if isinstance(position, int) else None, name, body.get("confirmed") is True))
        self.json({"message": "ไม่มีหน้านี้"}, 404)

    def login(self, body: dict) -> None:
        address = self.client_address[0]
        name = re.sub(r"\s+", " ", str(body.get("name") or "")).strip()[:60]
        if not self.server.allowed(address):
            return self.json({"message": "ใส่ PIN ผิดหลายครั้ง รอ 5 นาทีแล้วลองใหม่"}, 429)
        if not name:
            return self.json({"message": "ใส่ชื่อของคุณ ใช้บันทึกว่าใครลงทะเบียนการ์ดใบไหน"}, 422)
        if not hmac.compare_digest(str(body.get("pin") or "").strip().encode(), self.server.pin.encode()):
            self.server.failed(address)
            return self.json({"message": "PIN ไม่ถูกต้อง ดูได้ในหน้าต่างของโปรแกรมบนเครื่องส่งข้อมูล"}, 422)
        self.json({"ok": True}, Set_Cookie=f"desk={self.server.sign(name)}; Path=/; Max-Age={SESSION_HOURS * 3600}; HttpOnly; SameSite=Strict")
