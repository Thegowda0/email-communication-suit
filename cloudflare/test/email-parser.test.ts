import { describe, expect, it } from "vitest";
import PostalMime from "postal-mime";

describe("raw MIME parsing", () => {
  it("extracts envelope metadata, plain text and HTML alternatives", async () => {
    const raw = [
      "From: Example Customer <customer@example.net>",
      "To: contact@example.com",
      "Subject: Product question",
      "Message-ID: <mime-test-1@example.net>",
      "MIME-Version: 1.0",
      'Content-Type: multipart/alternative; boundary="hccs-boundary"',
      "",
      "--hccs-boundary",
      'Content-Type: text/plain; charset="utf-8"',
      "",
      "Hello support, I have a question.",
      "--hccs-boundary",
      'Content-Type: text/html; charset="utf-8"',
      "",
      "<p>Hello support, I have a question.</p>",
      "--hccs-boundary--",
      "",
    ].join("\r\n");

    const parsed = await PostalMime.parse(new TextEncoder().encode(raw));
    expect(parsed.from?.address).toBe("customer@example.net");
    expect(parsed.to?.[0]?.address).toBe("contact@example.com");
    expect(parsed.subject).toBe("Product question");
    expect(parsed.messageId).toBe("<mime-test-1@example.net>");
    expect(parsed.text).toContain("Hello support");
    expect(parsed.html).toContain("<p>Hello support");
  });

  it("extracts attachment metadata and bytes", async () => {
    const raw = [
      "From: customer@example.net",
      "To: contact@example.com",
      "Subject: Attachment",
      "Message-ID: <mime-attachment@example.net>",
      "MIME-Version: 1.0",
      'Content-Type: multipart/mixed; boundary="attachment-boundary"',
      "",
      "--attachment-boundary",
      'Content-Type: text/plain; charset="utf-8"',
      "",
      "Please see attached.",
      "--attachment-boundary",
      "Content-Type: text/plain; name=details.txt",
      "Content-Disposition: attachment; filename=details.txt",
      "Content-Transfer-Encoding: base64",
      "",
      "SGVsbG8gZnJvbSBhdHRhY2htZW50",
      "--attachment-boundary--",
      "",
    ].join("\r\n");

    const parsed = await PostalMime.parse(new TextEncoder().encode(raw));
    expect(parsed.attachments).toHaveLength(1);
    expect(parsed.attachments[0].filename).toBe("details.txt");
    const attachmentContent = parsed.attachments[0].content;
    const decoded = typeof attachmentContent === "string"
      ? attachmentContent
      : new TextDecoder().decode(attachmentContent);
    expect(decoded).toBe("Hello from attachment");
  });
});
