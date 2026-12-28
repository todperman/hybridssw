#!/usr/bin/env python3
"""
race_board: คำนวณผลสดบนเครื่องในสนาม ใช้ได้แม้เน็ตหลุด

รับข้อมูลชุดเดียวกับที่เว็บใช้ (GET sync) กับเวลาที่เครื่องอ่านส่งมา แล้วได้ผลเดียวกับเว็บทุกแถว
กติกาทั้งหมดยกมาจาก RaceTimeline.php RaceLaps.php และ RaceLiveBoard.php ใน app/Support
แก้ที่นั่นแล้วต้องแก้ที่นี่ด้วย เทสต์ tests/Feature/Races/RaceFieldBoardTest.php เทียบสองฝั่งให้ทุกครั้ง
"""

from __future__ import annotations

import json
import re
import sys
from typing import Any, Callable, Iterable, NamedTuple

START, FINISH, SHARED, DESK = "START", "FINISH", "START-FINISH", "DESK"
GATE = {START, SHARED}
LAP, ZONE_IN, ZONE_OUT = "LAP", "STATION-IN", "STATION-OUT"
ZONE = {LAP, ZONE_IN, ZONE_OUT}

# RaceLaps (มิลลิวินาที)
SAME_PASS, SLOW_LAP, MIN_STATION, EXTRA_LAP, PASS_BY = 15_000, 150_000, 20_000, 60_000, 30_000

STATUS_ORDER = {"finished": 0, "running": 1, "not_started": 2, "dnf": 3, "dsq": 4, "dns": 5}
STATUS_LABELS = {
    "finished": "เข้าเส้นชัย", "running": "กำลังแข่ง", "not_started": "ยังไม่ออกตัว",
    "dnf": "ไม่จบ (DNF)", "dsq": "ตัดสิทธิ์ (DSQ)", "dns": "ไม่ออกตัว (DNS)",
}
WAITING_AFTER_MS = 5000
LAST = float("inf")


class Read(NamedTuple):
    """การอ่านการ์ดหนึ่งครั้ง checkpoint และ bib มีเฉพาะที่ระบบอื่นส่งมาตรง ๆ"""

    at: int
    reader: str | None
    minor: int | None
    bib: str | None = None
    checkpoint: str | None = None


def bib_key(bib: Any) -> str:
    bib = str(bib).strip()
    return str(int(bib)) if bib.isascii() and bib.isdigit() else bib


def counts_from(race: dict, now: int) -> int | None:
    """นับเวลาตั้งแต่เมื่อไร ก่อนวันแข่งใช้เวลาที่ทีมงานกดเริ่มซ้อม"""
    day, timing = race["day_ms"], race["timing_from_ms"]
    if day is None:
        return timing
    if day > now:
        return timing if timing is not None else day
    return timing if timing is not None and timing > day else day


def rehearsing(race: dict, now: int) -> bool:
    return race["timing_from_ms"] is not None and race["day_ms"] is not None and race["day_ms"] > now


