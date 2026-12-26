import { expect, it } from "vitest";
import { beforeGst, compareWithBill, lineAmounts, ratesIncludeGst, repeatedNames, taxIdFor, taxLabel, taxRateOptions } from "@/shared/utils/invoiceLines";

it("works out GST after the line's discount", () => {
  expect(lineAmounts({ quantity: 10, rate: 100, discount: 100, tax_percent: 5 })).toEqual({ tax_amount: 45, amount: 945 });
  expect(lineAmounts({ quantity: "3", rate: "9.99" })).toEqual({ tax_amount: 0, amount: 29.97 });
});

it("compares the lines with the bill, with its discount, charges and rounding", () => {
  const lines = [{ quantity: 10, rate: 100, tax_percent: 18 }, { quantity: 1, rate: 50.4, tax_percent: 18 }];
  const bill = { grand_total: 1260, discount_amount: 0, other_charges: 20, round_off: 0.53 };
  expect(compareWithBill(lines, bill)).toMatchObject({ net: 1050.4, total: 1260, gap: 0, matches: true });
  expect(compareWithBill(lines.slice(1), bill)).toMatchObject({ gap: 1180, matches: false });
});

it("takes the store's tax with the bill's rate, and its first one when the bill shows none", () => {
  const taxes = [{ id: 4, rate: "5.00" }, { id: 9, rate: "18.00" }];
  expect([18, 5, 0, 12].map((rate) => taxIdFor(rate, taxes))).toEqual([9, 4, 4, 4]);
  expect(taxIdFor(5, [])).toBe("");
});

it("offers the rates of the store's taxes, with the bands of a Ranged GST", () => {
  const taxes = [
    { id: 1, name: "GST", type: "RGST", rate: 0, extra_fields: { rangedtable: [{ taxPercentage: "5" }, { taxPercentage: 18 }, { taxPercentage: 0 }] } },
    { id: 2, name: "GST 5", type: "GST", rate: 5, extra_fields: { rangedtable: [{ taxPercentage: 28 }] } },
    { id: 3, name: "Old", rate: 12, is_disabled: true },
  ];
  expect(taxRateOptions(taxes)).toEqual([{ rate: 0, name: "No GST" }, { rate: 5, name: "GST, GST 5" }, { rate: 18, name: "GST" }]);
  expect([5, 18].map((rate) => taxIdFor(rate, taxes))).toEqual([2, 1]);
});

it("offers the purchase tax for the bill and gives a new product the sales tax", () => {
  const taxes = [{ id: 1, name: "Purchase GST", rate: 5, is_purchase_tax: true, is_sales_tax: false }, { id: 2, name: "Sales GST", rate: 12, is_purchase_tax: false, is_sales_tax: true }];
  expect(taxRateOptions(taxes)).toEqual([{ rate: 0, name: "No GST" }, { rate: 5, name: "Purchase GST" }]);
  expect([0, 5].map((rate) => taxIdFor(rate, taxes))).toEqual([2, 2]);
});

it("shows a tax's rate when its name does not", () => {
  expect([{ name: "GST", rate: 5 }, { name: "GST 5%", rate: "5.00" }, { name: "GST", type: "RGST", rate: 0 }].map(taxLabel)).toEqual(["GST (5%)", "GST 5%", "GST"]);
});

it("takes GST out of a rate that includes it", () => {
  const line = { quantity: 12, rate: 130, discount: 0, tax_percent: 5, gst_included: true };
  expect(lineAmounts(line)).toEqual({ tax_amount: 74.29, amount: 1560 });
  expect(beforeGst(line)).toEqual({ rate: 123.81, discount: 0 });
  expect(beforeGst({ ...line, gst_included: false })).toEqual({ rate: 130, discount: 0 });
  expect(compareWithBill([line], { grand_total: 1560 })).toMatchObject({ net: 1485.71, tax: 74.29, gap: 0, matches: true });
});

it("tells from the bill whether its rates include GST, and asks the purchase tax when it cannot", () => {
  const lines = [{ quantity: 12, rate: 130, tax_percent: 5 }];
  const ticked = [{ id: 1, name: "GST", rate: 5, is_purchase_tax: true, purchase_cost_includes_tax: true }];
  expect(ratesIncludeGst(lines, { grand_total: 1638 }, ticked)).toBe(false);
  expect(ratesIncludeGst(lines, { grand_total: 1560 }, [])).toBe(true);
  expect(ratesIncludeGst(lines, { grand_total: 9000 }, ticked)).toBe(true);
  expect(ratesIncludeGst([{ quantity: 12, rate: 130, tax_percent: 0 }], { grand_total: 1560 }, ticked)).toBe(true);
  expect(ratesIncludeGst([{ quantity: 12, rate: 130, tax_percent: 0 }], { grand_total: 1560 }, [])).toBe(false);
});

it("finds products on the bill at more than one rate", () => {
  const line = (description, rate, isNew = true) => ({ description, rate, is_new_product: isNew });
  expect(repeatedNames([line("Tray", 40), line("TRAY", 45), line("Bowl", 10), line("Bowl", 10), { ...line("Mug", 5, false), product_id: "7" }, { ...line("Cup", 6, false), product_id: "7" },
    { ...line("Shirt", 5, false), product_id: "8", variant_id: "1" }, { ...line("Shirt", 6, false), product_id: "8", variant_id: "2" }]))
    .toEqual([{ name: "TRAY", rates: [40, 45] }, { name: "Cup", rates: [5, 6] }]);
});
