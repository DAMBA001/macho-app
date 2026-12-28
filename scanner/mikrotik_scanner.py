import argparse
import base64
import binascii
import hmac
import json
import re
import shlex
import socket
import sys
import time

try:
    import paramiko
except ImportError:
    print(json.dumps({
        "success": False,
        "error": "Paramiko is not installed. Run: pip install paramiko",
        "stage": "import"
    }))
    sys.exit(1)


READ_ONLY_COMMANDS = {
    "resource": "/system resource print",
    "interfaces": "/interface print terse",
    "bridges": "/interface bridge print terse",
    "bridge_ports": "/interface bridge port print terse",
    "bridge_hosts": "/interface bridge host print terse",
    "ip_addresses": "/ip address print terse",
    "arp": "/ip arp print terse",
    "dhcp_leases": "/ip dhcp-server lease print terse",
    "identity": "/system identity print",
}

OPTIONAL_READ_ONLY_COMMANDS = {
    "hotspot_active": "/ip hotspot active print terse without-paging proplist=mac-address,address,server,login-by",
    "hotspot_hosts": "/ip hotspot host print terse without-paging proplist=mac-address,address,to-address,server,bridge-port",
    "hotspot_ip_bindings": "/ip hotspot ip-binding print terse without-paging proplist=mac-address,address,to-address,server,type,disabled",
    "ppp_active": "/ppp active print terse without-paging proplist=caller-id,address,service",
    "ip_neighbors": "/ip neighbor print terse without-paging proplist=mac-address,address,identity,interface,interface-name,platform,board,version,discovered-by,system-caps,system-caps-enabled,running",
}

OPTIONAL_SAFE_FIELDS = {
    "hotspot_active": {
        "mac-address": "mac_address",
        "address": "address",
        "server": "server",
        "login-by": "login_by",
    },
    "hotspot_hosts": {
        "mac-address": "mac_address",
        "address": "address",
        "to-address": "to_address",
        "server": "server",
        "bridge-port": "bridge_port",
    },
    "hotspot_ip_bindings": {
        "mac-address": "mac_address",
        "address": "address",
        "to-address": "to_address",
        "server": "server",
        "type": "type",
        "disabled": "disabled",
    },
    "ppp_active": {
        "caller-id": "caller_id",
        "address": "address",
        "service": "service",
    },
    "ip_neighbors": {
        "mac-address": "mac_address",
        "address": "address",
        "identity": "identity",
        "interface": "interface",
        "interface-name": "interface_name",
        "platform": "platform",
        "board": "board",
        "version": "version",
        "discovered-by": "discovered_by",
        "system-caps": "system_caps",
        "system-caps-enabled": "system_caps_enabled",
        "running": "running",
    },
}

EVIDENCE_SCHEMA_VERSION = 1
OPTIONAL_SOURCE_NAMES = (
    "hotspot_active",
    "hotspot_hosts",
    "hotspot_ip_bindings",
    "ppp_active",
    "ip_neighbors",
)
SOURCE_STATUS_KEYS = {
    "arp": "arp_entries",
}
ALLOWED_SOURCE_STATUSES = {
    "collected",
    "empty",
    "unsupported",
    "denied",
    "timed_out",
    "error",
    "not_collected",
}
APPROVED_OPTIONAL_READ_ONLY_COMMANDS = frozenset({
    "/ip hotspot active print terse without-paging proplist=mac-address,address,server,login-by",
    "/ip hotspot host print terse without-paging proplist=mac-address,address,to-address,server,bridge-port",
    "/ip hotspot ip-binding print terse without-paging proplist=mac-address,address,to-address,server,type,disabled",
    "/ppp active print terse without-paging proplist=caller-id,address,service",
    "/ip neighbor print terse without-paging proplist=mac-address,address,identity,interface,interface-name,platform,board,version,discovered-by,system-caps,system-caps-enabled,running",
})
APPROVED_READ_ONLY_COMMANDS = frozenset(READ_ONLY_COMMANDS.values()) | APPROVED_OPTIONAL_READ_ONLY_COMMANDS
CORE_COMMAND_TIMEOUT_SECONDS = 15
OPTIONAL_COMMAND_TIMEOUT_SECONDS = 8
CORE_MAX_OUTPUT_BYTES = 1024 * 1024
OPTIONAL_MAX_OUTPUT_BYTES = 128 * 1024
MAX_OPTIONAL_ROWS = 2000