class Board:
    def __init__(self, snapshot: dict, reads: Iterable[Read], now: int) -> None:
        self.now = now
        self.stale_at: int | None = None  # ถึงเวลานี้ต้องคิดใหม่แม้ไม่มีการอ่านเพิ่ม
        self.race = snapshot["race"]
        self.entries = {e["id"]: e for e in snapshot["entries"]}
        self.checkpoints = self.race["checkpoints"]
        self.order = {c["code"]: c["order"] for c in self.checkpoints}
        self.labels = {c["code"]: c["label"] for c in self.checkpoints}
        self.results = {int(k): v for k, v in snapshot["results"].items()}
        self.manual = {int(k): v for k, v in snapshot["partner_finishes"].items()}
        self.from_ms = counts_from(self.race, now)
        self.readers = {code: point for code, point in self.race["readers"].items() if point}
        cards = sorted(snapshot["cards"], key=lambda c: (c["from_ms"], c["id"]))
        self.by_minor: dict[int, list[dict]] = {}
        self.by_entry: dict[int, list[dict]] = {}
        for card in cards:
            self.by_minor.setdefault(card["minor"], []).append(card)
            self.by_entry.setdefault(card["entry_id"], []).append(card)
        self.count = 0
        self.unknown_minors: list[int] = []
        self.unmapped_readers: list[str] = []
        self.timeline = self._timeline(reads, bool(snapshot["uses_cards"]))
        self.rows = self._rows()

    # --- ใครผ่านจุดไหนเมื่อไร (RaceTimeline) ---

    def _timeline(self, reads: Iterable[Read], uses_cards: bool) -> dict[int, dict]:
        bibs = {bib_key(e["bib"]): e["id"] for e in self.entries.values() if e["bib"]}
        events: dict[int, list[tuple[int, str, int | None]]] = {}
        seen, unknown, unmapped = set(), {}, {}

        for read in reads:
            if self.from_ms is not None and read.at < self.from_ms:
                continue
            self.count += 1
            code = read.checkpoint or self.readers.get(read.reader or "")
            if code is None:
                unmapped[read.reader or "?"] = True
            elif code != SHARED and (code in self.order or code in ZONE):
                seen.add(code)

            turn = self.holder(read.minor, read.at) if read.minor is not None else None
            entry = turn["entry_id"] if turn and owns(turn, read.at) else None
            bib = read.bib or (str(read.minor) if read.minor is not None and not uses_cards else None)
            if entry is None and bib is not None:
                entry = bibs.get(bib_key(bib))
            if entry is None:
                if bib is None and turn is None:
                    unknown[read.minor] = True
                continue
            if code is not None and (code == SHARED or code in self.order or code in ZONE) and entry in self.entries:
                events.setdefault(entry, []).append((read.at, code, read.minor))

        self.unknown_minors, self.unmapped_readers = list(unknown), list(unmapped)
        gates = set(self.readers.values()) | seen
        timed = [c for c in self.order if c not in (START, FINISH) and (
            c in gates or (ZONE_IN in gates and c.endswith("-IN")) or (ZONE_OUT in gates and c.endswith("-OUT")))]
        manual = {k: v for k, v in self.manual.items() if self.from_ms is None or v >= self.from_ms}
        counting, gap = LAP in gates, self.race["pair_gap_ms"]
        rounds = (len(self.race["stations"]), self.race["run_laps"], self.race["finish_laps"])
        order = lap_order(self.order, *rounds) if counting else self.order
        timeline = {}
        for entry, found in events.items():
            cards = self.by_entry.get(entry, [])
            if gates & ZONE:
                found = Laps(*rounds, counting, gap).place(found, lambda minor, at: who(cards, minor, at))
            timeline[entry] = split_laps(fold(found, timed, cards, manual.get(entry), order, gap), order, *rounds)
        return timeline

    def holder(self, minor: int, at: int) -> dict | None:
        """คนที่ถือการ์ดใบนี้ล่าสุด ณ เวลานั้น เวลาก่อนลงทะเบียนครั้งแรกนับย้อนให้คนแรก"""
        cards = self.by_minor.get(minor, [])
        turn = cards[0] if cards else None
        for card in cards:
            if card["from_ms"] > at:
                break
            turn = card
        return turn

    # --- แถวผลและอันดับ (RaceLiveBoard) ---

    def _row(self, entry: dict) -> dict:
        t = self.timeline.get(entry["id"]) or {"start": None, "times": {}, "partner": None, "waiting": None, "lap": None}
        start, times, partner, lap, waiting = t["start"], t["times"], t["partner"], t["lap"], t["waiting"]
        if waiting and self.now - waiting["at_ms"] < WAITING_AFTER_MS:  # ห่างกันไม่กี่วินาทียังไม่บอก ข้อความบนจอจึงไม่สลับทุกรอบ
            self.stale_at = min(self.stale_at or LAST, waiting["at_ms"] + WAITING_AFTER_MS)
            waiting = None
        course = sorted((c for c in times if c in self.order), key=self.order.__getitem__)
        last = course[-1] if course else None
        finished = FINISH in times and start is not None
        row = {
            "entry": entry["id"],
            "category": entry["category_id"],
            "status": "finished" if finished else ("running" if course or lap else "not_started"),
            "official": False,
            "start_ms": start,
            "last_code": last,
            "last_ms": lap["at_ms"] if lap else times[last] if last else None,
            "lap": lap,
            "progress": self.order[last] if last else -1,
            "total_ms": times[FINISH] - start if finished else None,
            "partner": partner,
            "waiting": waiting,
            "given": None,
        }
        official = self.results.get(entry["id"])
        if official:
            row.update(
                status=official["status"], official=True, partner=None, waiting=None, lap=None, given=official["rank"],
                total_ms=official["total_ms"] if official["status"] == "finished" else None,
                progress=len(self.checkpoints) - 1 if official["status"] == "finished" else row["progress"],
            )
        return row

    def _rows(self) -> list[dict]:
        groups: dict[int, list[dict]] = {}
        for entry in self.entries.values():
            groups.setdefault(entry["category_id"], []).append(self._row(entry))
        rows = []
        for category in self.race["categories"]:
            rows += self._rank(groups.pop(category["id"], []))
        for rest in groups.values():
            rows += self._rank(rest)
        for row in rows:
            row["label"] = self.progress_label(row)
            row["stations"] = self.station_states(row)
        return rows

    def _rank(self, group: list[dict]) -> list[dict]:
        def key(r: dict) -> tuple:
            bib = str(self.entries[r["entry"]]["bib"] or "")
            return (
                STATUS_ORDER.get(r["status"], 9),
                LAST if r["given"] is None else r["given"],
                LAST if r["total_ms"] is None else r["total_ms"],
                -r["progress"],
                -r["lap"]["lap"] if r["lap"] else 0,
                LAST if r["last_ms"] is None else r["last_ms"] // 1000,
                int(bib) if bib.isascii() and bib.isdigit() else 0,
                r["entry"],
            )

        group = sorted(group, key=key)
        leader = next((r["total_ms"] for r in group if r["status"] == "finished"), None)
        position = 0
        for row in group:
            ranked = row["status"] in ("finished", "running")
            if ranked and row["given"] is None:
                position += 1
            row["rank"] = (row["given"] or position) if ranked else None
            row["gap_ms"] = row["total_ms"] - leader if row["status"] == "finished" and leader is not None and row["total_ms"] is not None else None
        return group

    def checkpoint_label(self, code: str | None) -> str:
        if code is None:
            return "ยังไม่ออกตัว"
        lap = parse_lap(code)
        if lap:
            return f"รอบ {lap[1]}/{self.race['finish_laps' if lap[0] > len(self.race['stations']) else 'run_laps']}"
        return self.labels.get(code, code)

    def last_label(self, row: dict) -> str:
        """จุดหรือรอบล่าสุดที่ผ่าน"""
        lap = row["lap"]
        if not lap:
            return self.checkpoint_label(row["last_code"])
        return f"{'วิ่งเข้าเส้นชัย' if lap['leg'] > len(self.race['stations']) else 'วิ่งแล้ว'} {lap['lap']}/{lap['of']} รอบ"

    def progress_label(self, row: dict) -> str:
        if row["status"] == "finished":
            return "เข้าเส้นชัย"
        if row["partner"]:
            return "รอคนที่สองเข้าเส้นชัย"
        if row["waiting"]:
            return "รอคนที่สอง" + self.checkpoint_label(row["waiting"]["code"])
        return self.last_label(row) if row["status"] == "running" else STATUS_LABELS.get(row["status"], "")

    def station_states(self, row: dict) -> list[str]:
        """แต่ละสถานี: done ผ่านแล้ว · in อยู่ในสถานี · next กำลังวิ่งไป · todo ยังไม่ถึง"""
        states, running = [], row["status"] == "running"
        for i in range(len(self.race["stations"])):
            enter = self.order[f"ST{i + 1}-IN"]
            if row["progress"] > enter:
                states.append("done")
            elif running and row["progress"] == enter:
                states.append("in")
            elif running and row["progress"] == enter - 1:
                states.append("next")
            else:
                states.append("todo")
        return states

    def card_state(self, card: dict) -> dict:
        """คนที่ถือการ์ดใบนี้แข่งถึงไหนแล้ว ใช้ตัดสินว่าส่งการ์ดต่อได้เลยหรือต้องถามก่อน"""
        row = next((r for r in self.rows if r["entry"] == card["entry_id"]), None)
        if row is None:
            return {"done": False, "running": False, "at_ms": None, "label": STATUS_LABELS["not_started"]}
        t = self.timeline.get(card["entry_id"]) or {"times": {}, "finishes": {}}
        finish = t["finishes"].get(card["minor"])
        if finish is None and row["status"] == "finished":
            finish = t["times"].get(FINISH)
        done = finish is not None or row["status"] not in ("running", "not_started")
        running = not done and row["status"] == "running"
        label = "เข้าเส้นชัยแล้ว" if finish is not None else (
            "กำลังแข่ง ล่าสุด" + self.last_label(row) if row["status"] == "running" else STATUS_LABELS[row["status"]])
        return {"done": done, "running": running, "at_ms": finish if finish is not None else (row["last_ms"] if running else None), "label": label}

    def latest(self, limit: int = 60) -> list[dict]:
        """ผ่านประตูล่าสุด ใหม่สุดก่อน"""
        passes = [(ms, entry, code) for entry, t in self.timeline.items() for code, ms in t["times"].items()]
        passes.sort(reverse=True)
        return [{"entry": entry, "code": code, "label": self.checkpoint_label(code), "at_ms": ms} for ms, entry, code in passes[:limit]]


