"""Collect and submit a single Linux host report."""

import http.client
import json
import os
import random
import re
import ssl
import sys
import time
import uuid
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urlsplit

VERSION = "0.5.0"
REPORT_PATH = "/api/v1/server-reports"
CGROUP_ROOT = Path("/sys/fs/cgroup/system.slice")
# Written every minute by the root-owned infra-monitor-containers timer: one "name id" pair per line.
CONTAINER_LIST = Path("/run/infra-monitor-containers")
UNIT_PATTERN = re.compile(
    r"[A-Za-z0-9:_.@-]{1,93}\.(?:service|scope)|docker:[A-Za-z0-9][A-Za-z0-9_.-]{0,62}"
)
CONTAINER_ID = re.compile(r"[a-f0-9]{64}")
# CPU is the average since the previous run, so the counters of that run are kept here.
CPU_STATE_NAME = "cpu"
# The services the owner registered in the dashboard, remembered from the monitor's last reply.
SERVICES_STATE_NAME = "services"
CPU_MIN_SECONDS = 20
CPU_MAX_SECONDS = 600
MAX_SERVICES = 20


def basis_points(used, total):
    if total <= 0 or not 0 <= used <= total:
        return None
    return round(10_000 * used / total)


def cpu_counters():
    with open("/proc/stat", encoding="ascii") as stat:
        label, *counters = stat.readline().split()
    if label != "cpu" or len(counters) < 8:
        raise ValueError("CPU counters unavailable")
    # Guest time already contributes to user/nice counters.
    values = list(map(int, counters[:8]))
    return sum(values), values[3] + values[4]


def cpu_sample(seconds):
    total_before, idle_before = cpu_counters()
    time.sleep(seconds)
    total_after, idle_after = cpu_counters()
    total = total_after - total_before
    return basis_points(total - (idle_after - idle_before), total)


def cpu_usage(state_directory=None):
    """CPU use averaged over the time since the previous run, so a one-minute timer reports the whole minute.

    A quarter-second snapshot swings between 0% and 100% on an idle host. The first run, a reboot or a
    run far from the previous one falls back to a one-second sample. The counters are kept in the
    state directory the systemd unit provides.
    """
    directory = state_directory or os.environ.get("STATE_DIRECTORY")
    if not directory:
        return cpu_sample(1)

    path = Path(directory) / CPU_STATE_NAME
    total, idle = cpu_counters()
    now = time.time()
    try:
        before_total, before_idle, before_time = (float(part) for part in path.read_text(encoding="ascii").split())
    except (OSError, ValueError):
        before_total = None
    try:
        temporary = path.with_name(path.name + ".tmp")
        temporary.write_text(f"{total} {idle} {now}", encoding="ascii")
        temporary.replace(path)
    except OSError:
        pass

    elapsed = now - before_time if before_total is not None else 0
    if before_total is None or not CPU_MIN_SECONDS <= elapsed <= CPU_MAX_SECONDS or total <= before_total:
        return cpu_sample(1)

    delta = total - before_total
    return basis_points(delta - (idle - before_idle), delta)


def memory_usage():
    values = {}
    with open("/proc/meminfo", encoding="ascii") as meminfo:
        for line in meminfo:
            name, value = line.split(":", 1)
            if name in {"MemTotal", "MemAvailable"}:
                values[name] = int(value.split()[0])
    total = values["MemTotal"]
    return basis_points(total - values["MemAvailable"], total)


def disk_usage():
    stats = os.statvfs("/")
    used = stats.f_blocks - stats.f_bfree
    return basis_points(used, used + stats.f_bavail)


def state_file(name):
    directory = os.environ.get("STATE_DIRECTORY")
    return Path(directory) / name if directory else None


def remembered_services():
    """The names the monitor sent in its last reply, or none when there is no state or it is unreadable."""
    path = state_file(SERVICES_STATE_NAME)
    if path is None:
        return []
    try:
        names = json.loads(path.read_text(encoding="ascii"))
    except (OSError, ValueError):
        return []
    return [name for name in names if isinstance(name, str)] if isinstance(names, list) else []


def remember_services(names):
    """Keep only well-formed names from the monitor's reply, so a bad reply can never reach the file."""
    path = state_file(SERVICES_STATE_NAME)
    if path is None or not isinstance(names, list):
        return
    valid = tracked_units(",".join(name for name in names if isinstance(name, str)))
    try:
        temporary = path.with_name(path.name + ".tmp")
        temporary.write_text(json.dumps(valid), encoding="ascii")
        temporary.replace(path)
    except OSError:
        pass


def tracked_units(setting):
    """The unit names the owner asked this agent to follow, from a comma-separated setting."""
    units = []
    for name in (part.strip() for part in setting.split(",")):
        if not name or name in units:
            continue
        if UNIT_PATTERN.fullmatch(name) and len(units) < MAX_SERVICES:
            units.append(name)
        else:
            print("Ignoring an invalid or surplus tracked service name.", file=sys.stderr)
    return units


