import { describe, expect, it } from "vitest";
import { normalizeDomain, recordVerified, validDomain } from "../src/sender-verification";

describe("SMTP2GO sender verification helpers", () => {
  it("normalizes domains without changing their identity", () => {
    expect(normalizeDomain("  Support.Example.COM. ")).toBe("support.example.com");
  });

  it("rejects malformed domains before contacting SMTP2GO", () => {
    expect(validDomain("example.com")).toBe(true);
    expect(validDomain("localhost")).toBe(false);
    expect(validDomain("-example.com")).toBe(false);
    expect(validDomain("example..com")).toBe(false);
    expect(validDomain("example.com/path")).toBe(false);
  });

  it("recognizes only explicit provider verification states", () => {
    expect(recordVerified({ verified: true })).toBe(true);
    expect(recordVerified({ is_verified: false })).toBe(false);
    expect(recordVerified({ status: "Verified" })).toBe(true);
    expect(recordVerified({ status: "pending" })).toBe(false);
    expect(recordVerified({ status: "something-new" })).toBe(null);
    expect(recordVerified({})).toBe(null);
  });
});
