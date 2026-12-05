#!/usr/bin/env bash
set -euo pipefail

: "${EXECKERNEL_BASE_URL:?Set EXECKERNEL_BASE_URL}"
: "${EXECKERNEL_API_TOKEN:?Set EXECKERNEL_API_TOKEN}"
LANG_CODE="${EXECKERNEL_LANG:-en}"
BASE_URL="${EXECKERNEL_BASE_URL%/}"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

request() {
    local method="$1" path="$2" output="$3" body="$4"
    local args=(
        --fail-with-body --silent --show-error
        --request "$method" "$BASE_URL$path"
        --header "Authorization: Bearer $EXECKERNEL_API_TOKEN"
        --header "Content-Type: application/json"
        --output "$output"
    )
    if [[ -n "$body" ]]; then
        args+=(--data "$body")
    fi
    if ! curl "${args[@]}"; then
        cat "$output" >&2
        return 1
    fi
}

request POST /execkernel/graph/inspect "$WORK/inspect.json" \
    '{"flow":"learning-path"}'

START_BODY="$(python3 - "$LANG_CODE" <<'PY'
import json, sys
print(json.dumps({
    "flow": "learning-path",
    "lang": sys.argv[1],
    "context": {"practiceEnabled": True},
}))
PY
)"
request POST /execkernel/session/start "$WORK/start.json" "$START_BODY"

SESSION_ID="$(python3 - "$WORK/start.json" <<'PY'
import json, sys
with open(sys.argv[1]) as source:
    print(json.load(source)["session_id"])
PY
)"
printf 'Session: %s\n' "$SESSION_ID" >&2

CHOICE_BODY="$(python3 - "$SESSION_ID" <<'PY'
import json, sys
print(json.dumps({"session_id": sys.argv[1], "edge_id": 101}))
PY
)"
request POST /execkernel/session/next "$WORK/next.json" "$CHOICE_BODY"

RESUME_BODY="$(python3 - "$SESSION_ID" <<'PY'
import json, sys
print(json.dumps({"session_id": sys.argv[1]}))
PY
)"
request POST /execkernel/session/resume "$WORK/resume.json" "$RESUME_BODY"
request GET "/execkernel/sessions/$SESSION_ID/status" "$WORK/status.json" ""

# Delete only after the interaction is complete.
request DELETE "/execkernel/session/$SESSION_ID" "$WORK/delete.json" ""

python3 - "$WORK" <<'PY'
import json, sys
from pathlib import Path

directory = Path(sys.argv[1])

def read(name):
    return json.loads((directory / (name + ".json")).read_text())

def view(response):
    payload = response["payload"]
    result = {
        "sessionId": response["session_id"],
        "nodeId": response["state"]["current_node"],
        "title": payload["title"],
    }
    if payload["type"] == "node":
        return result | {
            "kind": "choices",
            "choices": [{
                "edgeId": edge["id"],
                "label": edge["labels"][0]["text"],
                "enabled": edge["enabled"],
            } for edge in payload["edges"]],
        }

    outputs = payload["outputs"]
    return result | {
        "kind": "result",
        "messages": [
            item["content"] for item in outputs if item["type"] == "content"
        ],
        "links": [{
            "url": item["url"],
            "label": item["label"] or item["url"],
        } for item in outputs if item["type"] == "url"],
        "redirect": next((
            item["url"] for item in outputs if item["type"] == "redirect"
        ), None),
    }

status = read("status")
print(json.dumps({
    "choices": view(read("start")),
    "result": view(read("next")),
    "resumedView": view(read("resume")),
    "status": {
        "currentNode": status["current_node"],
        "nodeStatus": status["node_status"],
    },
    "deleted": read("delete")["deleted"],
}, ensure_ascii=False, indent=2))
PY
