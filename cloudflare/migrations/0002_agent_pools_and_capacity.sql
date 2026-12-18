CREATE TABLE IF NOT EXISTS agent_pools (
  pool_key TEXT PRIMARY KEY,
  name TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'active',
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS agent_pool_members (
  pool_key TEXT NOT NULL REFERENCES agent_pools(pool_key) ON DELETE CASCADE,
  agent_id TEXT NOT NULL,
  eligible INTEGER NOT NULL DEFAULT 1 CHECK (eligible IN (0,1)),
  PRIMARY KEY (pool_key, agent_id)
);

ALTER TABLE agent_presence ADD COLUMN max_open_threads INTEGER NOT NULL DEFAULT 0;
