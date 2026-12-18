import tempfile
import unittest
from pathlib import Path
from unittest.mock import MagicMock, patch

import monitoring_agent as agent


class AgentTests(unittest.TestCase):
    def test_permission_failure_retains_other_measurements(self):
        with (
            patch.object(agent, "cpu_usage", return_value=123),
            patch.object(agent, "memory_usage", side_effect=PermissionError),
            patch.object(agent, "disk_usage", return_value=567),
        ):
            report = agent.collect_report()
        self.assertEqual(report["resources"], {"cpu": 123, "memory": None, "disk": 567})
        self.assertEqual(report["permission_denied"], ["memory"])

    def test_cpu_is_the_average_since_the_previous_run(self):
        with tempfile.TemporaryDirectory() as state, patch.object(agent, "cpu_sample", return_value=-1) as snapshot:
            counters = iter([(1000, 900), (7000, 6600)])
            moments = iter([1000.0, 1060.0])
            with patch.object(agent, "cpu_counters", side_effect=lambda: next(counters)), patch.object(agent.time, "time", side_effect=lambda: next(moments)):
                self.assertEqual(agent.cpu_usage(state), -1)  # first run: no earlier counters
                # 6000 ticks passed and 300 of them were busy: 5%
                self.assertEqual(agent.cpu_usage(state), 500)
            self.assertEqual(snapshot.call_count, 1)

    def test_cpu_falls_back_to_a_sample_after_a_reboot_or_a_long_gap_or_without_a_state_directory(self):
        with tempfile.TemporaryDirectory() as state, patch.object(agent, "cpu_sample", return_value=-1) as snapshot:
            (Path(state) / "cpu").write_text("9000 8000 1000")
            with patch.object(agent, "cpu_counters", return_value=(500, 400)), patch.object(agent.time, "time", return_value=1060.0):
                self.assertEqual(agent.cpu_usage(state), -1)  # counters went backwards
            (Path(state) / "cpu").write_text("100 50 1000")
            with patch.object(agent, "cpu_counters", return_value=(900, 800)), patch.object(agent.time, "time", return_value=5000.0):
                self.assertEqual(agent.cpu_usage(state), -1)  # last run too long ago
            with patch.dict(agent.os.environ, {}, clear=True):
                self.assertEqual(agent.cpu_usage(), -1)
            self.assertEqual(snapshot.call_count, 3)

    def test_the_dashboard_list_is_remembered_and_comes_first(self):
        with tempfile.TemporaryDirectory() as state, patch.dict(agent.os.environ, {"STATE_DIRECTORY": state}):
            self.assertEqual(agent.remembered_services(), [])
            agent.remember_services(["docker:web-1", "bad name", "../x.service", "nginx.service", 7])
            self.assertEqual(agent.remembered_services(), ["docker:web-1", "nginx.service"])
            agent.remember_services("not a list")
            self.assertEqual(agent.remembered_services(), ["docker:web-1", "nginx.service"])
            (Path(state) / "services").write_text("{broken")
            self.assertEqual(agent.remembered_services(), [])
        with patch.dict(agent.os.environ, {}, clear=True):
            agent.remember_services(["nginx.service"])
            self.assertEqual(agent.remembered_services(), [])

    def test_a_reply_is_always_truthy_and_carries_the_services(self):
        self.assertEqual(agent.parse_reply(b'{"accepted":true,"services":["a.service"]}'), {"accepted": True, "services": ["a.service"]})
        self.assertEqual(agent.parse_reply(b"not json"), {"accepted": True})
        self.assertEqual(agent.parse_reply(b"[1]"), {"accepted": True})

    @patch.object(agent.http.client, "HTTPSConnection")
    def test_send_report_returns_the_reply(self, create_connection):
        response = MagicMock(status=201)
        response.read.return_value = b'{"accepted":true,"services":["a.service"]}'
        create_connection.return_value.getresponse.return_value.__enter__.return_value = response
        self.assertEqual(agent.send_report("monitor.example", "fixture", {}), {"accepted": True, "services": ["a.service"]})

    def test_endpoint_disallows_non_https_credentials_and_paths(self):
        self.assertEqual(agent.endpoint_host("https://monitor.example/"), "monitor.example")
        for url in (
            "http://monitor.example", "https://user@monitor.example",
            "https://monitor.example/internal", "https://monitor.example:8443",
            "https://monitor.example?secret=value",
        ):
            with self.subTest(url=url), self.assertRaises(ValueError):
                agent.endpoint_host(url)

    @patch.object(agent.time, "sleep")
    @patch.object(agent.http.client, "HTTPSConnection")
    def test_retries_use_the_same_payload_and_are_bounded(self, create_connection, sleep):
        connection = create_connection.return_value
        connection.request.side_effect = OSError
        self.assertFalse(agent.send_report("monitor.example", "fixture", {"report_id": "fixture"}))
        self.assertEqual(connection.request.call_count, 3)
        self.assertEqual(connection.close.call_count, 3)
        self.assertEqual(sleep.call_count, 2)
        self.assertTrue(all(call == connection.request.call_args for call in connection.request.call_args_list))

    @patch.object(agent.http.client, "HTTPSConnection")
    def test_never_follows_redirects(self, create_connection):
        response = MagicMock(status=302)
        connection = create_connection.return_value
        connection.getresponse.return_value.__enter__.return_value = response
        self.assertFalse(agent.send_report("monitor.example", "fixture", {}))
        create_connection.assert_called_once()

    def test_tracked_units_keeps_valid_names_once_and_within_the_limit(self):
        names = ",".join(["nginx.service", " nginx.service", "bad name", "../x.service", "php8.3-fpm.service", "docker.socket"])
        self.assertEqual(agent.tracked_units(names), ["nginx.service", "php8.3-fpm.service"])
        many = ",".join(f"s{i}.service" for i in range(30))
        self.assertEqual(len(agent.tracked_units(many)), agent.MAX_SERVICES)
        self.assertEqual(agent.tracked_units(""), [])

    def test_service_usage_reads_cgroup_files_and_distinguishes_missing_from_unreadable(self):
        with tempfile.TemporaryDirectory() as root, patch.object(agent, "CGROUP_ROOT", Path(root)):
            running = Path(root) / "nginx.service"
            running.mkdir()
            (running / "cpu.stat").write_text("usage_usec 123456\nuser_usec 100\nsystem_usec 23\n")
            (running / "memory.current").write_text("4096\n")
            broken = Path(root) / "broken.service"
            broken.mkdir()
            (broken / "cpu.stat").write_text("nothing useful\n")
            (broken / "memory.current").write_text("1\n")

            self.assertEqual(agent.service_usage("nginx.service"), (123456, 4096))
            self.assertEqual(agent.service_usage("stopped.service"), (None, None))
            self.assertIs(agent.service_usage("broken.service"), False)
            self.assertEqual(
                agent.collect_services(["nginx.service", "stopped.service", "broken.service"]),
                [
                    {"name": "nginx.service", "cpu_usec": 123456, "memory_bytes": 4096},
                    {"name": "stopped.service", "cpu_usec": None, "memory_bytes": None},
                ],
            )

    def test_containers_resolve_by_name_through_the_root_written_list(self):
        identifier = "a" * 64
        with tempfile.TemporaryDirectory() as root, patch.object(agent, "CGROUP_ROOT", Path(root)):
            listing = Path(root) / "containers"
            listing.write_text(f"web-1 {identifier}\nbad-1 not-an-id\n")
            scope = Path(root) / f"docker-{identifier}.scope"
            scope.mkdir()
            (scope / "cpu.stat").write_text("usage_usec 77\n")
            (scope / "memory.current").write_text("2048\n")
            with patch.object(agent, "CONTAINER_LIST", listing):
                self.assertEqual(agent.service_usage("docker:web-1"), (77, 2048))
                self.assertEqual(agent.service_usage("docker:gone-1"), (None, None))
                self.assertIs(agent.service_usage("docker:bad-1"), False)
            with patch.object(agent, "CONTAINER_LIST", Path(root) / "missing"):
                self.assertIs(agent.service_usage("docker:web-1"), False)

    def test_tracked_units_accepts_container_names(self):
        self.assertEqual(
            agent.tracked_units("docker:web-1,docker:,docker:-x,docker:a b,nginx.service"),
            ["docker:web-1", "nginx.service"],
        )

    def test_report_has_services_only_when_units_are_tracked(self):
        with (
            patch.object(agent, "cpu_usage", return_value=1),
            patch.object(agent, "memory_usage", return_value=2),
            patch.object(agent, "disk_usage", return_value=3),
            patch.object(agent, "collect_services", return_value=[{"name": "a.service", "cpu_usec": 1, "memory_bytes": 2}]),
        ):
            self.assertNotIn("services", agent.collect_report())
            self.assertEqual(len(agent.collect_report(["a.service"])["services"]), 1)


if __name__ == "__main__":
    unittest.main()
