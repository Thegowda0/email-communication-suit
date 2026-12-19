import { describe, expect, it } from "vitest";
import { isSenderOnly, safeEqual, verifyHmac } from "../src/security";

describe("security helpers", () => {
  it("recognizes sender-only aliases", () => {
    expect(isSenderOnly("noreply@example.com")).toBe(true);
    expect(isSenderOnly("no-reply@example.com")).toBe(true);
    expect(isSenderOnly("contact@example.com")).toBe(false);
  });

  it("compares signatures without early character exit", () => {
    expect(safeEqual("abcdef", "abcdef")).toBe(true);
    expect(safeEqual("abcdef", "abcdeg")).toBe(false);
    expect(safeEqual("abc", "abcd")).toBe(false);
  });

  it("validates HMAC SHA-256 signatures", async () => {
    const body = '{"hello":"world"}';
    const secret = "unit-test-secret";
    const key = await crypto.subtle.importKey("raw", new TextEncoder().encode(secret), { name: "HMAC", hash: "SHA-256" }, false, ["sign"]);
    const digest = new Uint8Array(await crypto.subtle.sign("HMAC", key, new TextEncoder().encode(body)));
    const signature = Array.from(digest, (b) => b.toString(16).padStart(2, "0")).join("");
    expect(await verifyHmac(body, signature, secret)).toBe(true);
    expect(await verifyHmac(body, "00", secret)).toBe(false);
  });
});