def container_scope(name):
    """The cgroup scope of a running container by name, None when it is not running, False when unknown."""
    try:
        with CONTAINER_LIST.open(encoding="ascii") as listing:
            for line in listing:
                parts = line.split()
                if len(parts) == 2 and parts[0] == name:
                    return f"docker-{parts[1]}.scope" if CONTAINER_ID.fullmatch(parts[1]) else False
    except (OSError, ValueError):
        return False
    return None


def service_usage(unit):
    """Cumulative CPU microseconds and current memory bytes of a unit, from its readable cgroup files.

    A unit that is not running has no cgroup directory and gives (None, None). Returns False when
    the files cannot be read, so the service is left out instead of looking stopped.
    """
    directory = CGROUP_ROOT / unit
    if unit.startswith("docker:"):
        scope = container_scope(unit[len("docker:"):])
        if scope is False:
            return False
        if scope is None:
            return None, None
        directory = CGROUP_ROOT / scope
    try:
        with (directory / "cpu.stat").open(encoding="ascii") as stat:
            cpu = next(int(line.split()[1]) for line in stat if line.startswith("usage_usec "))
        with (directory / "memory.current").open(encoding="ascii") as current:
            memory = int(current.read(32))
    except FileNotFoundError:
        return None, None
    except (OSError, ValueError, StopIteration):
        return False
    return cpu, memory


def collect_services(units):
    services = []
    for unit in units:
        usage = service_usage(unit)
        if usage is not False:
            services.append({"name": unit, "cpu_usec": usage[0], "memory_bytes": usage[1]})
    return services


def collect_report(units=()):
    resources = {}
    denied = []
    for name, collector in (
        ("cpu", cpu_usage), ("memory", memory_usage), ("disk", disk_usage),
    ):
        try:
            resources[name] = collector()
        except PermissionError:
            denied.append(name)
            resources[name] = None
        except (OSError, ValueError, KeyError):
            resources[name] = None
    report = {
        "schema_version": 1,
        "report_id": str(uuid.uuid4()),
        "observed_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "agent_version": VERSION,
        "resources": resources,
        "permission_denied": denied,
    }
    if units:
        report["services"] = collect_services(units)
    return report


def endpoint_host(endpoint):
    if not re.fullmatch(r"https://[A-Za-z0-9.-]+/?", endpoint):
        raise ValueError("Expected an HTTPS origin on the standard port")
    host = urlsplit(endpoint).hostname
    labels = host.split(".") if host else []
    if len(labels) < 2 or not labels[-1][0:1].isalpha() or any(
        not re.fullmatch(r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?", label)
        for label in labels
    ):
        raise ValueError("Expected a DNS hostname")
    return host


def parse_reply(reply):
    """The monitor's JSON reply as a dict that is always truthy, so success stays easy to test."""
    result = {"accepted": True}
    try:
        data = json.loads(reply)
    except ValueError:
        return result
    if isinstance(data, dict):
        result.update(data)
    return result


def send_report(host, token, report):
    body = json.dumps(report).encode("ascii")
    headers = {
        "Authorization": "Bearer " + token,
        "Accept": "application/json",
        "Content-Type": "application/json",
    }
    context = ssl.create_default_context()
    for attempt in range(3):
        connection = http.client.HTTPSConnection(host, timeout=5, context=context)
        try:
            connection.request("POST", REPORT_PATH, body=body, headers=headers)
            with connection.getresponse() as response:
                status = response.status
                reply = response.read(8192) if status in (200, 201) else b""
            if status in (200, 201):
                return parse_reply(reply)
            if status < 500 and status not in (408, 425):
                print(f"Report refused (HTTP {status}).", file=sys.stderr)
                return False
        except ssl.SSLCertVerificationError:
            print("Monitor TLS verification failed.", file=sys.stderr)
            return False
        except (OSError, http.client.HTTPException):
            pass
        finally:
            connection.close()
        if attempt < 2:
            time.sleep(2**attempt + random.uniform(0, 0.5))
    print("Report unavailable after three attempts.", file=sys.stderr)
    return False


def main():
    try:
        host = endpoint_host(os.environ["MONITOR_ORIGIN"])
        directory = Path(os.environ["CREDENTIALS_DIRECTORY"])
        with (directory / "agent-token").open(encoding="ascii") as credential:
            token = credential.read(128).strip()
        if not re.fullmatch(r"[a-f0-9]{64}", token):
            raise ValueError("Invalid credential")
    except (KeyError, ValueError, OSError):
        print("Agent origin or protected credential is unavailable or invalid.", file=sys.stderr)
        return 1
    # The dashboard's list comes first, so it is never cut off by the limit; the settings file adds to it.
    units = tracked_units(",".join([*remembered_services(), os.environ.get("TRACKED_SERVICES", "")]))
    result = send_report(host, token, collect_report(units))
    if not result:
        return 1
    if "services" in result:
        remember_services(result["services"])
    return 0


if __name__ == "__main__":
    sys.exit(main())
