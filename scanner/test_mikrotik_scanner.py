import io
import json
import logging
import socket
import threading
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


HOST_KEY = scanner.paramiko.ECDSAKey.generate()
OTHER_HOST_KEY = scanner.paramiko.ECDSAKey.generate()


class FakeSsh:
    def __init__(self, responses=None, host_key=HOST_KEY):
        self.responses = responses or {}
        self.connected = False
        self.closed = False
        self.executed_commands = []
        self.host_key = host_key
        self.policy = None

    def set_missing_host_key_policy(self, policy):
        self.policy = policy

    def connect(self, **kwargs):
        self.policy.missing_host_key(self, kwargs["hostname"], self.host_key)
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
    def specification(self, command="/ip neighbor print terse without-paging proplist=mac-address,address,identity,interface,interface-name,platform,board,version,discovered-by,system-caps,system-caps-enabled,running"):
        return {
            "command": command,
            "safe_fields": {
                "mac-address": "mac_address",
                "identity": "identity",
            },
        }

    def execute(self, response, command="/ip neighbor print terse without-paging proplist=mac-address,address,identity,interface,interface-name,platform,board,version,discovered-by,system-caps,system-caps-enabled,running"):
        ssh = FakeSsh({command: response})
        return scanner.execute_optional_command(ssh, "ip_neighbors", self.specification(command))

    def execute_source(self, source, response):
        command = scanner.OPTIONAL_READ_ONLY_COMMANDS[source]
        specification = {
            "command": command,
            "safe_fields": scanner.OPTIONAL_SAFE_FIELDS[source],
        }
        ssh = FakeSsh({command: response})
        return scanner.execute_optional_command(ssh, source, specification)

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

    def test_sprint_51_enables_four_subscriber_sources_and_ip_neighbor(self):
        self.assertEqual(
            {"hotspot_active", "hotspot_hosts", "hotspot_ip_bindings", "ppp_active", "ip_neighbors"},
            set(scanner.OPTIONAL_READ_ONLY_COMMANDS),
        )

        for command in scanner.OPTIONAL_READ_ONLY_COMMANDS.values():
            with self.subTest(command=command):
                self.assertTrue(scanner.is_safe_read_only_command(command))

    def test_hotspot_active_projects_safe_fields_normalizes_mac_and_skips_malformed_row(self):
        status, rows = self.execute_source("hotspot_active", (
            b'mac-address=02-50-00-00-00-01 address=192.0.2.10 server=hs login-by=cookie user=private comment=private\n'
            b'mac-address="unterminated address=192.0.2.99',
            b"",
        ))

        self.assertEqual("collected", status["status"])
        self.assertEqual([{
            "mac_address": "02:50:00:00:00:01",
            "address": "192.0.2.10",
            "server": "hs",
            "login_by": "cookie",
        }], rows)

    def test_hotspot_active_empty_is_distinct_from_failure(self):
        status, rows = self.execute_source("hotspot_active", (b"", b""))

        self.assertEqual("empty", status["status"])
        self.assertEqual([], rows)

    def test_hotspot_host_preserves_context_without_authentication_assumption(self):
        status, rows = self.execute_source("hotspot_hosts", (
            b"mac-address=0250.0000.0002 address=192.0.2.11 to-address=192.0.2.11 server=hs bridge-port=ether3 user=private",
            b"",
        ))

        self.assertEqual("collected", status["status"])
        self.assertEqual("02:50:00:00:00:02", rows[0]["mac_address"])
        self.assertNotIn("user", rows[0])

    def test_ip_binding_types_are_preserved_and_duplicate_rows_are_removed(self):
        line = b"mac-address=02:50:00:00:00:03 address=192.0.2.12 type=bypassed disabled=false comment=private"
        status, rows = self.execute_source("hotspot_ip_bindings", (line + b"\n" + line, b""))

        self.assertEqual("collected", status["status"])
        self.assertEqual(1, status["row_count"])
        self.assertEqual("bypassed", rows[0]["type"])
        self.assertNotIn("comment", rows[0])

    def test_ppp_active_keeps_safe_rows_but_indexes_only_valid_pppoe_mac(self):
        status, rows = self.execute_source("ppp_active", (
            b"service=pppoe caller-id=02-50-00-00-00-04 address=198.51.100.10 name=private password=private\n"
            b"service=pppoe caller-id=not-a-mac address=198.51.100.11 name=private\n"
            b"service=l2tp caller-id=203.0.113.25 address=198.51.100.12 name=private",
            b"",
        ))
        index = scanner.build_mac_evidence({"ppp_active": rows})

        self.assertEqual("collected", status["status"])
        self.assertEqual(3, len(rows))
        self.assertTrue(index["02:50:00:00:00:04"]["pppoe_active"])
        self.assertEqual(1, len(index))
        self.assertTrue(all("name" not in row and "password" not in row for row in rows))

    def test_mac_evidence_combines_sources_without_classifying_devices(self):
        evidence = {
            "hotspot_active": [{"mac_address": "02:50:00:00:00:01"}],
            "hotspot_hosts": [{"mac_address": "02-50-00-00-00-01"}],
            "hotspot_ip_bindings": [
                {"mac_address": "0250.0000.0001", "type": "regular"},
                {"mac_address": "02:50:00:00:00:01", "type": "bypassed"},
                {"mac_address": "02:50:00:00:00:01", "type": "regular"},
            ],
            "ppp_active": [{"service": "pppoe", "caller_id": "02:50:00:00:00:01"}],
        }

        index = scanner.build_mac_evidence(evidence)

        self.assertEqual({
            "hotspot_active": True,
            "hotspot_host": True,
            "hotspot_ip_binding_types": ["bypassed", "regular"],
            "pppoe_active": True,
        }, index["02:50:00:00:00:01"])
        self.assertNotIn("device_category", index["02:50:00:00:00:01"])
        self.assertNotIn("confidence_score", index["02:50:00:00:00:01"])

    def test_mac_normalization_accepts_local_addresses_and_rejects_malformed_values(self):
        self.assertEqual("02:50:00:00:00:01", scanner.normalize_mac("02-50-00-00-00-01"))
        self.assertEqual("02:50:00:00:00:01", scanner.normalize_mac("0250.0000.0001"))
        self.assertIsNone(scanner.normalize_mac("02:50-00:00:00:01"))
        self.assertIsNone(scanner.normalize_mac("192.0.2.10"))

    def test_ip_neighbor_projects_documented_fields_and_builds_normalized_index(self):
        command = scanner.OPTIONAL_READ_ONLY_COMMANDS["ip_neighbors"]
        line = (
            b"mac-address=10-20-30-40-50-60 address=192.0.2.21 identity=edge-router "
            b"interface=ether3 interface-name=uplink platform=MikroTik board=MockBoard version=7.20 "
            b"discovered-by=lldp,mndp system-caps=bridge,router system-caps-enabled=router "
            b"running=CAPsMAN software-id=private comment=private"
        )
        ssh = FakeSsh({command: (line + b"\n" + line, b"")})

        statuses, evidence = scanner.collect_optional_sources(ssh)
        neighbor_index = scanner.build_neighbor_evidence(evidence["ip_neighbors"])

        self.assertEqual("collected", statuses["ip_neighbors"]["status"])
        self.assertEqual(1, statuses["ip_neighbors"]["row_count"])
        self.assertEqual("10:20:30:40:50:60", evidence["ip_neighbors"][0]["mac_address"])
        self.assertEqual("MikroTik", evidence["ip_neighbors"][0]["platform"])
        self.assertEqual("MockBoard", evidence["ip_neighbors"][0]["board"])
        self.assertEqual("7.20", evidence["ip_neighbors"][0]["version"])
        self.assertNotIn("software_id", evidence["ip_neighbors"][0])
        self.assertNotIn("comment", evidence["ip_neighbors"][0])
        self.assertEqual(["lldp", "mndp"], neighbor_index["10:20:30:40:50:60"]["discovered_by"])
        self.assertEqual(["bridge", "router"], neighbor_index["10:20:30:40:50:60"]["system_caps"])
        self.assertEqual(["router"], neighbor_index["10:20:30:40:50:60"]["system_caps_enabled"])

    def test_ip_neighbor_excludes_malformed_mac_without_inventing_one_from_ip(self):
        status, rows = self.execute_source("ip_neighbors", (
            b"mac-address=10:20-30:40:50:60 address=192.0.2.22 identity=malformed",
            b"",
        ))

        self.assertEqual("collected", status["status"])
        self.assertNotIn("mac_address", rows[0])
        self.assertEqual({}, scanner.build_neighbor_evidence(rows))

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
            result = scanner.scan_mikrotik("192.0.2.1", 22, "readonly", "testing", allow_new_host_key=True)

        self.assertFalse(result["success"])
        self.assertEqual("command_validation", result["stage"])
        self.assertEqual("Scanner command safety validation failed.", result["error"])
        create_connection.assert_not_called()
        ssh_client.assert_not_called()

    def test_one_optional_failure_does_not_fail_complete_scan(self):
        successful = "/ip neighbor print terse without-paging proplist=mac-address,address,identity,interface,interface-name,platform,board,version,discovered-by,system-caps,system-caps-enabled,running"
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
            result = scanner.scan_mikrotik("192.0.2.1", 22, "readonly", "testing", allow_new_host_key=True)

        self.assertTrue(result["success"])
        self.assertEqual(scanner.EVIDENCE_SCHEMA_VERSION, result["evidence_schema_version"])
        self.assertEqual("collected", result["source_status"]["ip_neighbors"]["status"])
        self.assertEqual("denied", result["source_status"]["ppp_active"]["status"])
        self.assertEqual(1, len(result["evidence"]["ip_neighbors"]))
        self.assertNotIn("ppp_active", result["evidence"])

    def test_enabled_sources_keep_distinct_failures_and_complete_scan(self):
        ssh = FakeSsh({
            scanner.OPTIONAL_READ_ONLY_COMMANDS["hotspot_active"]: socket.timeout("slow command"),
            scanner.OPTIONAL_READ_ONLY_COMMANDS["hotspot_hosts"]: (b"", b"bad command name"),
            scanner.OPTIONAL_READ_ONLY_COMMANDS["hotspot_ip_bindings"]: (b"", b"not enough permissions"),
            scanner.OPTIONAL_READ_ONLY_COMMANDS["ppp_active"]: (b"", b"unexpected router response"),
            scanner.OPTIONAL_READ_ONLY_COMMANDS["ip_neighbors"]: (b"", b""),
        })

        with mock.patch.object(scanner.socket, "create_connection", return_value=FakeSocket()), \
                mock.patch.object(scanner.paramiko, "SSHClient", return_value=ssh):
            result = scanner.scan_mikrotik("192.0.2.1", 22, "readonly", "testing", allow_new_host_key=True)

        self.assertTrue(result["success"])
        self.assertEqual("timed_out", result["source_status"]["hotspot_active"]["status"])
        self.assertEqual("unsupported", result["source_status"]["hotspot_hosts"]["status"])
        self.assertEqual("denied", result["source_status"]["hotspot_ip_bindings"]["status"])
        self.assertEqual("error", result["source_status"]["ppp_active"]["status"])
        self.assertEqual("empty", result["source_status"]["ip_neighbors"]["status"])
        self.assertEqual({"ip_neighbors": []}, result["evidence"])
        self.assertEqual({}, result["mac_evidence"])

    def test_future_sources_default_to_not_collected(self):
        with mock.patch.dict(scanner.OPTIONAL_READ_ONLY_COMMANDS, {}, clear=True):
            statuses, evidence = scanner.collect_optional_sources(FakeSsh())

        self.assertEqual({}, evidence)
        self.assertEqual(
            set(scanner.OPTIONAL_SOURCE_NAMES),
            set(statuses),
        )
        self.assertTrue(all(item["status"] == "not_collected" for item in statuses.values()))


