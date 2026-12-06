#!/usr/bin/env python3
"""Exercise the private deployment; never print the API token or session IDs."""
import argparse
import json
import time
from pathlib import Path
from urllib.error import HTTPError
from urllib.request import Request, urlopen
from urllib.parse import quote

parser = argparse.ArgumentParser()
parser.add_argument("--url", default="http://127.0.0.1:4320")
parser.add_argument("--token-file", type=Path, default=Path(".secrets/api-token"))
args = parser.parse_args()
token = args.token_file.read_text().strip()
base = args.url.rstrip("/")

def call(method, path, data=None, *, auth=True, expected=200):
    # Do not turn the lifecycle smoke into an ingress stress test.
    time.sleep(0.11)
    headers = {"Accept": "application/json"}
    if auth:
        headers["Authorization"] = "Bearer " + token
    if data is not None:
        headers["Content-Type"] = "application/json"
    request = Request(base + path, headers=headers,
                      data=None if data is None else json.dumps(data).encode(), method=method)
    try:
        response = urlopen(request, timeout=10)
    except HTTPError as error:
        response = error
    with response:
        assert response.status == expected, (method, response.status, expected)
        payload = response.read()
        if response.headers.get_content_type() != "application/json":
            return None
        body = json.loads(payload)
        if expected >= 400 and "error" in body:
            assert body["error"]["details"]["trace_id"] == response.headers["X-Trace-Id"]
        return body

assert call("GET", "/healthz", auth=False)["status"] == "ok"
assert call("POST", "/execkernel/session/start", {"flow": "demo-flow"}, auth=False, expected=401)["error"]["code"] == "EK-API-003"
for path in ["/internal/metrics", "/deploy/runtime.php", "/vendor/autoload.php"]:
    call("GET", path, expected=404)
for flow in ["../composer.lock", "/etc/passwd", "unknown-flow"]:
    assert call("POST", "/execkernel/graph/inspect", {"flow": flow}, expected=404)["error"]["code"] == "EK-API-004"
graph = call("POST", "/execkernel/graph/inspect", {"flow": "complex-demo"})
assert (len(graph["nodes"]), len(graph["edges"])) == (12, 17)
for flow, path, terminal in [
    ("demo-flow", [10], 2),
    ("complex-demo", [110, 210, 410, 710, 1010], 12),
    (2001, [120, 320, 620, 910, 1110], 12),
]:
    session = call("POST", "/execkernel/session/start", {"flow": flow})
    sid = session["session_id"]
    encoded = quote(sid, safe="")
    endpoint = "/execkernel/sessions/" + encoded + "/status"
    try:
        assert call("GET", endpoint)["node_status"] == "active"
        for edge in path:
            result = call("POST", "/execkernel/session/next", {"session_id": sid, "edge_id": edge})
        assert result["payload"]["type"] == "terminal"
        status = call("GET", endpoint)
        assert status["node_status"] == "terminal" and status["current_node"] == terminal
        assert call("POST", "/execkernel/session/resume", {"session_id": sid})["payload"]["type"] == "terminal"
    finally:
        assert call("DELETE", "/execkernel/session/" + encoded)["deleted"] is True
    assert call("DELETE", "/execkernel/session/" + encoded)["deleted"] is True
    assert call("GET", endpoint, expected=404)["error"]["code"] == "EK-SESSION-001"
    assert call("POST", "/execkernel/session/resume", {"session_id": sid}, expected=404)["error"]["code"] == "EK-SESSION-001"
    print("Lifecycle verified:", flow)
print("Private deployment smoke: OK")