def owns(card: dict, at: int) -> bool:
    """การ์ดที่คืนแล้วและยังไม่มีใครรับต่อไม่เป็นของใคร"""
    return card["until_ms"] is None or card["until_ms"] > at


def carried(cards: list[dict], at: int) -> dict[int, Any]:
    """การ์ดที่คนในทีมถืออยู่ ณ เวลานั้น คนละเลขเท่านั้นที่แยกคนได้"""
    current: dict[Any, int | None] = {}
    for card in cards:
        if card["from_ms"] <= at or card["position"] not in current:
            current[card["position"]] = card["minor"] if owns(card, at) else None
    return {minor: who for who, minor in current.items() if minor is not None}


def who(cards: list[dict], minor: int | None, at: int) -> Any:
    """การ์ดใบนี้เป็นของใครในทีม None = ไม่ต้องรอคู่ (เดี่ยว ถือใบเดียว เลขซ้ำกัน หรือส่งมาเป็น BIB)"""
    team = carried(cards, at) if minor is not None else {}
    if len(team) < 2:
        return None
    return team[minor] if minor in team else next((c["position"] for c in cards if c["minor"] == minor), None)


def lap_code(leg: int, lap: int) -> str:
    return f"R{leg}-L{lap}"


def parse_lap(code: str) -> tuple[int, int] | None:
    match = re.fullmatch(r"R(\d+)-L(\d+)", code)
    return (int(match[1]), int(match[2])) if match else None


