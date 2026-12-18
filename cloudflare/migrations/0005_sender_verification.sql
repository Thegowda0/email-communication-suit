CREATE TABLE IF NOT EXISTS sender_domains (
  domain TEXT PRIMARY KEY COLLATE NOCASE,
  provider_status TEXT NOT NULL DEFAULT 'pending_dns'
    CHECK (provider_status IN ('pending_dns','verified','unknown','failed')),
  last_checked_at TEXT,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_sender_domains_status ON sender_domains(provider_status);
