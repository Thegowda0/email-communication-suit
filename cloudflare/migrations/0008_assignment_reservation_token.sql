ALTER TABLE agent_presence ADD COLUMN reservation_token TEXT;
CREATE UNIQUE INDEX IF NOT EXISTS idx_agent_presence_reservation_token
  ON agent_presence(reservation_token)
  WHERE reservation_token IS NOT NULL;