def lap_order(order: dict[str, int], stations: int, laps: int, final: int) -> dict[str, float]:
    """ลำดับของทุกจุดรวมรอบวิ่ง รอบวิ่งอยู่ระหว่างจุดก่อนหน้ากับจุดถัดไป"""
    order = dict(order)
    for leg in range(1, stations + 2):
        of = final if leg > stations else laps
        since = order[START if leg == 1 else f"ST{leg - 1}-OUT"]
        for lap in range(1, of + 1):
            order[lap_code(leg, lap)] = since + lap / (of + 1)
    return order


def split_laps(run: dict, order: dict[str, float], stations: int, laps: int, final: int) -> dict:
    """แยกรอบวิ่งออกจากจุดในสนาม เหลือเฉพาะรอบล่าสุดที่ไกลกว่าจุดสุดท้าย"""
    rounds = {code: at for code, at in run["times"].items() if parse_lap(code)}
    run["times"] = {code: at for code, at in run["times"].items() if code not in rounds}
    furthest = max((order[c] for c in run["times"]), default=-1)
    run["lap"] = None
    for code, at in rounds.items():
        if order[code] > furthest:
            furthest = order[code]
            leg, lap = parse_lap(code)
            run["lap"] = {"leg": leg, "lap": lap, "of": final if leg > stations else laps, "at_ms": at}
    return run


