import { splitIncludedTax } from "@/shared/utils/includedTax";

/** A line typed with the tax in its amount, kept as the amount and discount without tax; its total stays what was typed. */
export const withoutIncludedTax = (item) => {
  if (!item.taxInPrice) return item;
  const discount = splitIncludedTax(item.discount, item.taxPerc).net;
  const typed = Math.max(0, (parseFloat(item.amountOn) || 0) - (parseFloat(item.discount) || 0));
  const { tax, net } = splitIncludedTax(typed, item.taxPerc);
  return { ...item, amountOn: Math.round((net + discount) * 100) / 100, discount, taxValue: tax, netAmount: Math.round(typed * 100) / 100 };
};

export function calculatePurchaseInvoiceTotals(itemsList, pcsDiscount, rounding) {
    let baseAmount = 0;
    let discountTotal = 0;
    let taxCharges = 0;

    for (const item of itemsList) {
      baseAmount += parseFloat(item.amountOn) || 0;
      discountTotal += parseFloat(item.discount) || 0;
      if (item.taxInPrice) {
        taxCharges += (parseFloat(item.netAmount) || 0) - ((parseFloat(item.amountOn) || 0) - (parseFloat(item.discount) || 0));
        continue;
      }
      taxCharges += ((parseFloat(item.amountOn) || 0) - (parseFloat(item.discount) || 0)) * ((parseFloat(item.taxPerc) || 0) / 100);
    }

    const afterDiscount = baseAmount - discountTotal - (parseFloat(pcsDiscount) || 0);
    const grossAmount = afterDiscount + taxCharges;
    const netAmount = grossAmount + (parseFloat(rounding) || 0);

    return {
      baseAmount: Math.round(baseAmount * 100) / 100,
      discount: Math.round(discountTotal * 100) / 100,
      pcsDiscount: parseFloat(pcsDiscount) || 0,
      taxCharges: Math.round(taxCharges * 100) / 100,
      grossAmount: Math.round(grossAmount * 100) / 100,
      rounding: parseFloat(rounding) || 0,
      netAmount: Math.round(netAmount * 100) / 100,
    };
}