class OutputLimitExceeded(RuntimeError):
    pass


class UnsafeCommandError(RuntimeError):
    pass


class HostKeyError(RuntimeError):
    pass


HOST_KEY_TYPES = (
    "ssh-ed25519",
    "ecdsa-sha2-nistp256",
    "ecdsa-sha2-nistp384",
    "ecdsa-sha2-nistp521",
    "ssh-rsa",
    "ssh-dss",
)
HOST_KEY_ALGORITHMS = HOST_KEY_TYPES + ("rsa-sha2-256", "rsa-sha2-512")


def normalize_host_key(value):
    parts = str(value or "").split()
    if len(parts) < 2 or parts[0] not in HOST_KEY_TYPES:
        raise HostKeyError("Pinned SSH host key is invalid.")

    try:
        blob = base64.b64decode(parts[1], validate=True)
    except (binascii.Error, ValueError):
        raise HostKeyError("Pinned SSH host key is invalid.")

    length = int.from_bytes(blob[:4], "big") if len(blob) >= 4 else 0
    if blob[4:4 + length] != parts[0].encode("ascii") or len(blob) <= 4 + length:
        raise HostKeyError("Pinned SSH host key is invalid.")

    return f"{parts[0]} {base64.b64encode(blob).decode('ascii')}"


def format_host_key(key):
    return normalize_host_key(f"{key.get_name()} {key.get_base64()}")


def disabled_host_key_algorithms(pinned_host_key):
    if pinned_host_key is None:
        return None

    key_type = pinned_host_key.split()[0]
    allowed = {key_type}
    if key_type == "ssh-rsa":
        allowed |= {"rsa-sha2-256", "rsa-sha2-512"}

    return {"keys": [name for name in HOST_KEY_ALGORITHMS if name not in allowed]}


class PinnedHostKeyPolicy(paramiko.MissingHostKeyPolicy):
    """Checks the server host key during key exchange, before credentials are sent."""

    def __init__(self, pinned_host_key=None):
        self.pinned_host_key = pinned_host_key
        self.observed_host_key = None

    def missing_host_key(self, client, hostname, key):
        observed = format_host_key(key)

        if self.pinned_host_key is not None and not hmac.compare_digest(observed, self.pinned_host_key):
            raise HostKeyError("SSH host key mismatch. The router presented a different host key.")

        self.observed_host_key = observed


def redact_sensitive_text(value):
    text = str(value or "")
    patterns = (
        r"(?i)\b(password|passwd|secret|token|credential|api[-_]?key|private[-_]?key)"
        r"(\s*[=:]\s*)(\"[^\"]*\"|'[^']*'|\S+)",
        r"(?i)--password(?:-stdin)?\s+\S+",
    )

    text = re.sub(patterns[0], r"\1\2[redacted]", text)
    text = re.sub(patterns[1], "--password [redacted]", text)
    return text.strip()


def is_safe_read_only_command(command):
    return isinstance(command, str) and command in APPROVED_READ_ONLY_COMMANDS


def read_bounded(stream, max_output_bytes):
    payload = stream.read(max_output_bytes + 1)
    truncated = len(payload) > max_output_bytes
    payload = payload[:max_output_bytes]
    return payload.decode("utf-8", errors="ignore").strip(), truncated


def run_command(ssh, command, timeout=CORE_COMMAND_TIMEOUT_SECONDS, max_output_bytes=CORE_MAX_OUTPUT_BYTES):
    if not is_safe_read_only_command(command):
        raise UnsafeCommandError("Scanner command safety validation failed.")

    stdin, stdout, stderr = ssh.exec_command(command, timeout=timeout)

    for stream in (stdout, stderr):
        channel = getattr(stream, "channel", None)
        if channel is not None and hasattr(channel, "settimeout"):
            channel.settimeout(timeout)

    output, output_truncated = read_bounded(stdout, max_output_bytes)
    error, error_truncated = read_bounded(stderr, max_output_bytes)
    return output, redact_sensitive_text(error), output_truncated or error_truncated


def row_count(output):
    return len([line for line in str(output or "").splitlines() if line.strip()])


def error_category(error):
    lower = str(error or "").lower()

    if any(value in lower for value in ("permission denied", "not enough permissions", "not permitted", "access denied")):
        return "denied"

    if any(value in lower for value in ("bad command name", "no such command", "unknown command", "expected end of command")):
        return "unsupported"

    return "error"