class FakeSshServer(scanner.paramiko.ServerInterface):
    def __init__(self, host_key):
        logging.getLogger("paramiko").setLevel(logging.CRITICAL)
        self.host_key = host_key
        self.passwords = []
        self.executed = threading.Event()
        self.listener = socket.socket()
        self.listener.bind(("127.0.0.1", 0))
        self.listener.listen(5)
        self.port = self.listener.getsockname()[1]
        self.thread = threading.Thread(target=self.serve, daemon=True)
        self.thread.start()

    def serve(self):
        while True:
            try:
                client, _ = self.listener.accept()
            except OSError:
                return
            self.executed.clear()
            transport = scanner.paramiko.Transport(client)
            transport.add_server_key(self.host_key)
            try:
                transport.start_server(server=self)
                channel = transport.accept(5)
                if channel is not None and self.executed.wait(5):
                    channel.sendall(b"name: edge\n")
                    channel.send_exit_status(0)
                    channel.close()
                transport.join(5)
            except (EOFError, OSError, scanner.paramiko.SSHException):
                pass
            finally:
                transport.close()

    def stop(self):
        self.listener.close()

    def get_allowed_auths(self, username):
        return "password"

    def check_auth_password(self, username, password):
        self.passwords.append(password)
        return scanner.paramiko.AUTH_SUCCESSFUL

    def check_channel_request(self, kind, chanid):
        return scanner.paramiko.OPEN_SUCCEEDED

    def check_channel_exec_request(self, channel, command):
        self.executed.set()
        return True


