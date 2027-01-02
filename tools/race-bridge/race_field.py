"""
race_field: ทะเบียนการ์ดและผลสดบนเครื่องในสนาม ใช้ต่อได้แม้เน็ตหลุด

- ดึงรายชื่อ ทะเบียนการ์ด และจุดของเครื่องอ่านจากเว็บทุก 3 วินาที เก็บลงไฟล์ (GET sync, GET passings)
- ลงทะเบียนและรับคืนการ์ดในสนามได้ ส่งขึ้นเว็บทันที เน็ตหลุดเก็บเข้าคิวแล้วส่งตามลำดับเมื่อกลับมา (POST cards)
- เว็บเป็นคนตัดสินสุดท้าย รายการที่ทำไม่ได้ขึ้นให้เจ้าหน้าที่ดูบนหน้าลงทะเบียน ไม่หายไปเงียบ ๆ

เว็บของสนาม (race_web.py) อ่านทุกอย่างจาก Field นี้ ผลสดคำนวณใน race_board.py
"""

from __future__ import annotations

import hashlib
import json
import logging
import re
import secrets
import sqlite3
import threading
import time
import urllib.parse
import urllib.request
import uuid
from pathlib import Path
from typing import Any

from race_board import DESK, LAP, ZONE_IN, ZONE_OUT, Board, Read, rehearsing

SYNC_EVERY = 3.0
ANSWER_WAIT = 3.0  # รอคำตัดสินจากเว็บให้คนที่ยืนอยู่หน้าโต๊ะ นานกว่านี้บันทึกไว้ก่อนแล้วแจ้งผลทีหลัง
NEAR_SECONDS = 8.0
PHOTO_MAX = 8 * 1024 * 1024
MINOR_MAX = 65535
NEW_CARD_ID = 10**12  # การ์ดที่เว็บยังไม่ได้ออก id ให้ เรียงหลังของเว็บเสมอ

log = logging.getLogger("race-bridge")


def now_ms() -> int:
    return int(time.time() * 1000)


def card_numbers(text: str) -> set[int]:
    """ "1-60, 101-120" กติกาเดียวกับ Race::parseCardNumbers ของเว็บ ซึ่งตรวจรูปแบบมาแล้ว"""
    numbers: set[int] = set()
    for part in re.split(r"[\s,]+", re.sub(r"\s*[-–]\s*", "-", text or "").strip()):
        match = re.fullmatch(r"(\d{1,5})(?:-(\d{1,5}))?", part)
        if match:
            numbers.update(range(int(match[1]), int(match[2] or match[1]) + 1))
    return numbers


def apply(cards: list[dict], op: dict, entries: dict[str, dict]) -> list[dict]:
    """ทะเบียนหลังทำรายการนี้ กติกาเดียวกับ RaceCardService ของเว็บ ใช้แสดงผลระหว่างรอเว็บ"""
    cards = [dict(c) for c in cards]
    at = op["at_ms"] // 1000 * 1000
    held = [c for c in cards if c["until_ms"] is None]

    def close(card: dict, reason: str) -> None:
        card["until_ms"], card["reason"] = at, reason

    if op["action"] == "return":
        for card in [c for c in held if c["minor"] == op["minor"]][:1]:
            close(card, "returned")
        return cards

    entry = entries.get(op["reference"])
    if entry is None:
        return cards
    mine = [c for c in held if c["entry_id"] == entry["id"] and c["position"] == op["position"]]
    if mine and mine[0]["minor"] == op["minor"]:
        return cards
    for card in held:
        if card["minor"] == op["minor"] and card["entry_id"] != entry["id"]:
            close(card, "returned")
    last = max((c for c in cards if c["minor"] == op["minor"]), key=lambda c: c["id"], default=None)
    if not mine and last and last["entry_id"] == entry["id"] and last["position"] == op["position"] and last["reason"] == "returned":
        last["until_ms"] = last["reason"] = None
        return cards
    for card in mine:
        close(card, "replaced")
    cards.append({
        "id": NEW_CARD_ID + op["seq"], "minor": op["minor"], "entry_id": entry["id"], "reference": entry["reference"], "position": op["position"],
        "from_ms": at, "until_ms": None, "reason": None, "seen": False,
    })
    return cards