def source_status(status, rows=0, duration_ms=0, category=None):
    normalized_status = status if status in ALLOWED_SOURCE_STATUSES else "error"
    result = {
        "status": normalized_status,
        "row_count": max(0, int(rows)),
        "duration_ms": max(0, int(duration_ms)),
    }

    if category:
        result["error_category"] = str(category)

    return result


def normalize_mac(value):
    candidate = str(value or "").strip()

    if re.fullmatch(r"[0-9A-Fa-f]{12}", candidate):
        hex_value = candidate
    elif re.fullmatch(r"[0-9A-Fa-f]{2}([:-])(?:[0-9A-Fa-f]{2}\1){4}[0-9A-Fa-f]{2}", candidate):
        hex_value = re.sub(r"[:-]", "", candidate)
    elif re.fullmatch(r"[0-9A-Fa-f]{4}(?:\.[0-9A-Fa-f]{4}){2}", candidate):
        hex_value = candidate.replace(".", "")
    else:
        return None

    return ":".join(hex_value[index:index + 2] for index in range(0, 12, 2)).upper()


def sanitize_terse_rows(output, safe_fields):
    rows = []
    seen = set()

    for line in str(output or "").splitlines():
        if not line.strip():
            continue

        row = {}
        try:
            tokens = shlex.split(line, posix=True)
        except ValueError:
            continue

        for token in tokens:
            if "=" not in token:
                continue

            key, value = token.split("=", 1)
            output_key = safe_fields.get(key)
            if output_key:
                row[output_key] = value

        if "mac_address" in row:
            normalized_mac = normalize_mac(row["mac_address"])
            if normalized_mac:
                row["mac_address"] = normalized_mac
            else:
                del row["mac_address"]

        row_key = tuple(sorted(row.items()))
        if row and row_key not in seen:
            rows.append(row)
            seen.add(row_key)

        if len(rows) >= MAX_OPTIONAL_ROWS:
            break

    return rows


def build_mac_evidence(evidence):
    index = {}

    def entry_for(mac):
        return index.setdefault(mac, {
            "hotspot_active": False,
            "hotspot_host": False,
            "hotspot_ip_binding_types": [],
            "pppoe_active": False,
        })

    for row in evidence.get("hotspot_active", []):
        mac = normalize_mac(row.get("mac_address"))
        if mac:
            entry_for(mac)["hotspot_active"] = True

    for row in evidence.get("hotspot_hosts", []):
        mac = normalize_mac(row.get("mac_address"))
        if mac:
            entry_for(mac)["hotspot_host"] = True

    for row in evidence.get("hotspot_ip_bindings", []):
        mac = normalize_mac(row.get("mac_address"))
        if not mac:
            continue

        binding_type = str(row.get("type") or "").strip()
        if binding_type and binding_type not in entry_for(mac)["hotspot_ip_binding_types"]:
            entry_for(mac)["hotspot_ip_binding_types"].append(binding_type)

    for row in evidence.get("ppp_active", []):
        if str(row.get("service") or "").strip().lower() != "pppoe":
            continue

        mac = normalize_mac(row.get("caller_id"))
        if mac:
            entry_for(mac)["pppoe_active"] = True

    for item in index.values():
        item["hotspot_ip_binding_types"].sort()

    return dict(sorted(index.items()))


def build_neighbor_evidence(rows):
    index = {}
    scalar_fields = {
        "address": "addresses",
        "identity": "identities",
        "interface": "interfaces",
        "interface_name": "interface_names",
        "platform": "platforms",
        "board": "boards",
        "version": "versions",
    }
    list_fields = ("discovered_by", "system_caps", "system_caps_enabled", "running")

    for row in rows:
        mac = normalize_mac(row.get("mac_address"))
        if not mac:
            continue

        item = index.setdefault(mac, {})

        for field, output_field in scalar_fields.items():
            value = str(row.get(field) or "").strip()
            if not value:
                continue

            values = item.setdefault(output_field, [])
            if value not in values:
                values.append(value)

        for field in list_fields:
            values = item.setdefault(field, [])
            for value in str(row.get(field) or "").split(","):
                normalized = value.strip()
                if normalized and normalized not in values:
                    values.append(normalized)

    for item in index.values():
        for values in item.values():
            values.sort()

    return dict(sorted(index.items()))


