#!/usr/bin/env python3
"""ทดสอบการซ่อมตัวเองและสถานะเครื่องอ่านของ race_bridge ไม่แตะ Docker หรือเครื่องจริง: python3 -B test_bridge.py"""

from __future__ import annotations

import configparser
import http.server
import json
import logging
import tempfile
import threading
import time
import unittest
from pathlib import Path

import race_bridge
from race_bridge import Bridge
from race_repair import DEFAULT, Repair

logging.disable(logging.CRITICAL)
DB, APP = [name.strip() for name in DEFAULT.split(",")]


class FakeDocker:
    def __init__(self) -> None:
        self.now, self.state, self.restarted, self.error = 1000.0, {DB: "healthy", APP: "running"}, [], ""
        self.on_restart = lambda name: None

    def __call__(self, *args: str) -> tuple[bool, str]:
        if self.error:
            return False, self.error
        if args[0] == "inspect":
            return True, self.state[args[-1]]
        assert args[0] == "restart", args
        self.restarted.append(args[-1])
        self.on_restart(args[-1])
        return True, args[-1]

    def sleep(self, seconds: float) -> None:
        self.now += seconds

    def repair(self, names: str = DEFAULT) -> Repair:
        return Repair(names, self, lambda: self.now, self.sleep)


class RepairTest(unittest.TestCase):
    def setUp(self) -> None:
        self.docker = FakeDocker()
        self.repair = self.docker.repair()

    def bad_for(self, seconds: float) -> str:
        """503 ต่อเนื่อง ถามทุก 3 วินาทีเหมือนของจริง"""
        until, note = self.docker.now + seconds, ""
        while self.docker.now < until:
            note = self.repair.bad(lambda text: None)
            self.docker.now += 3
        return note

    def test_restarts_the_database_first_after_a_minute(self) -> None:
        self.assertIn("1 นาที", self.bad_for(57))
        self.assertEqual([], self.docker.restarted)
        self.assertIn("รีสตาร์ตให้แล้ว", self.bad_for(9))
        self.assertEqual([DB, APP], self.docker.restarted)
        self.assertIsNotNone(self.repair.last)

    def test_a_short_problem_is_left_alone(self) -> None:
        for _ in range(5):
            self.bad_for(50)
            self.repair.good()
        self.assertEqual([], self.docker.restarted)

    def test_a_database_that_is_still_recovering_gets_time(self) -> None:
        self.docker.state[DB] = "starting"
        self.assertIn("กำลังเริ่มทำงาน", self.bad_for(280))
        self.assertEqual([], self.docker.restarted)
        self.docker.state[DB] = "healthy"
        self.bad_for(15)
        self.assertEqual([DB, APP], self.docker.restarted)

    def test_a_database_that_never_recovers_is_restarted_too(self) -> None:
        self.docker.state[DB] = "unhealthy"
        self.docker.on_restart = lambda name: self.docker.state.update({DB: "healthy"})
        self.bad_for(330)
        self.assertEqual([DB, APP], self.docker.restarted)

    def test_it_stops_after_three_tries_and_starts_over_once_fixed(self) -> None:
        self.assertIn("3 ครั้งยังไม่หาย", self.bad_for(7200))
        self.assertEqual([DB, APP] * 3, self.docker.restarted)
        self.repair.good()
        self.bad_for(70)
        self.assertEqual([DB, APP] * 4, self.docker.restarted)

    def test_docker_not_ready_restarts_nothing_and_says_so(self) -> None:
        self.docker.error = "error during connect"
        self.assertIn("Docker Desktop", self.bad_for(200))
        self.docker.error = ""
        self.bad_for(35)
        self.assertEqual([DB, APP], self.docker.restarted)

    def test_it_can_be_switched_off_and_refuses_odd_names(self) -> None:
        self.repair = self.docker.repair("")
        self.bad_for(600)
        self.assertEqual([], self.docker.restarted)
        with self.assertRaises(SystemExit):
            self.docker.repair("db; rm -rf /")


class RaceProgram(http.server.BaseHTTPRequestHandler):
    """โปรแกรมแข่งจำลอง ตอบ 503 จนกว่าจะถูกรีสตาร์ต"""

    broken = True

    def do_GET(self) -> None:
        body = {"error": "อ่านฐานข้อมูลไม่สำเร็จ"} if self.broken else {"logs": []} if self.path.endswith("dashboard") else {"boards": [{"readerId": "A1", "lastSeenAt": int(time.time() * 1000)}]}
        raw = json.dumps(body).encode()
        self.send_response(503 if self.broken else 200)
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def log_message(self, *args: object) -> None:
        pass