class Field:
    def __init__(self, folder: Path, web: Any) -> None:
        self.web, self.folder = web, folder
        self.photos = folder / "photos"
        self.lock = threading.RLock()
        self.changed = threading.Condition(self.lock)
        self.wake = threading.Event()
        self.version = 0
        self.web_ok: float | None = None  # ติดต่อเว็บเรื่องทะเบียนสำเร็จล่าสุด
        self.web_error = "ยังไม่ได้ติดต่อเว็บ"
        self.db = sqlite3.connect(str(folder / "field.sqlite"), check_same_thread=False)
        self.db.execute("PRAGMA journal_mode=WAL")
        self.db.executescript("""
            CREATE TABLE IF NOT EXISTS reads (event TEXT PRIMARY KEY, at INTEGER NOT NULL, reader TEXT, minor INTEGER, bib TEXT, checkpoint TEXT, rssi INTEGER) WITHOUT ROWID;
            CREATE TABLE IF NOT EXISTS ops (seq INTEGER PRIMARY KEY AUTOINCREMENT, id TEXT NOT NULL UNIQUE, body TEXT NOT NULL, state TEXT NOT NULL, message TEXT, confirm TEXT);
            CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL) WITHOUT ROWID;
        """)
        self.db.commit()
        saved = self._meta("snapshot")
        self.snapshot: dict | None = json.loads(saved) if saved else None
        self.etag = self._meta("etag") or ""
        self.events: set[str] = set()
        self.reads: list[tuple[Read, str, int | None]] = []
        for event, at, reader, minor, bib, checkpoint, rssi in self.db.execute("SELECT event, at, reader, minor, bib, checkpoint, rssi FROM reads ORDER BY at, event"):
            self.events.add(event)
            self.reads.append((Read(at, reader, minor, bib, checkpoint), event, rssi))
        self._cache: tuple[Any, dict, Board] | None = None

    # --- ที่เก็บในเครื่อง ---

    def _meta(self, key: str) -> str | None:
        with self.lock:
            row = self.db.execute("SELECT value FROM meta WHERE key = ?", (key,)).fetchone()
        return row[0] if row else None

    def _keep(self, **values: str) -> None:
        with self.lock, self.db:
            self.db.executemany("INSERT OR REPLACE INTO meta VALUES (?, ?)", list(values.items()))

    def secret(self, key: str, make: Any) -> str:
        """ค่าลับของเครื่องนี้ สร้างครั้งแรกแล้วใช้ค่าเดิมต่อ"""
        value = self._meta(key)
        if value is None:
            value = make()
            self._keep(**{key: value})
        return value

    def bump(self) -> None:
        with self.changed:
            self.version += 1
            self.changed.notify_all()

    # --- เวลาจากเครื่องอ่าน ---

    def add(self, items: list[tuple[str, Read, int | None]]) -> int:
        """เก็บการอ่านที่ยังไม่มี event = กุญแจเดียวกับที่เว็บใช้กันซ้ำ"""
        with self.changed:
            new = [(event, read, rssi) for event, read, rssi in items if event not in self.events]
            new = list({event: (event, read, rssi) for event, read, rssi in new}.values())
            if not new:
                return 0
            with self.db:
                self.db.executemany("INSERT OR IGNORE INTO reads VALUES (?, ?, ?, ?, ?, ?, ?)", [(e, r.at, r.reader, r.minor, r.bib, r.checkpoint, rssi) for e, r, rssi in new])
            for event, read, rssi in new:
                self.events.add(event)
                self._insert((read, event, rssi))
            self.bump()
            return len(new)

    def _insert(self, item: tuple[Read, str, int | None]) -> None:
        """เรียงตามเวลาที่อ่าน ข้อมูลใหม่มักอยู่ท้ายอยู่แล้ว"""
        at = len(self.reads)
        while at and (self.reads[at - 1][0].at, self.reads[at - 1][1]) > (item[0].at, item[1]):
            at -= 1
        self.reads.insert(at, item)

    def add_hits(self, hits: list[tuple[str, dict]]) -> int:
        """hit จากวง LAN (r b t rssi) ที่อ่านออก"""
        items = []
        for event, hit in hits:
            try:
                minor = int(hit["b"])
                items.append((event, Read(int(float(hit["t"])), str(hit["r"]).strip()[:40], minor), int(hit["rssi"]) if hit.get("rssi") is not None else None))
            except (KeyError, TypeError, ValueError):
                continue
        return self.add(items)

    # --- ทะเบียนที่ใช้จริงตอนนี้ = ของเว็บ + รายการในสนามที่เว็บยังไม่รู้ ---

    def ops(self, *states: str) -> list[dict]:
        with self.lock:
            rows = self.db.execute(f"SELECT seq, body, state, message, confirm FROM ops WHERE state IN ({','.join('?' * len(states))}) ORDER BY seq", states).fetchall()
        return [{**json.loads(body), "seq": seq, "state": state, "message": message, "confirm": confirm} for seq, body, state, message, confirm in rows]

    def view(self) -> tuple[dict, Board] | None:
        """(ข้อมูลงานรวมรายการที่ค้างส่ง, ผลสด) None = ยังไม่เคยได้ข้อมูลจากเว็บ"""
        with self.lock:
            if self.snapshot is None:
                return None
            now = now_ms()
            race = self.snapshot["race"]
            key = (self.version, rehearsing(race, now))
            if self._cache is None or self._cache[0] != key or now >= (self._cache[2].stale_at or now + 1):
                cards = self.snapshot["cards"]
                entries = {e["reference"]: e for e in self.snapshot["entries"]}
                for op in self.ops("pending", "done"):
                    cards = apply(cards, op, entries)
                snapshot = {**self.snapshot, "cards": cards, "uses_cards": self.snapshot["uses_cards"] or bool(cards)}
                desk = {code for code, point in race["readers"].items() if point == DESK}
                board = Board(snapshot, [r for r, _, _ in self.reads if r.checkpoint or r.reader not in desk], now)
                self._cache = (key, snapshot, board)
            return self._cache[1], self._cache[2]

    # --- ลงทะเบียนและรับคืนในสนาม ---

    def check(self, op: dict) -> dict | None:
        """ตรวจก่อนบันทึกด้วยข้อมูลที่มีในสนาม None = ทำได้เลย"""
        view = self.view()
        if view is None:
            return {"status": "refused", "message": "ยังไม่ได้รายชื่อจากเว็บ ต่อเน็ตครั้งแรกก่อนจึงลงทะเบียนได้"}
        snapshot, board = view
        minor = op["minor"]
        if not 1 <= minor <= MINOR_MAX:
            return {"status": "refused", "message": f"เลขการ์ดต้องอยู่ระหว่าง 1 ถึง {MINOR_MAX:,}"}
        entries = {e["id"]: e for e in snapshot["entries"]}
        holders = [c for c in snapshot["cards"] if c["minor"] == minor and c["until_ms"] is None]

        def name(card: dict) -> str:
            entry = entries.get(card["entry_id"])
            person = next((a["name"] for a in entry["athletes"] if a["position"] == card["position"]), "") if entry else "ใบสมัครที่ยกเลิกแล้ว"
            return person + (f" (BIB {entry['bib_label']})" if entry and entry["bib_label"] else "")

        def still_racing(card: dict) -> str | None:
            state = board.card_state(card)
            return None if state["done"] or card["entry_id"] not in entries else state["label"]

        if op["action"] == "return":
            if not holders:
                last = max((c for c in snapshot["cards"] if c["minor"] == minor), key=lambda c: c["until_ms"] or 0, default=None)
                return {"status": "refused", "message": f"การ์ด {minor} ของ {name(last)} คืนไปแล้ว" if last else f"ไม่พบการ์ด {minor} ในทะเบียนของงานนี้"}
            racing = still_racing(holders[0]) if board.count else None
            if racing and not op["confirmed"]:
                return {"status": "confirm", "message": f"การ์ด {minor} เป็นของ {name(holders[0])} {racing} ถ้ารับคืน เวลาหลังจากนี้จะไม่นับให้", "confirm": "คืนจริง ไม่แข่งต่อ"}
            return None

        entry = next((e for e in entries.values() if e["reference"] == op["reference"]), None)
        if entry is None or not any(a["position"] == op["position"] for a in entry["athletes"]):
            return {"status": "refused", "message": "ไม่พบผู้แข่งคนนี้ในใบสมัครที่ชำระแล้ว"}
        if op["confirmed"] or any(c["entry_id"] == entry["id"] and c["position"] == op["position"] for c in holders):
            return None
        pool = card_numbers(snapshot["race"]["card_numbers"])
        if pool and minor not in pool:
            return {"status": "confirm", "message": f"การ์ด {minor} ไม่อยู่ในชุดการ์ดของงาน ({snapshot['race']['card_numbers']}) ตรวจเลขบนการ์ดอีกครั้ง", "confirm": "เลขถูกแล้ว ใช้ใบนี้"}
        for card in holders:
            racing = still_racing(card) if card["entry_id"] != entry["id"] else None
            if racing:
                return {"status": "confirm", "message": f"การ์ด {minor} ยังเป็นของ {name(card)} {racing} ถ้าส่งต่อ เวลาของคนเดิมจะหยุดแค่นี้", "confirm": "คนเดิมคืนการ์ดแล้ว ส่งต่อได้"}
        return None

    def submit(self, action: str, minor: int, reference: str | None, position: int | None, operator: str, confirmed: bool) -> dict:
        """ทำรายการจากหน้าโต๊ะ ได้คำตัดสินจากเว็บถ้าตอบทัน ไม่ทันก็บันทึกไว้ในสนามแล้วส่งตามไป"""
        op = {"id": uuid.uuid4().hex, "action": action, "minor": minor, "reference": reference, "position": position, "operator": operator, "confirmed": confirmed, "at_ms": now_ms()}
        with self.changed:
            refused = self.check(op)
            if refused:
                return refused
            with self.db:
                self.db.execute("INSERT INTO ops (id, body, state) VALUES (?, ?, 'pending')", (op["id"], json.dumps(op, ensure_ascii=False)))
            self.bump()
            self.wake.set()
            if self.online():
                deadline = time.monotonic() + ANSWER_WAIT
                while (state := self._state(op["id"])) and state[0] == "pending" and time.monotonic() < deadline:
                    self.changed.wait(deadline - time.monotonic())
            state = self._state(op["id"])
            if state and state[0] == "issue":
                # คนที่ทำรายการเห็นคำตอบตรงนี้แล้ว ไม่ต้องขึ้นในรายการที่ต้องตรวจซ้ำ
                self._drop(op["id"])
                return {"status": "confirm" if state[2] else "refused", "message": state[1], "confirm": state[2]}
            return {"status": "saved" if not state or state[0] == "done" else "queued"}

    def _state(self, op: str) -> tuple | None:
        return self.db.execute("SELECT state, message, confirm FROM ops WHERE id = ?", (op,)).fetchone()

    def _drop(self, op: str) -> bool:
        with self.changed:
            with self.db:
                gone = self.db.execute("DELETE FROM ops WHERE id = ? AND state = 'issue'", (op,)).rowcount
            self.bump()
            return bool(gone)

    def settle(self, op: str, again: bool, operator: str) -> dict:
        """รายการที่เว็บส่งกลับมาทีหลัง: ยืนยันแล้วทำใหม่ หรือรับทราบแล้วทิ้ง"""
        found = next((o for o in self.ops("issue") if o["id"] == op), None)
        if not found or not self._drop(op):
            return {"status": "refused", "message": "รายการนี้จัดการไปแล้ว"}
        return self.submit(found["action"], found["minor"], found["reference"], found["position"], operator, True) if again else {"status": "saved"}

    # --- ซิงก์กับเว็บ ---

    def online(self) -> bool:
        return self.web_ok is not None and self.web_error == ""

    def work(self, stop: threading.Event) -> None:
        wait = 0.0
        while not stop.is_set():
            self.wake.wait(wait)
            self.wake.clear()
            wait = SYNC_EVERY
            try:
                # ส่งก่อนแล้วค่อยดึง ทะเบียนที่ได้มาจึงรวมรายการของสนามแล้วเสมอ
                self.send_ops()
                self.pull_snapshot()
                self.pull_passings()
                self._reached("")
            except (OSError, ValueError, KeyError, TypeError) as error:
                self._reached(str(error) or repr(error))

    def _reached(self, error: str) -> None:
        before = self.web_error
        self.web_error = error
        if not error:
            self.web_ok = time.time()
        if error != before:
            log.warning("ซิงก์ทะเบียนกับเว็บไม่ได้: %s ใช้ข้อมูลล่าสุดในเครื่องไปก่อน", error) if error else log.info("ซิงก์ทะเบียนกับเว็บได้แล้ว")
            self.bump()

    def _ask(self, method: str, path: str, body: dict | None = None, headers: dict | None = None) -> tuple[int, dict, dict]:
        status, data, headers = self.web.call(method, path, body, headers)
        if status == 404:
            raise OSError("เว็บยังเป็นรุ่นที่ไม่มีการซิงก์ทะเบียน ต้อง deploy รุ่นใหม่ก่อน")
        if status not in (200, 304):
            raise OSError(f"เว็บตอบ {status} {data.get('message', '')}".strip())
        return status, data, {k.lower(): v for k, v in headers.items()}

    def send_ops(self) -> None:
        while ops := self.ops("pending")[:50]:
            _, data, _ = self._ask("POST", "cards", {"operations": [{k: op[k] for k in ("id", "action", "minor", "reference", "position", "operator", "confirmed", "at_ms")} for op in ops]})
            answers = {r["id"]: r for r in data["results"]}
            if not any(op["id"] in answers for op in ops):
                raise ValueError("เว็บไม่ได้ตอบรายการการ์ดที่ส่งไป")
            with self.changed:
                with self.db:
                    for op in ops:
                        answer = answers.get(op["id"])
                        if not answer:
                            continue
                        done = answer["status"] == "applied"
                        self.db.execute("UPDATE ops SET state = ?, message = ?, confirm = ? WHERE id = ?", ("done" if done else "issue", answer.get("message"), answer.get("confirm"), op["id"]))
                        log.log(logging.INFO if done else logging.WARNING, "การ์ด %s %s: %s", op["minor"], "ลงทะเบียน" if op["action"] == "register" else "รับคืน", "ขึ้นเว็บแล้ว" if done else answer.get("message"))
                self.bump()

    def pull_snapshot(self) -> None:
        status, data, headers = self._ask("GET", "sync", headers={"If-None-Match": self.etag} if self.etag and self.snapshot else {})
        with self.changed:
            # ข้อมูลที่เพิ่งได้มารวมรายการที่เว็บทำแล้วทั้งหมด
            with self.db:
                known = self.db.execute("DELETE FROM ops WHERE state = 'done'").rowcount
            if status == 200:
                fresh = data["data"]
                if self.snapshot and self.snapshot["race"]["slug"] != fresh["race"]["slug"]:
                    self._new_race()
                self.snapshot, self.etag = fresh, headers.get("etag", "")
                self._keep(snapshot=json.dumps(fresh, ensure_ascii=False), etag=self.etag)
            if status == 200 or known:
                self.bump()

    def _new_race(self) -> None:
        """โทเคนของงานใหม่: เวลาและรายการของงานเดิมไม่เกี่ยวแล้ว"""
        log.info("เปลี่ยนงานแข่ง ล้างเวลาและรายการของงานเดิมในเครื่อง")
        with self.db:
            for table in ("reads", "ops"):
                self.db.execute(f"DELETE FROM {table}")
            self.db.execute("DELETE FROM meta WHERE key = 'passings'")
        self.events.clear()
        self.reads.clear()

    def pull_passings(self) -> None:
        """เวลาที่เว็บมีแต่เครื่องนี้ไม่มี เช่น เพิ่งเปิดเครื่องสำรองกลางงาน"""
        while True:
            after = int(self._meta("passings") or 0)
            _, data, _ = self._ask("GET", f"passings?after={after}")
            self.add([(p["event"], Read(p["at_ms"], p["reader"], p["minor"], p["bib"], p["checkpoint"]), None) for p in data["data"]])
            if data["next"] != after:
                self._keep(passings=str(data["next"]))
            if not data["more"]:
                return

    # --- รูปผู้แข่ง ---

    @staticmethod
    def photo_name(url: str) -> str:
        return hashlib.sha1(url.encode()).hexdigest() + ".img"

    def work_photos(self, stop: threading.Event) -> None:
        """เก็บรูปไว้ในเครื่อง จอในสนามจึงมีรูปแม้เน็ตหลุด โหลดเฉพาะจากเว็บของงานเอง"""
        self.photos.mkdir(exist_ok=True)
        failed: dict[str, float] = {}
        while not stop.wait(5):
            snapshot = self.snapshot
            urls = [a["photo"] for e in snapshot["entries"] for a in e["athletes"] if a["photo"]] if snapshot else []
            got = 0
            for url in urls:
                path = self.photos / self.photo_name(url)
                if stop.is_set() or path.exists() or time.time() - failed.get(url, 0) < 120:
                    continue
                try:
                    if urllib.parse.urlsplit(url).hostname != self.web.host:
                        raise ValueError("รูปไม่ได้อยู่บนเว็บของงาน")
                    with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": "race-bridge"}), timeout=10) as reply:
                        if not reply.headers.get_content_type().startswith("image/"):
                            raise ValueError("ไม่ใช่ไฟล์รูป")
                        raw = reply.read(PHOTO_MAX + 1)
                    if len(raw) > PHOTO_MAX or image_type(raw) is None:
                        raise ValueError("รูปใหญ่เกินไปหรือเปิดไม่ได้")
                    temp = path.with_suffix(".tmp")
                    temp.write_bytes(raw)
                    temp.replace(path)
                    got += 1
                except (OSError, ValueError) as error:
                    failed[url] = time.time()
                    log.debug("โหลดรูปไม่ได้: %s", error)
            if got:
                log.info("เก็บรูปผู้แข่งเพิ่ม %d รูป", got)
                self.bump()

    # --- ข้อมูลของแต่ละหน้า ---

    def _photo(self, url: str | None) -> str | None:
        if not url:
            return None
        name = self.photo_name(url)
        return f"/photo/{name}" if (self.photos / name).exists() else None

    def screen(self) -> dict:
        """หน้าผลสด"""
        base = {"version": self.version, "now_ms": now_ms(), "web": {"online": self.online(), "error": self.web_error}}
        view = self.view()
        if view is None:
            return {**base, "race": None}
        snapshot, board = view
        race = snapshot["race"]
        return {
            **base,
            "race": {k: race[k] for k in ("title", "live_url", "final", "categories", "stations")} | {"rehearsing": rehearsing(race, base["now_ms"])},
            "has_data": bool(board.timeline or board.results),
            "entries": {str(e["id"]): {
                "bib": e["bib_label"], "name": e["name"], "people": e["people"], "people_full": e["people_full"],
                "photos": [{"src": self._photo(a["photo"]), "initial": a["initial"], "name": a["name"]} for a in e["athletes"]],
            } for e in snapshot["entries"]},
            "rows": [{k: r[k] for k in ("entry", "category", "status", "start_ms", "total_ms", "rank", "gap_ms", "label", "stations")} | {"waiting": bool(r["waiting"])} for r in board.rows],
            "latest": board.latest(),
        }

    def desk(self) -> dict:
        """หน้าลงทะเบียนการ์ด"""
        base = {"version": self.version, "now_ms": now_ms(), "web": {"online": self.online(), "error": self.web_error}}
        view = self.view()
        if view is None:
            return {**base, "race": None}
        snapshot, board = view
        pending = {(o["action"], o["minor"]) for o in self.ops("pending")}
        entries = {e["id"]: e for e in snapshot["entries"]}
        cards: dict[tuple[int, int], dict] = {}
        for card in snapshot["cards"]:
            state = board.card_state(card) if card["until_ms"] is None else None
            # ใบที่ถืออยู่มาก่อน ไม่มีก็ใบล่าสุดที่คืนแล้ว
            old = cards.get((card["entry_id"], card["position"]))
            if old is None or old["returned"] or state:
                cards[(card["entry_id"], card["position"])] = {
                    "minor": card["minor"], "returned": card["until_ms"] is not None, "done": bool(state and state["done"]), "state": state["label"] if state else "คืนแล้ว",
                    "waiting": ("register", card["minor"]) in pending and card["id"] >= NEW_CARD_ID,
                }
        categories = {c["id"]: c for c in snapshot["race"]["categories"]}
        order = {c["id"]: i for i, c in enumerate(snapshot["race"]["categories"])}
        listed = sorted(entries.values(), key=lambda e: ((categories.get(e["category_id"]) or {}).get("window") or "99", order.get(e["category_id"], 99), int(e["bib"]) if (e["bib"] or "").isdigit() else 10**6, e["reference"]))
        return {
            **base,
            "race": {"title": snapshot["race"]["title"], "live_url": snapshot["race"]["live_url"]},
            "entries": [{
                "reference": e["reference"], "bib": e["bib_label"], "category": (categories.get(e["category_id"]) or {}).get("name", ""), "window": (categories.get(e["category_id"]) or {}).get("window"),
                "team": e["name"] if e["people"] else None, "checked_in": e["checked_in"],
                "athletes": [{"position": a["position"], "name": a["name"], "nickname": a["nickname"], "photo": self._photo(a["photo"]), "initial": a["initial"], "card": cards.get((e["id"], a["position"]))} for a in e["athletes"]],
            } for e in listed],
            "pending": len(self.ops("pending")),
            "issues": [{k: o[k] for k in ("id", "action", "minor", "message", "confirm", "operator", "at_ms")} | {"who": self._who(entries, o)} for o in self.ops("issue")],
            "nearby": self.nearby(snapshot, board),
        }

    @staticmethod
    def _who(entries: dict[int, dict], op: dict) -> str | None:
        entry = next((e for e in entries.values() if e["reference"] == op["reference"]), None)
        return next((a["name"] for a in entry["athletes"] if a["position"] == op["position"]), None) if entry else None

    def nearby(self, snapshot: dict, board: Board) -> list[dict]:
        """การ์ดที่วางอยู่บนเครื่องอ่านโต๊ะลงทะเบียนตอนนี้ ใกล้ที่สุดก่อน"""
        desk = {code for code, point in snapshot["race"]["readers"].items() if point == DESK}
        since = now_ms() - NEAR_SECONDS * 1000
        found: dict[int, int] = {}
        for read, _, rssi in reversed(self.reads):
            if read.at < since:
                break
            if read.reader in desk and read.minor is not None:
                found[read.minor] = max(found.get(read.minor, -999), rssi if rssi is not None else -999)
        held = [c for c in snapshot["cards"] if c["until_ms"] is None]
        return [{"minor": minor, "free": all(board.card_state(c)["done"] for c in held if c["minor"] == minor)} for minor, _ in sorted(found.items(), key=lambda x: -x[1])[:4]]

    def recent(self, waiting: set[str], limit: int = 40) -> list[dict]:
        """การอ่านล่าสุดทุกเครื่อง พร้อมบอกว่าการ์ดของใคร อยู่จุดไหน และขึ้นเว็บหรือยัง ใช้ทดสอบก่อนแข่ง"""
        with self.lock:
            view = self.view()
            rows = self.reads[-limit:][::-1]
        entries = {e["id"]: e for e in view[0]["entries"]} if view else {}
        points = view[0]["race"]["readers"] if view else {}
        found = []
        for read, event, rssi in rows:
            card = view[1].holder(read.minor, read.at) if view and read.minor is not None else None
            entry = entries.get(card["entry_id"]) if card and (card["until_ms"] is None or card["until_ms"] > read.at) else None
            code = read.checkpoint or points.get(read.reader)
            found.append({
                "at_ms": read.at, "reader": read.reader, "minor": read.minor, "rssi": rssi, "bib": (entry or {}).get("bib_label") or read.bib,
                "who": next((a["name"] for a in entry["athletes"] if a["position"] == card["position"]), None) if entry else None,
                "point": point_label(view[1], code) if view and code else None, "sent": event not in waiting,
                "counted": bool(view and (view[1].from_ms is None or read.at >= view[1].from_ms)),
            })
        return found


def point_label(board: Board, code: str) -> str:
    return {
        "START-FINISH": "ออกตัวและเส้นชัย", LAP: "จุดนับรอบวิ่ง", ZONE_IN: "ทางเข้าสถานี", ZONE_OUT: "ทางออกสถานี", DESK: "โต๊ะลงทะเบียน",
    }.get(code) or board.checkpoint_label(code)


def image_type(raw: bytes) -> str | None:
    if raw[:3] == b"\xff\xd8\xff":
        return "image/jpeg"
    if raw[:8] == b"\x89PNG\r\n\x1a\n":
        return "image/png"
    if raw[:4] == b"RIFF" and raw[8:12] == b"WEBP":
        return "image/webp"
    return None


def new_pin() -> str:
    return f"{secrets.randbelow(10**6):06d}"
