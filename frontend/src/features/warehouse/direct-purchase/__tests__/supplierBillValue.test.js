import { expect, it } from "vitest";
import { supplierBillValue } from "../DirectPurchaseEntry";

it("matches the supplier's bill at cost plus purchase tax, leaving margin out", () => {
  // 100 pieces at cost 100, 40% margin, 5% purchase tax: the supplier bills 10,500, not the 14,700 selling value.
  expect(supplierBillValue({ qty: 100, cost: 100, discount: 0, marginPerc: 40, purchaseTaxPerc: 5, amount: 14700 })).toBeCloseTo(10500, 2);
  expect(supplierBillValue({ qty: 10, cost: 100, discount: 100, purchaseTaxPerc: 5 })).toBeCloseTo(945, 2);
});

it("adds each size line of a jump entry at its own cost and tax", () => {
  const item = { jumpDetails: [{ qty: 60, cost: 100, purchaseTaxPerc: 5 }, { qty: 40, cost: 100, purchaseTaxPerc: 5 }], amount: 14000 };
  expect(supplierBillValue(item)).toBeCloseTo(10500, 2);
});
