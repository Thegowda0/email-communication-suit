CREATE INDEX IF NOT EXISTS idx_team_members_agent_eligible ON team_members(agent_id, eligible);
CREATE INDEX IF NOT EXISTS idx_pool_members_agent_eligible ON agent_pool_members(agent_id, eligible);
CREATE INDEX IF NOT EXISTS idx_agent_presence_capacity ON agent_presence(available, open_thread_count, max_open_threads);
