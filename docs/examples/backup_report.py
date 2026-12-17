"""Send a single run event from an existing backup script."""

import argparse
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


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("event_type", choices=("started", "succeeded", "failed"))
    parser.add_argument("run_id", type=uuid.UUID)
    parser.add_argument("--scheduled-for")
    parser.add_argument("--size-file", help="Backup file whose size is reported with a succeeded event.")
    args = parser.parse_args()

    origin = os.environ.get("INFRA_MONITOR_ORIGIN", "")
    token = os.environ.get("INFRA_MONITOR_BACKUP_TOKEN", "")
    host = re.fullmatch(r"https://([a-z0-9.-]+\.[a-z][a-z0-9-]*)/?", origin, re.IGNORECASE)
    if not host or not re.fullmatch(r"[a-f0-9]{64}", token) or args.run_id.version != 4:
        print("Set the monitor HTTPS origin, backup token and a valid run UUID.", file=sys.stderr)
        return 1

    report = {
        "schema_version": 1,
        "event_id": str(uuid.uuid4()),
        "run_id": str(args.run_id),
        "event_type": args.event_type,
        "observed_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "scheduled_for": args.scheduled_for,
    }
    if args.size_file and args.event_type == "succeeded":
        try:
            report["size_bytes"] = os.stat(args.size_file).st_size
        except OSError:
            print("Backup file not found, so no size is reported.", file=sys.stderr)
    body = json.dumps(report).encode("ascii")
    headers = {
        "Authorization": "Bearer " + token,
        "Content-Type": "application/json",
        "Accept": "application/json",
    }

    context = ssl.create_default_context()
    for attempt in range(2):
        connection = http.client.HTTPSConnection(host[1], timeout=3, context=context)
        try:
            connection.request("POST", "/api/v1/backup-events", body, headers)
            with connection.getresponse() as response:
                if response.status in (200, 201):
                    return 0
                if response.status < 500:
                    print(f"Backup report refused (HTTP {response.status}).", file=sys.stderr)
                    return 1
        except ssl.SSLCertVerificationError:
            print("Monitor TLS verification failed.", file=sys.stderr)
            return 1
        except (OSError, http.client.HTTPException):
            pass
        finally:
            connection.close()
        if attempt == 0:
            time.sleep(random.uniform(0.2, 0.4))

    print("Backup report delivery failed.", file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main())