class Runner:
    """หนึ่งคนในสนาม ความหมายของแต่ละค่าดูที่ RaceLaps::person"""

    def __init__(self) -> None:
        self.started = self.done = self.back = self.half = False
        self.leg, self.laps = 1, 0
        self.inside: int | None = None
        self.start_at: int | None = None
        self.lap_at: int | None = None
        self.leg_at: int | None = None
        self.out_at: int | None = None
        self.full: int | None = None
        self.seen_in: tuple | None = None
        self.seen_out: tuple | None = None
        self.events: list[tuple[int, str, int | None]] = []

    def emit(self, event: tuple, code: str) -> None:
        self.events.append((event[0], code, event[2]))


class Laps:
    """แปลงการอ่านที่ประตูรวมของสนามเป็นรอบวิ่งและสถานีของแต่ละคน กติกาเดียวกับ RaceLaps.php ทุกบรรทัด"""

    def __init__(self, stations: int, laps: int, final: int, counting: bool, gap: int) -> None:
        self.stations, self.laps, self.final, self.counting, self.gap = stations, laps, final, counting, gap
        self.people: dict[Any, Runner] = {}

    def place(self, events: list[tuple[int, str, int | None]], whose: Callable[[int | None, int], Any]) -> list[tuple[int, str, int | None]]:
        gates = {START: self.at_start, SHARED: self.at_start, LAP: self.at_lap, ZONE_IN: self.at_entrance, ZONE_OUT: self.at_exit}
        for event in events:
            person = whose(event[2], event[0])
            p = self.people.setdefault("" if person is None else person, Runner())
            if p.done:
                continue
            if event[1] in gates:
                gates[event[1]](p, event)
            elif not self.counting:
                p.events.append(event)
        return sorted((e for p in self.people.values() for e in p.events), key=lambda e: e[0])

    def need(self, p: Runner) -> int:
        return 0 if not self.counting else self.final if p.leg > self.stations else self.laps

    def at_start(self, p: Runner, e: tuple) -> None:
        at = e[0]
        if not self.counting:
            p.events.append(e)
            if p.leg == 1 and p.inside is None:
                p.leg_at = p.full = at
            return
        if p.inside is not None:
            p.back = True
            return
        if p.seen_in is not None and at - p.seen_in[0] > PASS_BY:
            return
        idle = at - max(p.start_at or 0, p.lap_at or 0) > SLOW_LAP
        if not p.started or (p.leg == 1 and (p.laps == 0 or idle)):
            if p.laps > 0:
                p.events = []
            p.started, p.laps, p.lap_at, p.full = True, 0, None, None
            p.emit(e, START)
        elif p.half and at - p.start_at >= SAME_PASS:
            self.lap(p, e)
        p.half, p.start_at = True, at
        p.seen_in = p.seen_out = None

    def at_lap(self, p: Runner, e: tuple) -> None:
        at = e[0]
        if not p.started:
            return
        if p.inside is not None:
            if not p.back:
                return
            if at - p.inside < EXTRA_LAP:
                p.events = [x for x in p.events if x[1] != f"ST{p.leg}-IN"]
                p.inside, p.back = None, False
            else:
                self.leave(p, e, seen=False)
        elif p.lap_at is not None and at - p.lap_at < SAME_PASS:
            p.lap_at = at
            return
        elif p.leg == 1 and p.laps == 0 and at - p.start_at > SLOW_LAP:
            p.started, p.events = False, []
            return
        elif p.laps >= self.need(p) and not p.half:
            p.lap_at = at
            return
        if not p.done:
            self.lap(p, e)
        p.lap_at, p.half = at, False
        p.seen_in = p.seen_out = None

    def at_entrance(self, p: Runner, e: tuple) -> None:
        leaving = self.counting and p.started and p.laps >= self.need(p) and e[0] - p.full >= MIN_STATION
        if p.inside is not None or leaving or not self.arrive(p, e):
            return
        if p.leg <= self.stations and (p.laps >= self.need(p) if self.counting else p.leg_at is None or e[0] - p.leg_at >= MIN_STATION):
            self.enter(p, e)
            return
        for other in self.people.values():
            if other.inside is not None and other.leg >= p.leg and e[0] - other.inside <= self.gap:
                p.leg = other.leg
                self.enter(p, e)
                return
        p.seen_in = p.seen_in or e

    def at_exit(self, p: Runner, e: tuple) -> None:
        at = e[0]
        if self.counting and not p.started:
            return
        for other in self.people.values():
            if other.out_at is not None and other.leg > p.leg and at - other.out_at <= self.gap:
                p.leg = other.leg - 1
                self.leave(p, e)
                return
        if p.inside is not None:
            if at - p.inside >= MIN_STATION:
                self.leave(p, e)
            return
        short = p.laps < self.need(p)
        since = p.full if not short else p.seen_in[0] if p.seen_in else None
        if p.leg > self.stations or since is None or at - since < (EXTRA_LAP if short else MIN_STATION) or (short and p.half):
            if self.arrive(p, e):
                p.seen_out = e
            return
        if p.seen_in is not None and at - p.seen_in[0] >= MIN_STATION:
            p.emit(p.seen_in, f"ST{p.leg}-IN")
        self.leave(p, e)

    def arrive(self, p: Runner, e: tuple) -> bool:
        if self.counting and not p.started:
            return False
        if p.half:
            if not SAME_PASS <= e[0] - p.start_at <= SLOW_LAP:
                return False
            self.lap(p, e)
            p.half = False
            p.seen_in = p.seen_out = None
        elif p.seen_in or p.seen_out:
            if SAME_PASS <= e[0] - (p.seen_in or p.seen_out)[0] < EXTRA_LAP:
                self.lap(p, e)
                p.seen_in = p.seen_out = None
        return not p.done

    def enter(self, p: Runner, e: tuple) -> None:
        p.emit(e, f"ST{p.leg}-IN")
        p.inside, p.back = e[0], False
        p.seen_in = p.seen_out = None
        for other in self.people.values():
            if other.seen_in is not None and other.inside is None and other.leg <= p.leg and e[0] - other.seen_in[0] < SAME_PASS:
                other.leg = p.leg
                self.enter(other, other.seen_in)

    def leave(self, p: Runner, e: tuple, seen: bool = True) -> None:
        if seen:
            p.emit(e, f"ST{p.leg}-OUT")
        left = p.leg
        p.leg, p.laps = p.leg + 1, 0
        p.inside = p.lap_at = p.seen_in = p.seen_out = None
        p.half = p.back = False
        p.out_at = p.leg_at = e[0] if seen else None
        p.full = None if self.counting else e[0]
        if self.counting and p.leg > self.stations and self.final == 0:
            p.emit(e, FINISH)
            p.done = True
        for other in self.people.values() if seen else ():
            if other.seen_out is not None and other.leg <= left and e[0] - other.seen_out[0] < SAME_PASS:
                other.leg = left
                self.leave(other, other.seen_out)

    def lap(self, p: Runner, e: tuple) -> None:
        p.laps += 1
        need = self.need(p)
        if p.leg <= self.stations and p.laps == 2 * need:
            p.leg, p.laps = p.leg + 1, need
            need = self.need(p)
        if p.leg > self.stations and p.laps >= need:
            p.emit(e, FINISH)
            p.done = True
        elif p.laps <= need:
            p.emit(e, lap_code(p.leg, p.laps))
        p.full = e[0] if p.laps >= need else None


