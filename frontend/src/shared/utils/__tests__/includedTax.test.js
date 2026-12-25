import { expect, it } from "vitest";
import { splitIncludedTax } from "@/shared/utils/includedTax";
import { lineAmounts } from "@/features/sales/pos/utils/posSalesUtils";
import { returnLineMoney } from "@/features/sales/pos/utils/returnRefund";
import { mapPosStockRow } from "@/features/sales/pos/utils/posStockCatalog";
import { offlineBillTotal } from "@/features/sales/pos/offline/posOffline";
import productTaxRate, { priceIncludesTax } from "@/features/sales/pos/utils/productTaxRate";
import { calculatePurchaseInvoiceTotals, withoutIncludedTax } from "@/features/warehouse/purchase-invoice/utils/purchaseInvoiceTotals";
import { computeDirectPurchaseItem, supplierBillValue } from "@/features/warehouse/direct-purchase/DirectPurchaseEntry";

it("takes the tax out of an amount that has it", () => {
  expect(splitIncludedTax(105, 5)).toEqual({ net: 100, tax: 5 });
  expect(splitIncludedTax(400, 5)).toEqual({ net: 380.95, tax: 19.05 });
  expect(splitIncludedTax(400, 0)).toEqual({ net: 400, tax: 0 });
  expect(splitIncludedTax("", 5)).toEqual({ net: 0, tax: 0 });
});

it("bills a price with the tax in it at that price, and adds the tax to any other", () => {
  expect(lineAmounts({ qty: 1, price: 400, tax: 5, taxInclusive: true })).toMatchObject({ taxable: 380.95, taxAmount: 19.05, total: 400 });
  expect(lineAmounts({ qty: 2, price: 400, discount: 170, tax: 5, taxInclusive: true })).toMatchObject({ taxable: 600, taxAmount: 30, total: 630 });
  expect(lineAmounts({ qty: 1, price: 400, tax: 5 }).total).toBe(420);
  expect(returnLineMoney({ price: 400, tax: 5, taxInclusive: true }, 1)).toEqual({ discount: 0, refund: 400, taxAmount: 19.05 });
  expect(offlineBillTotal([{ qty: 1, price: 400, tax: 5, taxInclusive: true }, { qty: 1, price: 100, tax: 5 }])).toBe(505);
});

it("reads the tax's tick from what the server sends", () => {
  expect(mapPosStockRow({ id: 1, taxInclusive: true }).taxInclusive).toBe(true);
  expect(mapPosStockRow({ id: 1, tax_inclusive: true }).taxInclusive).toBe(true);
  expect(mapPosStockRow({ id: 1 }).taxInclusive).toBe(false);
  const product = { salesTax: { rate: 5, sales_price_includes_tax: true }, tax: { rate: 5 } };
  expect([productTaxRate(product), priceIncludesTax(product), priceIncludesTax({ tax: { rate: 5 } })]).toEqual([5, true, false]);
});

it("keeps a purchase invoice line's total exactly as it was typed", () => {
  const line = withoutIncludedTax({ amountOn: "1180", discount: 118, disPerc: 10, taxPerc: 18, taxInPrice: true });
  expect(line).toMatchObject({ amountOn: 1000, discount: 100, taxValue: 162, netAmount: 1062 });
  // 100.01 at 18% cannot be reached by rounding the tax on the net again; the bill must still say 100.01.
  const odd = withoutIncludedTax({ amountOn: 100.01, discount: 0, taxPerc: 18, taxInPrice: true });
  expect(calculatePurchaseInvoiceTotals([odd, odd, odd], 0, 0).netAmount).toBe(300.03);
  const plain = { amountOn: 100, discount: 0, taxPerc: 5 };
  expect(withoutIncludedTax(plain)).toBe(plain);
  expect(calculatePurchaseInvoiceTotals([plain], 0, 0).netAmount).toBe(105);
});

it("shows 4 pieces at 400 as 1,600, whatever the margin was rounded to", () => {
  const line = computeDirectPurchaseItem({ qty: 4, cost: 213.33, marginPerc: 78.59, price: 400, purchaseTaxPerc: 5 }, new Map());
  expect([line.price, line.amount]).toEqual([400, 1600]);
});

it("checks a direct purchase against the typed cost, not the rounded cost without tax", () => {
  expect(supplierBillValue({ qty: 100, cost: 100.48, enteredCost: 105.5, purchaseTaxPerc: 5 })).toBe(10550);
  expect(supplierBillValue({ qty: 3, cost: 100, enteredCost: 105, jumpDetails: [{ qty: 1, cost: 100 }, { qty: 2, cost: 100 }] })).toBe(315);
});
