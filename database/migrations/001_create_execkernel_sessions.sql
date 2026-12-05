CREATE TABLE execkernel_sessions (
    session_id TEXT PRIMARY KEY,
    flow_id INTEGER NOT NULL,
    current_node_id INTEGER NOT NULL,
    payload_json TEXT NOT NULL,
    lang TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    last_transition_at INTEGER NOT NULL
);
