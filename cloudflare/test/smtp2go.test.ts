import { describe, expect, it, vi } from "vitest";
import { sendWithSmtp2Go, Smtp2GoError } from "../src/smtp2go";

const baseMessage = {
  sender: "Customer Support <contact@example.com>",
  to: ["customer@example.net"],
  subject: "Re: Order question",
  textBody: "We are checking this for you.",
  customHeaders: [
    { header: "In-Reply-To", value: "<customer-message@example.net>" },
    { header: "References", value: "<customer-message@example.net>" },
  ],
};

describe("SMTP2GO adapter", () => {
  it("sends using the API-key header and returns the provider ID", async () => {
    const fetcher = vi.fn<typeof fetch>().mockResolvedValue(new Response(JSON.stringify({
      request_id: "request-123",
      data: { succeeded: 1, failed: 0, failures: [], email_id: "smtp-email-456" },
    }), { status: 200 }));

    const result = await sendWithSmtp2Go("secret-test-key", baseMessage, fetcher);

    expect(fetcher).toHaveBeenCalledOnce();
    const [url, init] = fetcher.mock.calls[0];
    expect(url).toBe("https://api.smtp2go.com/v3/email/send");
    expect(new Headers(init?.headers).get("X-Smtp2go-Api-Key")).toBe("secret-test-key");
    const body = JSON.parse(String(init?.body));
    expect(body.sender).toBe("Customer Support <contact@example.com>");
    expect(body.to).toEqual(["customer@example.net"]);
    expect(body.fastaccept).toBe(true);
    expect(body.custom_headers).toEqual(baseMessage.customHeaders);
    expect(result.emailId).toBe("smtp-email-456");
  });

  it("treats API-level partial failure as a send failure even on HTTP 200", async () => {
    const fetcher = vi.fn<typeof fetch>().mockResolvedValue(new Response(JSON.stringify({
      request_id: "request-123",
      data: { succeeded: 0, failed: 1, failures: [{ reason: "Sender not verified" }] },
    }), { status: 200 }));

    await expect(sendWithSmtp2Go("secret", baseMessage, fetcher))
      .rejects.toMatchObject({ message: "Sender not verified", retryable: false });
  });

  it("marks rate limits as retryable", async () => {
    const fetcher = vi.fn<typeof fetch>().mockResolvedValue(new Response("{}", { status: 429 }));
    try {
      await sendWithSmtp2Go("secret", baseMessage, fetcher);
      throw new Error("Expected send to fail");
    } catch (error) {
      expect(error).toBeInstanceOf(Smtp2GoError);
      expect((error as Smtp2GoError).retryable).toBe(true);
    }
  });

  it("refuses missing credentials before making a network request", async () => {
    const fetcher = vi.fn<typeof fetch>();
    await expect(sendWithSmtp2Go("", baseMessage, fetcher)).rejects.toBeInstanceOf(Smtp2GoError);
    expect(fetcher).not.toHaveBeenCalled();
  });
});
