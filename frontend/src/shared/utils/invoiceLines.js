// The lines of a supplier's bill read by AI Purchase Invoice, on the web page and in the mobile app.

/** The most photos of one bill read together (the same limit as InvoiceAiController). */
export const MAX_BILL_PHOTOS = 6;

const toPaise = (n) => Math.round((n + Number.EPSILON) * 100) / 100;

/** A price from the purchase rate plus a margin %, to the paisa. */
export const withMargin = (rate, percent) => Math.round(Number(rate || 0) * (1 + Number(percent || 0) / 100) * 100) / 100;

/** A line's GST (after its discount) and its total. */
export const lineAmounts = ({ quantity, rate, discount, tax_percent: percent }) => {
  const net = Number(quantity || 0) * Number(rate || 0) - Number(discount || 0);
  const tax = toPaise((net * Number(percent || 0)) / 100);
  return { tax_amount: tax, amount: toPaise(net + tax) };
};

/** The store's tax with this GST rate; its first one when the bill shows no GST or a rate the store does not have. */
export const taxIdFor = (percent, taxes) =>
  (Number(percent) > 0 ? taxes.find((tax) => Number(tax.rate ?? tax.percentage ?? -1) === Number(percent)) : null)?.id || taxes[0]?.id || "";

/** What the lines come to beside the bill's own total. gap > 0: the bill shows more than the lines. */
export const compareWithBill = (lines, invoice) => {
  const net = lines.reduce((sum, line) => sum + Number(line.quantity || 0) * Number(line.rate || 0) - Number(line.discount || 0), 0);
  const lineTax = lines.reduce((sum, line) => sum + lineAmounts(line).tax_amount, 0);
  const total = toPaise(net - Number(invoice.discount_amount || 0) + (lineTax || Number(invoice.tax_amount || 0))
    + Number(invoice.other_charges || 0) + Number(invoice.round_off || 0));
  const gap = toPaise(Number(invoice.grand_total || 0) - total);
  // GST is rounded on every line but once on the bill.
  return { net: toPaise(net), total, gap, matches: Math.abs(gap) <= 1 + lines.length * 0.01 };
};

/** Products on more than one line at different rates: each gets one selling price. Sizes of a product have their own. */
export const repeatedNames = (lines) => {
  const groups = new Map();
  for (const line of lines.filter((l) => !(l.variant_id || l.variantId))) {
    const name = String(line.description || "").trim();
    const known = (line.is_new_product ?? line.isNew) ? null : line.product_id || line.product?.id;
    const key = known ? `#${known}` : name.toLowerCase().replace(/[\s-]/g, "");
    if (key) groups.set(key, { name, rates: new Set([...(groups.get(key)?.rates || []), Number(line.rate || 0)]) });
  }
  return [...groups.values()].filter((group) => group.rates.size > 1).map((group) => ({ name: group.name, rates: [...group.rates] }));
};