class HostKeyPinningTest(unittest.TestCase):
    def server(self, host_key=HOST_KEY):
        server = FakeSshServer(host_key)
        self.addCleanup(server.stop)
        return server

    def test_missing_pin_is_refused_before_connecting(self):
        with mock.patch.object(scanner.socket, "create_connection") as create_connection:
            result = scanner.scan_mikrotik("192.0.2.1", 22, "readonly", "testing")

        self.assertFalse(result["success"])
        self.assertEqual("host_key", result["stage"])
        create_connection.assert_not_called()

    def test_invalid_pin_is_refused_before_connecting(self):
        with mock.patch.object(scanner.socket, "create_connection") as create_connection:
            result = scanner.scan_mikrotik("192.0.2.1", 22, "readonly", "testing", host_key="ssh-ed25519 AAAA")

        self.assertFalse(result["success"])
        self.assertEqual("host_key", result["stage"])
        create_connection.assert_not_called()

    def test_first_connection_reports_observed_key(self):
        server = self.server()
        result = scanner.scan_mikrotik("127.0.0.1", server.port, "readonly", "testing", mode="probe", allow_new_host_key=True)

        self.assertTrue(result["success"], result["error"])
        self.assertEqual(scanner.format_host_key(HOST_KEY), result["host_key"])
        self.assertNotIn("username", result["connection"])

    def test_matching_pin_connects(self):
        server = self.server()
        pinned = scanner.format_host_key(HOST_KEY)
        result = scanner.scan_mikrotik("127.0.0.1", server.port, "readonly", "testing", mode="probe", host_key=pinned)

        self.assertTrue(result["success"], result["error"])
        self.assertEqual(["testing"], server.passwords)

    def test_mismatched_pin_never_sends_credentials(self):
        server = self.server(OTHER_HOST_KEY)
        pinned = scanner.format_host_key(HOST_KEY)
        result = scanner.scan_mikrotik("127.0.0.1", server.port, "readonly", "testing", mode="probe", host_key=pinned)

        self.assertFalse(result["success"])
        self.assertEqual("host_key", result["stage"])
        self.assertIn("mismatch", result["error"])
        self.assertIsNone(result["host_key"])
        self.assertEqual([], server.passwords)

    def test_rsa_pin_connects(self):
        rsa_key = scanner.paramiko.RSAKey.generate(2048)
        server = self.server(rsa_key)
        result = scanner.scan_mikrotik(
            "127.0.0.1", server.port, "readonly", "testing", mode="probe", host_key=scanner.format_host_key(rsa_key)
        )

        self.assertTrue(result["success"], result["error"])


if __name__ == "__main__":
    unittest.main()