def execute_optional_command(ssh, source, specification):
    command = str(specification.get("command", ""))
    safe_fields = specification.get("safe_fields", {})
    started = time.monotonic()

    if not is_safe_read_only_command(command):
        return source_status("error", category="unsafe_command"), []

    try:
        output, error, output_truncated = run_command(
            ssh,
            command,
            timeout=OPTIONAL_COMMAND_TIMEOUT_SECONDS,
            max_output_bytes=OPTIONAL_MAX_OUTPUT_BYTES,
        )
    except (socket.timeout, TimeoutError):
        duration_ms = int((time.monotonic() - started) * 1000)
        return source_status("timed_out", duration_ms=duration_ms, category="timeout"), []
    except Exception:
        duration_ms = int((time.monotonic() - started) * 1000)
        return source_status("error", duration_ms=duration_ms, category="command_error"), []

    duration_ms = int((time.monotonic() - started) * 1000)

    if output_truncated:
        return source_status("error", duration_ms=duration_ms, category="output_limit"), []

    if error:
        category = error_category(error)
        return source_status(category, duration_ms=duration_ms, category=category), []

    if not output.strip():
        return source_status("empty", duration_ms=duration_ms), []

    rows = sanitize_terse_rows(output, safe_fields)

    if row_count(output) > MAX_OPTIONAL_ROWS:
        return source_status("error", duration_ms=duration_ms, category="row_limit"), []

    return source_status("collected", rows=len(rows), duration_ms=duration_ms), rows


def collect_optional_sources(ssh):
    statuses = {
        source: source_status("not_collected")
        for source in OPTIONAL_SOURCE_NAMES
    }
    evidence = {}

    for source, command in OPTIONAL_READ_ONLY_COMMANDS.items():
        specification = {
            "command": command,
            "safe_fields": OPTIONAL_SAFE_FIELDS.get(source, {}),
        }
        status, rows = execute_optional_command(ssh, source, specification)
        statuses[source] = status

        if status["status"] in {"collected", "empty"}:
            evidence[source] = rows

    return statuses, evidence


