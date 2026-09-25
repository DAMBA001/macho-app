import io
import json
import socket
import unittest
from unittest import mock

import mikrotik_scanner as scanner


class FakeStream(io.BytesIO):
    def __init__(self, value=b""):
        super().__init__(value)
        self.channel = self
        self.timeout = None

    def settimeout(self, timeout):
        self.timeout = timeout


class FakeSocket:
    def close(self):
        return None


class FakeSsh:
    def __init__(self, responses=None):
        self.responses = responses or {}
        self.connected = False
        self.closed = False
        self.executed_commands = []

    def set_missing_host_key_policy(self, policy):
        return None

    def connect(self, **kwargs):
        self.connected = True

    def close(self):
        self.closed = True

    def exec_command(self, command, timeout=None):
        self.executed_commands.append(command)
        response = self.responses.get(command, (b"row=yes", b""))
        if isinstance(response, BaseException):
            raise response

        output, error = response
        return FakeStream(), FakeStream(output), FakeStream(error)


class OptionalCommandExecutionTest(unittest.TestCase):
    def specification(self, command="/ip neighbor print terse without-paging proplist=mac-address,address,identity,board,version,interface"):
        return {
            "command": command,
            "safe_fields": {
                "mac-address": "mac_address",
                "identity": "identity",
            },
        }

    def execute(self, response, command="/ip neighbor print terse without-paging proplist=mac-address,address,identity,board,version,interface"):
        ssh = FakeSsh({command: response})
        return scanner.execute_optional_command(ssh, "ip_neighbors", self.specification(command))

    def test_optional_source_success_projects_only_safe_fields(self):
        status, rows = self.execute((
            b"mac-address=AA:BB:CC:DD:EE:01 identity=edge-ap password=never-store token=never-store",
            b"",
        ))

        self.assertEqual("collected", status["status"])
        self.assertEqual(1, status["row_count"])
        self.assertEqual(
            [{"mac_address": "AA:BB:CC:DD:EE:01", "identity": "edge-ap"}],
            rows,
        )
        self.assertNotIn("password", json.dumps(rows).lower())
        self.assertNotIn("token", json.dumps(rows).lower())

    def test_optional_source_empty_result_is_not_failure(self):
        status, rows = self.execute((b"", b""))

        self.assertEqual("empty", status["status"])
        self.assertEqual([], rows)

    def test_unsupported_optional_source_is_explicit(self):
        status, rows = self.execute((b"", b"bad command name"))

        self.assertEqual("unsupported", status["status"])
        self.assertEqual("unsupported", status["error_category"])
        self.assertEqual([], rows)

    def test_permission_denied_optional_source_is_explicit(self):
        status, rows = self.execute((b"", b"not enough permissions"))

        self.assertEqual("denied", status["status"])
        self.assertEqual([], rows)

    def test_optional_source_timeout_is_non_fatal(self):
        status, rows = self.execute(socket.timeout("slow command"))

        self.assertEqual("timed_out", status["status"])
        self.assertEqual("timeout", status["error_category"])
        self.assertEqual([], rows)

    def test_optional_source_generic_error_is_explicit(self):
        status, rows = self.execute((b"", b"unexpected router response"))

        self.assertEqual("error", status["status"])
        self.assertEqual([], rows)

    def test_large_optional_output_is_rejected_without_persisting_it(self):
        oversized = b"mac-address=AA:BB:CC:DD:EE:01\n" * 5000
        status, rows = self.execute((oversized, b""))

        self.assertEqual("error", status["status"])
        self.assertEqual("output_limit", status["error_category"])
        self.assertEqual([], rows)

    def test_unsafe_optional_command_is_rejected_before_execution(self):
        ssh = FakeSsh()
        status, rows = scanner.execute_optional_command(
            ssh,
            "hotspot_active",
            self.specification("/ip hotspot active remove 0"),
        )

        self.assertEqual("error", status["status"])
        self.assertEqual("unsafe_command", status["error_category"])
        self.assertEqual([], rows)
        self.assertEqual([], ssh.executed_commands)

    def test_all_current_core_commands_are_approved(self):
        for command in scanner.READ_ONLY_COMMANDS.values():
            with self.subTest(command=command):
                self.assertTrue(scanner.is_safe_read_only_command(command))

    def test_known_optional_command_shapes_are_approved_without_enabling_them(self):
        self.assertEqual({}, scanner.OPTIONAL_READ_ONLY_COMMANDS)

        for command in scanner.APPROVED_OPTIONAL_READ_ONLY_COMMANDS:
            with self.subTest(command=command):
                self.assertTrue(scanner.is_safe_read_only_command(command))

    def test_chained_abbreviated_and_script_commands_are_rejected(self):
        unsafe_commands = (
            "/ip neighbor print terse; /ip firewall filter a chain=input action=accept",
            "/ip neighbor print terse ; /system reb",
            "/ip arp print terse;/system reboot",
            "/ip arp print terse\n/system reboot",
            "/ip arp print terse\r\n/system reboot",
            "/ip arp print terse [/system reboot]",
            "/ip arp print terse { /system reboot }",
            "/ip arp p terse",
            "/ip arp pr terse",
            "/ip arp print terse trailing-garbage",
            "/ip arp print terse  ",
            "/ip arp print file=arp-export",
            "/ip arp print follow",
            "/ip arp add address=192.0.2.1 mac-address=AA:BB:CC:DD:EE:FF",
        )

        for command in unsafe_commands:
            with self.subTest(command=command):
                self.assertFalse(scanner.is_safe_read_only_command(command))

    def test_execution_boundary_rejects_unsafe_command_before_ssh(self):
        ssh = FakeSsh()

        with self.assertRaisesRegex(scanner.UnsafeCommandError, "safety validation failed"):
            scanner.run_command(
                ssh,
                "/ip neighbor print terse; /ip firewall filter a chain=input action=accept",
            )

        self.assertEqual([], ssh.executed_commands)

    def test_invalid_configured_command_fails_before_network_activity(self):
        unsafe_commands = dict(scanner.READ_ONLY_COMMANDS)
        unsafe_commands["arp"] = "/ip arp print terse;/system reboot"

        with mock.patch.dict(scanner.READ_ONLY_COMMANDS, unsafe_commands, clear=True), \
                mock.patch.object(scanner.socket, "create_connection") as create_connection, \
                mock.patch.object(scanner.paramiko, "SSHClient") as ssh_client:
            result = scanner.scan_mikrotik("192.0.2.1", 22, "readonly", "testing")

        self.assertFalse(result["success"])
        self.assertEqual("command_validation", result["stage"])
        self.assertEqual("Scanner command safety validation failed.", result["error"])
        create_connection.assert_not_called()
        ssh_client.assert_not_called()

    def test_one_optional_failure_does_not_fail_complete_scan(self):
        successful = "/ip neighbor print terse without-paging proplist=mac-address,address,identity,board,version,interface"
        failing = "/ppp active print terse without-paging proplist=caller-id,address,service"
        ssh = FakeSsh({
            successful: (b"mac-address=AA:BB:CC:DD:EE:01 identity=edge-ap", b""),
            failing: (b"", b"not enough permissions"),
        })
        optional_commands = {
            "ip_neighbors": successful,
            "ppp_active": failing,
        }
        safe_fields = {
            "ip_neighbors": {"mac-address": "mac_address", "identity": "identity"},
            "ppp_active": {"caller-id": "caller_id", "service": "service"},
        }

        with mock.patch.dict(scanner.OPTIONAL_READ_ONLY_COMMANDS, optional_commands, clear=True), \
                mock.patch.dict(scanner.OPTIONAL_SAFE_FIELDS, safe_fields, clear=True), \
                mock.patch.object(scanner.socket, "create_connection", return_value=FakeSocket()), \
                mock.patch.object(scanner.paramiko, "SSHClient", return_value=ssh):
            result = scanner.scan_mikrotik("192.0.2.1", 22, "readonly", "testing")

        self.assertTrue(result["success"])
        self.assertEqual(scanner.EVIDENCE_SCHEMA_VERSION, result["evidence_schema_version"])
        self.assertEqual("collected", result["source_status"]["ip_neighbors"]["status"])
        self.assertEqual("denied", result["source_status"]["ppp_active"]["status"])
        self.assertEqual(1, len(result["evidence"]["ip_neighbors"]))
        self.assertNotIn("ppp_active", result["evidence"])

    def test_future_sources_default_to_not_collected(self):
        with mock.patch.dict(scanner.OPTIONAL_READ_ONLY_COMMANDS, {}, clear=True):
            statuses, evidence = scanner.collect_optional_sources(FakeSsh())

        self.assertEqual({}, evidence)
        self.assertEqual(
            set(scanner.OPTIONAL_SOURCE_NAMES),
            set(statuses),
        )
        self.assertTrue(all(item["status"] == "not_collected" for item in statuses.values()))


if __name__ == "__main__":
    unittest.main()
