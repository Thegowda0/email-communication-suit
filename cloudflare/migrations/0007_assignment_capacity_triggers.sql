-- Keep the workload counter aligned with canonical open/pending threads.
-- Assignment reservations increment the counter before claiming; the thread
-- trigger reconciles it immediately after the claim. Status/assignee changes
-- and deletes also keep capacity accurate.
CREATE TRIGGER IF NOT EXISTS hccs_threads_capacity_insert
AFTER INSERT ON email_threads
WHEN NEW.assigned_agent_id IS NOT NULL
BEGIN
  UPDATE agent_presence
  SET open_thread_count = (
    SELECT COUNT(*) FROM email_threads
    WHERE assigned_agent_id = NEW.assigned_agent_id
      AND status IN ('open','pending')
  )
  WHERE agent_id = NEW.assigned_agent_id;
END;

CREATE TRIGGER IF NOT EXISTS hccs_threads_capacity_update
AFTER UPDATE OF assigned_agent_id, status ON email_threads
BEGIN
  UPDATE agent_presence
  SET open_thread_count = (
    SELECT COUNT(*) FROM email_threads
    WHERE assigned_agent_id = NEW.assigned_agent_id
      AND status IN ('open','pending')
  )
  WHERE agent_id = NEW.assigned_agent_id;

  UPDATE agent_presence
  SET open_thread_count = (
    SELECT COUNT(*) FROM email_threads
    WHERE assigned_agent_id = OLD.assigned_agent_id
      AND status IN ('open','pending')
  )
  WHERE OLD.assigned_agent_id IS NOT NULL
    AND OLD.assigned_agent_id <> NEW.assigned_agent_id
    AND agent_id = OLD.assigned_agent_id;
END;

CREATE TRIGGER IF NOT EXISTS hccs_threads_capacity_delete
AFTER DELETE ON email_threads
WHEN OLD.assigned_agent_id IS NOT NULL
BEGIN
  UPDATE agent_presence
  SET open_thread_count = (
    SELECT COUNT(*) FROM email_threads
    WHERE assigned_agent_id = OLD.assigned_agent_id
      AND status IN ('open','pending')
  )
  WHERE agent_id = OLD.assigned_agent_id;
END;
