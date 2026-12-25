import { describe, expect, it, vi } from "vitest";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));

import { isRegisteredProtectedPath } from "@/app/routes";
import { navItems } from "../navItems";

describe("menu", () => {
  const pages = navItems.flatMap((section) => (section.subItems || []).map((page) => page.path));

  it("only lists pages that exist, so nobody opens an empty page", () => {
    expect(pages.length).toBeGreaterThan(80);
    expect(pages.filter((path) => !isRegisteredProtectedPath(path.split("?")[0]))).toEqual([]);
  });

  it("shows Physical Stock Audit and leaves out a page that is not built", () => {
    expect(pages).toContain("/store/physical-stock-audit");
    expect(pages).toContain("/crm/analyser");
    expect(pages).toContain("/settings/application-settings");
    expect(pages).toContain("/settings/change-log");
    expect(pages).not.toContain("/store/price-changer");
  });

  it("keeps something in every section", () => {
    expect(navItems.filter((section) => section.subItems && section.subItems.length === 0)).toEqual([]);
  });
});
