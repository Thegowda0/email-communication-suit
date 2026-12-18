ALTER TABLE inboxes ADD COLUMN sender_verified INTEGER NOT NULL DEFAULT 0;
ALTER TABLE email_messages ADD COLUMN provider_delivery_id TEXT;
