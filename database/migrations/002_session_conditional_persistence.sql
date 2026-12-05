-- Preserve the immutable release migration. Copy payloads without rewriting history or types.
CREATE TABLE execkernel_sessions_v2 (
    session_id TEXT NOT NULL PRIMARY KEY,
    flow_id INTEGER NULL,
    current_node_id INTEGER NOT NULL,
    payload_json TEXT NOT NULL,
    lang TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    last_transition_at INTEGER NOT NULL,
    write_version TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
    signature TEXT NULL
);
INSERT INTO execkernel_sessions_v2
    (session_id, flow_id, current_node_id, payload_json, lang, created_at, updated_at, last_transition_at)
SELECT session_id, flow_id, current_node_id, payload_json, lang, created_at, updated_at, last_transition_at
FROM execkernel_sessions;
DROP TABLE execkernel_sessions;
ALTER TABLE execkernel_sessions_v2 RENAME TO execkernel_sessions;
