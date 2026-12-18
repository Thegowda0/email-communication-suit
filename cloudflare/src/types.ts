export interface Env {
  APP_ENV: string;
  INBOUND_WEBHOOK_SECRET: string;
  INBOUND_WORDPRESS_URL: string;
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

