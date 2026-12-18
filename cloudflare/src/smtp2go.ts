export interface Smtp2GoMessage {
  sender: string;
  to: string[];
  cc?: string[];
  bcc?: string[];
  subject: string;
  textBody?: string;
  htmlBody?: string;
  customHeaders?: Array<{ header: string; value: string }>;
}

export interface Smtp2GoResult {
  requestId: string | null;
  emailId: string | null;
  succeeded: number;
}

interface Smtp2GoApiResponse {
  request_id?: string;
  data?: {
    succeeded?: number;
    failed?: number;
    failures?: Array<{ email?: string; reason?: string }>;
    email_id?: string;
    error?: string;
    error_code?: string;
  };
}

export class Smtp2GoError extends Error {
  constructor(message: string, readonly retryable: boolean, readonly statusCode?: number) {
    super(message);
    this.name = "Smtp2GoError";
  }
}

/**
 * Sends through SMTP2GO. Sender identity is supplied by the caller only after
 * it has been resolved and authorized from the stored inbox record.
 */
export async function sendWithSmtp2Go(
  apiKey: string,
  message: Smtp2GoMessage,
  fetcher: typeof fetch = fetch,
): Promise<Smtp2GoResult> {
  if (!apiKey) throw new Smtp2GoError("SMTP2GO_API_KEY is not configured.", false);
  if (!message.sender || !message.to.length || !message.subject) {
    throw new Smtp2GoError("Sender, recipient and subject are required.", false);
  }
  if (!message.textBody && !message.htmlBody) {
    throw new Smtp2GoError("An email body is required.", false);
  }

  let response: Response;
  try {
    response = await fetcher("https://api.smtp2go.com/v3/email/send", {
      method: "POST",
      headers: {
        "content-type": "application/json",
        accept: "application/json",
        "X-Smtp2go-Api-Key": apiKey,
      },
      body: JSON.stringify({
        sender: message.sender,
        to: message.to,
        ...(message.cc?.length ? { cc: message.cc } : {}),
        ...(message.bcc?.length ? { bcc: message.bcc } : {}),
        subject: message.subject,
        ...(message.textBody ? { text_body: message.textBody } : {}),
        ...(message.htmlBody ? { html_body: message.htmlBody } : {}),
        ...(message.customHeaders?.length ? { custom_headers: message.customHeaders } : {}),
        fastaccept: true,
      }),
    });
  } catch {
    throw new Smtp2GoError("SMTP2GO network request failed.", true);
  }

  let payload: Smtp2GoApiResponse;
  try {
    payload = await response.json() as Smtp2GoApiResponse;
  } catch {
    throw new Smtp2GoError("SMTP2GO returned an unreadable response.", response.status >= 500, response.status);
  }

  if (!response.ok) {
    throw new Smtp2GoError(
      payload.data?.error || `SMTP2GO request failed with HTTP ${response.status}.`,
      response.status === 408 || response.status === 429 || response.status >= 500,
      response.status,
    );
  }

  const data = payload.data;
  if (!data || (data.failed ?? 0) > 0 || (data.succeeded ?? 0) < 1 || data.error) {
    const failure = data?.failures?.[0]?.reason || data?.error || "SMTP2GO did not accept the message.";
    throw new Smtp2GoError(failure, false, response.status);
  }

  return {
    requestId: payload.request_id ?? null,
    emailId: data.email_id ?? null,
    succeeded: data.succeeded ?? 0,
  };
}
