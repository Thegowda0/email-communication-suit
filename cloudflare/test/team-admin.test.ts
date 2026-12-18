import { describe, expect, it } from "vitest";
import { slugifyTeamName } from "../src/team-admin";

describe("team administration validation helpers", () => {
  it("creates stable URL-safe team slugs", () => {
    expect(slugifyTeamName("Customer Support - India")).toBe("customer-support-india");
    expect(slugifyTeamName("  Sales & Returns  ")).toBe("sales-returns");
    expect(slugifyTeamName("!!!")).toBe("");
  });
});
