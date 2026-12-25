import { expect, it, vi } from "vitest";

vi.mock("@/shared/api/apiClient", () => ({ default: {} }));
const { purchaseTaxOf } = await import("../DirectPurchaseEntry");

it("reads the purchase tax of a listed product and of a saved line's product", () => {
  expect(purchaseTaxOf({ purchaseTax: { tax_percentage: 5 }, tax: { rate: 12 } })).toBe(5);
  expect(purchaseTaxOf({ purchase_tax: { rate: "5.00" }, tax: { rate: "12.00" } })).toBe(5);
  expect(purchaseTaxOf({ purchase_tax: null, tax: { rate: "12.00" } })).toBe(12);
  expect(purchaseTaxOf(undefined)).toBe(0);
});
