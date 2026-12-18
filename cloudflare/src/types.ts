export interface Env {
  DB: D1Database;
  RAW_EMAILS: R2Bucket;
  OUTBOUND_QUEUE: Queue<OutboundQueueMessage>;
  APP_ENV: string;
  API_BEARER_TOKEN: string;
  INBOUND_WEBHOOK_SECRET: string;
  INBOUND_WORDPRESS_URL: string;
  SMTP2GO_API_KEY: string;
}

export interface InboundEmailPayload {
  messageId: string;
  inReplyTo?: string | null;
  references?: string | null;
  recipient: string;
  sender: string;
  senderName?: string;
  subject?: string;
  textBody?: string;
  htmlBody?: string;
  receivedAt?: string;
}

export interface OutboundQueueMessage {
  eventKey: string;
}
