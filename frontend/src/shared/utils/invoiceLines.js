// The lines of a supplier's bill read by AI Purchase Invoice, on the web page and in the mobile app.

import { splitIncludedTax } from "@/shared/utils/includedTax";

/** The most photos of one bill read together (the same limit as InvoiceAiController). */
export const MAX_BILL_PHOTOS = 6;

const toPaise = (n) => Math.round((n + Number.EPSILON) * 100) / 100;

/** A price from the purchase rate plus a margin %, to the paisa. */
export const withMargin = (rate, percent) => Math.round(Number(rate || 0) * (1 + Number(percent || 0) / 100) * 100) / 100;

/** A line's GST (after its discount) and its total. gst_included: its rate and discount already have the GST in them. */
export const lineAmounts = ({ quantity, rate, discount, tax_percent: percent, gst_included: included }) => {
  const typed = Number(quantity || 0) * Number(rate || 0) - Number(discount || 0);
  if (included) return { tax_amount: splitIncludedTax(typed, percent).tax, amount: toPaise(typed) };
  const tax = toPaise((typed * Number(percent || 0)) / 100);
  return { tax_amount: tax, amount: toPaise(typed + tax) };
};

/** A line's rate and discount without GST: what stock, margins and the books use. */
export const beforeGst = ({ rate, discount, tax_percent: percent, gst_included: included }) => {
  const net = (value) => (included ? splitIncludedTax(value, percent).net : Number(value || 0));
  return { rate: net(rate), discount: net(discount) };
};

/**
 * Whether the rates on a bill include GST: what makes its lines reach its total. When the bill cannot tell, the store's
 * purchase tax says it (Purchase Cost Includes Tax in Master > Tax).
 */
export const ratesIncludeGst = (lines, invoice, taxes) => {
  const as = (included) => lines.map((line) => ({ ...line, gst_included: included }));
  if (lines.some((line) => Number(line.tax_percent || 0) > 0)) {
    if (compareWithBill(as(false), invoice).matches) return false;
    if (compareWithBill(as(true), invoice).matches) return true;
  } else if (Number(invoice.tax_amount || 0) > 0) {
    return false;
  }
  return Boolean(taxesFor(taxes, "purchase")[0]?.purchase_cost_includes_tax);
};

/** The taxes ticked for "purchase" or "sales" in Master > Tax and still in use; all of them when none is ticked. */
export const taxesFor = (taxes, use) => {
  const inUse = taxes.filter((tax) => !tax.is_disabled);
  const ticked = inUse.filter((tax) => tax[`is_${use}_tax`]);
  return ticked.length ? ticked : inUse;
};

/** The rates a tax can charge: its own, or one for each price band of a Ranged GST. */
const ratesOf = (tax) => {
  const own = Number(tax.rate ?? tax.percentage ?? 0);
  const bands = String(tax.type || "").toUpperCase() === "RGST" ? tax.extra_fields?.rangedtable : null;
  const banded = (Array.isArray(bands) ? bands : []).map((band) => Number(band?.taxPercentage || 0)).filter((rate) => rate > 0);
  return banded.length ? banded : [own];
};

/** The GST rates a purchase can have, lowest first, with the names of the store's purchase taxes that have them. 0 is always there. */
export const taxRateOptions = (taxes) => {
  const names = new Map([[0, []]]);
  taxesFor(taxes, "purchase").forEach((tax) => new Set(ratesOf(tax)).forEach((rate) => {
    names.set(rate, [...(names.get(rate) || []), tax.name].filter(Boolean));
  }));
  return [...names].sort(([a], [b]) => a - b).map(([rate, of]) => ({ rate, name: of.join(", ") || (rate ? "" : "No GST") }));
};

/** A tax's name with its rate, when the name does not already say it. A Ranged GST has no single rate. */
export const taxLabel = (tax) => {
  const rate = Number(tax.rate ?? 0);
  return String(tax.type || "").toUpperCase() === "RGST" || String(tax.name).includes(String(rate)) ? tax.name : `${tax.name} (${rate}%)`;
};

/** The sales tax of a new product: the store's one with this GST rate; its first one when the bill shows no GST or a rate the store does not have. */
export const taxIdFor = (percent, all) => {
  const taxes = taxesFor(all, "sales");
  const rate = Number(percent);
  const own = rate > 0 && (taxes.find((tax) => Number(tax.rate ?? tax.percentage ?? -1) === rate) || taxes.find((tax) => ratesOf(tax).includes(rate)));
  return own?.id || taxes[0]?.id || "";
};

/** What the lines come to beside the bill's own total. gap > 0: the bill shows more than the lines. */
export const compareWithBill = (lines, invoice) => {
  const amounts = lines.map(lineAmounts);
  const lineTax = amounts.reduce((sum, line) => sum + line.tax_amount, 0);
  const net = amounts.reduce((sum, line) => sum + line.amount, 0) - lineTax;
  const total = toPaise(net - Number(invoice.discount_amount || 0) + (lineTax || Number(invoice.tax_amount || 0))
    + Number(invoice.other_charges || 0) + Number(invoice.round_off || 0));
  const gap = toPaise(Number(invoice.grand_total || 0) - total);
  // GST is rounded on every line but once on the bill.
  return { net: toPaise(net), tax: toPaise(lineTax), total, gap, matches: Math.abs(gap) <= 1 + lines.length * 0.01 };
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