def scan_mikrotik(host, port, username, password, mode="full", host_key=None, allow_new_host_key=False):
    started = time.time()

    result = {
        "success": False,
        "error": None,
        "stage": "starting",
        "connection": {
            "host": host,
            "port": port,
        },
        "host_key": None,
        "mode": mode,
        "evidence_schema_version": EVIDENCE_SCHEMA_VERSION,
        "source_status": {
            SOURCE_STATUS_KEYS.get(source, source): source_status("not_collected")
            for source in READ_ONLY_COMMANDS
        } | {
            source: source_status("not_collected")
            for source in OPTIONAL_SOURCE_NAMES
        },
        "evidence": {},
        "mac_evidence": {},
        "neighbor_evidence": {},
        "raw": {},
        "summary": {
            "router_identity": None,
            "resource_read": False,
            "interfaces_read": False,
            "bridges_read": False,
            "bridge_ports_read": False,
            "bridge_hosts_read": False,
            "ip_addresses_read": False,
            "dhcp_leases_read": False,
            "arp_read": False,
        },
        "duration_ms": None,
    }

    commands = READ_ONLY_COMMANDS if mode == "full" else {
        "identity": READ_ONLY_COMMANDS["identity"],
    }
    commands_to_validate = list(commands.values())

    if mode == "full":
        commands_to_validate.extend(OPTIONAL_READ_ONLY_COMMANDS.values())

    if any(not is_safe_read_only_command(command) for command in commands_to_validate):
        result["error"] = "Scanner command safety validation failed."
        result["stage"] = "command_validation"
        result["duration_ms"] = int((time.time() - started) * 1000)
        return result

    ssh = None

    try:
        result["stage"] = "host_key"

        pinned_host_key = normalize_host_key(host_key) if host_key is not None else None
        if pinned_host_key is None and not allow_new_host_key:
            raise HostKeyError("A pinned SSH host key is required.")

        policy = PinnedHostKeyPolicy(pinned_host_key)

        result["stage"] = "tcp_check"

        sock = socket.create_connection((host, port), timeout=8)
        sock.close()

        result["stage"] = "ssh_connect"

        ssh = paramiko.SSHClient()
        ssh.set_missing_host_key_policy(policy)

        ssh.connect(
            disabled_algorithms=disabled_host_key_algorithms(pinned_host_key),
            hostname=host,
            port=port,
            username=username,
            password=password,
            timeout=12,
            banner_timeout=12,
            auth_timeout=12,
            look_for_keys=False,
            allow_agent=False,
        )

        if policy.observed_host_key is None:
            raise HostKeyError("SSH host key was not verified.")

        result["host_key"] = policy.observed_host_key

        result["stage"] = "read_commands"

        for key, command in commands.items():
            command_started = time.monotonic()
            output, error, output_truncated = run_command(ssh, command)
            command_duration_ms = int((time.monotonic() - command_started) * 1000)

            if output_truncated:
                result["source_status"][SOURCE_STATUS_KEYS.get(key, key)] = source_status(
                    "error",
                    duration_ms=command_duration_ms,
                    category="output_limit",
                )
                raise OutputLimitExceeded(f"Output limit exceeded for required source: {key}")

            status = "collected" if output else "empty"
            category = None
            if error:
                status = error_category(error)
                category = status

            result["source_status"][SOURCE_STATUS_KEYS.get(key, key)] = source_status(
                status,
                rows=row_count(output),
                duration_ms=command_duration_ms,
                category=category,
            )

            result["raw"][key] = {
                "command": command,
                "output": output,
                "error": error,
            }

            if key == "identity" and output:
                result["summary"]["router_identity"] = output

            if key == "resource" and output:
                result["summary"]["resource_read"] = True

            if key == "interfaces" and output:
                result["summary"]["interfaces_read"] = True

            if key == "bridges" and output:
                result["summary"]["bridges_read"] = True

            if key == "bridge_ports" and output:
                result["summary"]["bridge_ports_read"] = True

            if key == "bridge_hosts" and output:
                result["summary"]["bridge_hosts_read"] = True

            if key == "ip_addresses" and output:
                result["summary"]["ip_addresses_read"] = True

            if key == "dhcp_leases" and output:
                result["summary"]["dhcp_leases_read"] = True

            if key == "arp" and output:
                result["summary"]["arp_read"] = True

        if mode == "full":
            optional_statuses, evidence = collect_optional_sources(ssh)
            result["source_status"].update(optional_statuses)
            result["evidence"] = evidence
            result["mac_evidence"] = build_mac_evidence(evidence)
            result["neighbor_evidence"] = build_neighbor_evidence(evidence.get("ip_neighbors", []))

        ssh.close()

        result["success"] = True
        result["stage"] = "completed"

    except HostKeyError as e:
        result["stage"] = "host_key"
        result["host_key"] = None
        result["error"] = str(e)
    except socket.timeout:
        result["error"] = "TCP connection timed out. Check MikroTik IP, port, network, or VPN."
    except ConnectionRefusedError:
        result["error"] = "Connection refused. SSH may be disabled or wrong port."
    except paramiko.AuthenticationException:
        result["error"] = "Authentication failed. Check MikroTik username/password."
    except paramiko.SSHException as e:
        result["error"] = f"SSH error: {redact_sensitive_text(e)}"
    except OutputLimitExceeded as e:
        result["error"] = redact_sensitive_text(e)
    except Exception as e:
        result["error"] = f"Unexpected error: {redact_sensitive_text(e)}"
    finally:
        if ssh is not None and not result["success"]:
            try:
                ssh.close()
            except Exception:
                pass
        if password and len(password) >= 4 and result["error"]:
            result["error"] = result["error"].replace(password, "[redacted]")
        result["duration_ms"] = int((time.time() - started) * 1000)

    return result


def main():
    parser = argparse.ArgumentParser(description="MACHO APP MikroTik read-only scanner")
    parser.add_argument("--host", required=True)
    parser.add_argument("--port", required=True, type=int)
    parser.add_argument("--username", required=True)
    parser.add_argument("--password-stdin", action="store_true")
    parser.add_argument("--mode", choices=["full", "probe"], default="full")
    parser.add_argument("--host-key", default=None)
    parser.add_argument("--allow-new-host-key", action="store_true")

    args = parser.parse_args()
    password = sys.stdin.read().rstrip("\r\n") if args.password_stdin else None

    if password is None:
        print(json.dumps({
            "success": False,
            "error": "Password must be provided through stdin.",
            "stage": "arguments"
        }))
        sys.exit(1)

    result = scan_mikrotik(
        host=args.host,
        port=args.port,
        username=args.username,
        password=password,
        mode=args.mode,
        host_key=args.host_key,
        allow_new_host_key=args.allow_new_host_key,
    )

    print(json.dumps(result))


if __name__ == "__main__":
    main()
