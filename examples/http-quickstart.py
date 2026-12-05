#!/usr/bin/env python3
"""Run the bundled demo graph through an authenticated HTTP service."""
import argparse
import json
from pathlib import Path
from urllib.parse import quote
from urllib.request import Request, urlopen

parser = argparse.ArgumentParser()
parser.add_argument("--url", default="http://127.0.0.1:14320")
parser.add_argument("--token-file", type=Path, default=Path(".secrets/api-token"))
args = parser.parse_args()
token = args.token_file.read_text().strip()
base = args.url.rstrip("/")


def call(method, path, data=None):
    headers = {"Accept": "application/json", "Authorization": "Bearer " + token}
    if data is not None:
        headers["Content-Type"] = "application/json"
    request = Request(
        base + path, data=None if data is None else json.dumps(data).encode(),
        headers=headers, method=method,
    )
    with urlopen(request, timeout=10) as response:
        return json.load(response)


session = call("POST", "/execkernel/session/start", {"flow": "demo-flow"})
sid = session["session_id"]
encoded = quote(sid, safe="")
try:
    result = call("POST", "/execkernel/session/next", {"session_id": sid, "edge_id": 10})
    status = call("GET", "/execkernel/sessions/" + encoded + "/status")
    resumed = call("POST", "/execkernel/session/resume", {"session_id": sid})
    if (result["payload"]["type"] != "terminal"
            or status["node_status"] != "terminal"
            or status["current_node"] != 2
            or resumed["payload"]["type"] != "terminal"):
        raise RuntimeError("Unexpected execution result")
    print("Terminal node: 2")
finally:
    call("DELETE", "/execkernel/session/" + encoded)