def fold(events: list[tuple[int, str, int | None]], timed: list[str], cards: list[dict], manual: int | None, order: dict[str, int], gap: int) -> dict:
    """เวลาผ่านแต่ละจุดของหนึ่งใบสมัคร events เรียงตามเวลา gap = ทีมคู่ห่างกันได้ไม่เกินเท่านี้จึงถือว่าผ่านพร้อมกัน"""

    def station(since: float = 0) -> int | None:
        return next((at for at, code, _ in events if at >= since and code not in GATE and code != FINISH), None)

    seen: dict[str, dict[Any, int]] = {}
    arrived: dict[str, dict[Any, int]] = {}

    def counts(code: str, at: int, minor: int | None) -> bool:
        """เดี่ยวนับได้ทันที ทีมคู่ต้องเห็นอีกคนที่จุดเดียวกันในเวลาใกล้กัน"""
        person = who(cards, minor, at)
        arrived.setdefault(code, {}).setdefault(person, at)
        seen.setdefault(code, {})[person] = at
        return person is None or any(other != person and at - last <= gap for other, last in seen[code].items())

    first, start, together = station(), None, None
    for at, code, minor in events:
        # การ์ดที่เพิ่งรับต่อใกล้เส้นชัยถูกอ่านก่อนคนใหม่ออกตัว ไม่ใช่การเข้าเส้นชัย
        if code == FINISH and (start is None or (first is not None and at < first)):
            continue
        if code not in GATE:
            break
        start = at
        if counts(START, at, minor):
            together = at

    first = station(start or 0)
    times: dict[str, int] = {}
    reached: dict[str, bool] = {}
    finishes: dict[int | None, int] = {}
    last = timed[-1] if timed else None

    for at, code, minor in events:
        if code == START or (start is not None and at < start):
            continue
        if code == SHARED:
            if start is None or last is None or last not in reached:
                continue
            code = FINISH
        if code == FINISH:
            if start is None if first is None else at < first:
                continue
            finishes.setdefault(minor, at)
        else:
            reached[code] = True
            if counts(code, at, minor):
                times.setdefault(code, at)

    partner = finish = None
    typed = manual is not None and start is not None and manual > start and (not finishes or min(finishes.values()) > manual)
    if typed:
        finish = manual
    elif finishes:
        earliest = min(finishes.values())
        team = carried(cards, earliest)
        missing = [person for minor, person in team.items() if minor not in finishes]
        if len(team) < 2 or None in finishes:
            # เดี่ยว แยกคนไม่ได้ หรือส่งมาเป็น BIB ของทีม
            finish = finishes.get(None, earliest)
        elif not missing:
            finish = max(at for minor, at in finishes.items() if minor in team)
        else:
            partner = {"at_ms": earliest, "manual": max(manual, earliest) if manual is not None else None}
            finish = partner["manual"]

    # ทีมไปถึงจุดที่ไกลกว่าแล้ว จุดก่อนหน้าที่เห็นไม่ครบคือการ์ดอ่านพลาด เติมจากเวลาที่มี (คนที่มาถึงหลังสุด)
    furthest = LAST if typed or finishes else max([order[c] for c in times], default=-1)
    pending = [START] if together is None and start is not None and furthest < 0 else []
    for code in reached:
        if code in times:
            continue
        if order[code] < furthest:
            times[code] = max(arrived[code].values())
        else:
            pending.append(code)

    waiting = None
    if pending:
        code = max(pending, key=order.__getitem__)
        waiting = {"code": code, "at_ms": max(seen[code].values())}

    start = together if together is not None else (start if furthest >= 0 else None)
    if start is not None:
        times[START] = start
    if finish is not None:
        times[FINISH] = finish
    return {"start": start, "times": times, "finishes": finishes, "partner": partner, "waiting": waiting}


def main() -> None:
    """ให้เทสต์ของเว็บเรียก: รับ JSON {snapshot, reads, now_ms} ทาง stdin ตอบผลทาง stdout"""
    given = json.load(sys.stdin)
    reads = [Read(r["at_ms"], r["reader"], r["minor"], r["bib"], r["checkpoint"]) for r in given["reads"]]
    board = Board(given["snapshot"], sorted(reads, key=lambda r: r.at), given["now_ms"])
    json.dump({
        "rows": board.rows,
        "latest": board.latest(),
        "count": board.count,
        "unknown_minors": board.unknown_minors,
        "unmapped_readers": board.unmapped_readers,
        "cards": {str(c["id"]): board.card_state(c) for c in given["snapshot"]["cards"] if c["until_ms"] is None},
    }, sys.stdout)


if __name__ == "__main__":
    main()
