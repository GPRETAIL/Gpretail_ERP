import { expect, it } from "vitest";
import { compareWithBill, lineAmounts, repeatedNames, taxIdFor } from "@/shared/utils/invoiceLines";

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

it("finds products on the bill at more than one rate", () => {
  const line = (description, rate, isNew = true) => ({ description, rate, is_new_product: isNew });
  expect(repeatedNames([line("Tray", 40), line("TRAY", 45), line("Bowl", 10), line("Bowl", 10), { ...line("Mug", 5, false), product_id: "7" }, { ...line("Cup", 6, false), product_id: "7" },
    { ...line("Shirt", 5, false), product_id: "8", variant_id: "1" }, { ...line("Shirt", 6, false), product_id: "8", variant_id: "2" }]))
    .toEqual([{ name: "TRAY", rates: [40, 45] }, { name: "Cup", rates: [5, 6] }]);
});
