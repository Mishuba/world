"""Detha: starter script, run once per request by the Python service.

Input:  ?arg=... values arrive as command-line arguments,
        a POST body arrives on stdin.
Output: whatever is printed is sent back as the HTTP response.
"""
import json
import sys
from datetime import datetime, timezone


def read_body():
    if sys.stdin.isatty():  # run by hand with nothing piped in
        return ""
    return sys.stdin.read().strip()


def parse_body(body):
    """Return parsed JSON if possible, otherwise the raw text."""
    if not body:
        return None
    try:
        return json.loads(body)
    except json.JSONDecodeError:
        return body


def main():
    response = {
        "service": "Detha",
        "status": "ok",
        "time": datetime.now(timezone.utc).isoformat(),
        "args": sys.argv[1:],
        "body": parse_body(read_body()),
    }
    print(json.dumps(response, indent=2))


if __name__ == "__main__":
    main()