class BridgeTest(unittest.TestCase):
    def setUp(self) -> None:
        RaceProgram.broken = True
        self.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), RaceProgram)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.folder = tempfile.TemporaryDirectory()
        self.bridge = self.make(f"http://127.0.0.1:{self.server.server_address[1]}")

    def tearDown(self) -> None:
        self.bridge.stop.set()
        self.server.shutdown()
        self.server.server_close()
        self.bridge.queue.db.close()
        self.bridge.field.db.close()
        self.folder.cleanup()

    def make(self, url: str, **api: str) -> Bridge:
        config = configparser.ConfigParser()
        config.read_dict({"mqtt": {"host": ""}, "web": {"url": "https://example.test/api", "token": "hrt_test"}, "api": {"url": url, **api}, "lan": {"enabled": "no"}})
        return Bridge(config, Path(self.folder.name))

    def message(self, topic: str, body: dict, retained: bool = False) -> None:
        name = topic.encode()
        self.bridge.receive(0x30 | retained, len(name).to_bytes(2, "big") + name + json.dumps(body).encode())

    def online(self) -> dict:
        return {r["code"]: r["online"] for r in self.bridge.system()["readers"]}

    def test_repairs_only_a_race_program_on_the_same_machine(self) -> None:
        self.assertEqual([DB, APP], self.bridge.repair.names)
        for bridge, names in ((self.make("http://10.1.13.90:18080"), []), (self.make("http://127.0.0.1:1", repair=""), []), (self.make("http://localhost:1", repair="a, b"), ["a", "b"])):
            self.assertEqual(names, bridge.repair.names)
            bridge.queue.db.close()
            bridge.field.db.close()

    def test_a_503_is_repaired_and_the_check_page_goes_green(self) -> None:
        docker = FakeDocker()
        docker.on_restart = lambda name: setattr(RaceProgram, "broken", RaceProgram.broken and name != APP)
        clock = time.monotonic
        # นาฬิกาเดินเร็ว 200 เท่า หนึ่งนาทีของการรอดูจึงจบในเสี้ยววินาที
        self.bridge.repair = Repair(DEFAULT, docker, lambda: clock() * 200, lambda s: None)
        every, race_bridge.PULL_EVERY = race_bridge.PULL_EVERY, 0.02
        self.addCleanup(setattr, race_bridge, "PULL_EVERY", every)
        source = lambda: self.bridge.system()["links"][1]
        threading.Thread(target=self.bridge.pull, daemon=True).start()
        until = time.time() + 1
        while "รอดู" not in source()["error"] and time.time() < until:
            time.sleep(0.005)
        self.assertIn("อ่านฐานข้อมูลของตัวเองไม่ได้", source()["error"])
        until = time.time() + 10
        while source()["error"] and time.time() < until:
            time.sleep(0.02)
        self.assertEqual("", source()["error"])
        self.assertEqual([DB, APP], docker.restarted)
        self.assertIn("รีสตาร์ตโปรแกรมแข่งให้ล่าสุด", source()["detail"])

    def test_a_reader_is_unknown_not_dead_while_the_race_program_is_down(self) -> None:
        self.bridge.links["source"] = "503"
        self.bridge.readers = {"A1": time.time() - 3600}
        self.assertEqual({"A1": None}, self.online())
        self.bridge.links["source"] = ""
        self.assertEqual({"A1": False}, self.online())

    def test_the_gateway_heartbeat_keeps_its_reader_online_without_cards(self) -> None:
        self.message("hyb/reader/B1/hit", {"r": "B1", "b": 3, "t": int((time.time() - 600) * 1000), "boot": 3661991170, "seq": 1})
        self.assertNotEqual(True, self.online()["B1"])
        self.message("hyb/gateway/hb", {"scanner": {"fresh": True, "boot": 99}})
        self.message("hyb/gateway/hb", {"scanner": {"fresh": False, "boot": 3661991170}})
        self.message("hyb/gateway/hb", {"scanner": {"fresh": True, "boot": 3661991170}}, retained=True)
        self.message("hyb/gateway/hb", {"up": 5})
        self.assertNotEqual(True, self.online()["B1"])
        self.message("hyb/gateway/hb", {"scanner": {"fresh": True, "boot": 3661991170}})
        self.assertEqual({"B1": True}, self.online())


if __name__ == "__main__":
    unittest.main()
