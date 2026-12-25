/**
 * The values every bill, return slip and tax invoice prints the same way, whether it goes out as a page
 * (posReceiptHtml.js) or as printer text (escposReceiptBuilder.js).
 */
const num = (value) => (Number.isFinite(Number(value)) ? Number(value) : 0);
const round2 = (value) => Math.round((num(value) + Number.EPSILON) * 100) / 100;
const at = (value) => (value ? new Date(value) : null);

/** Day first (5/12/2026 for 5 December), whatever language the browser is set to. */
export const slipDate = (value) => at(value)?.toLocaleDateString("en-IN") ?? "";
export const slipTime = (value) => at(value)?.toLocaleTimeString("en-IN", { hour: "2-digit", minute: "2-digit" }) ?? "";

/** 2 prints as "2", 2.5 metres as "2.5", 0.125 as "0.125". */
export const slipQty = (value) => String(Math.round(num(value) * 1000) / 1000);

/** Loyalty points on a bill (from the sale's `loyalty`): redeemed, earned and the balance after it. */
export const loyaltyRows = (loyalty) => (loyalty ? [
  Number(loyalty.redeemed) > 0 && ["Points Redeemed", String(loyalty.redeemed)],
  Number(loyalty.earned) > 0 && ["Points Earned", String(loyalty.earned)],
  ["Points Balance", String(Number(loyalty.balance) || 0)],
].filter(Boolean) : []);

/** The credit note a return was issued as: the number the customer needs to use it, its value and its last day. */
export const creditNoteRows = (note) => (note ? [
  ["Number", String(note.display_number || note.number || "")],
  ["Value", num(note.amount).toFixed(2)],
  note.expires_on && ["Valid Until", String(note.expires_on)],
].filter(Boolean) : []);

/** A return of a bill that was not fully paid: what came off the bill's balance (dueAdjusted), and what was paid back (refundPaid). */
export const refundRows = ({ dueAdjusted, refundPaid, creditNote }) => (num(dueAdjusted) > 0 ? [
  ["Off Bill Balance", num(dueAdjusted).toFixed(2)],
  !creditNote && ["Paid Back", num(refundPaid).toFixed(2)],
].filter(Boolean) : []);

/**
 * What the customer still has to pay on a bill: the server's own figure when the page passes it (dueAmount), else the
 * total less what was received (points and vouchers are part of that) and less the goods taken back on the bill.
 * A sample bill on the settings pages has no receivedAmount: all of it is due, so its payment QR shows.
 */
export const amountStillDue = (receiptData = {}) => {
  if (receiptData.dueAmount != null) return round2(Math.max(0, num(receiptData.dueAmount)));
  const total = Math.max(0, num(receiptData.total));
  if (receiptData.receivedAmount == null) return round2(total);
  const returned = (receiptData.returnItems || []).reduce((sum, item) => sum + Math.abs(num(item.amount)), 0);
  return round2(Math.max(0, total - num(receiptData.receivedAmount) - Math.max(returned, Math.abs(num(receiptData.returnAdjustment)))));
};

/** A tax amount as the GST return reports it (Gstr1Builder): IGST on an inter-state bill, else half CGST and the rest SGST. */
export const splitGst = (tax, igst) => {
  const amount = round2(tax);
  const cgst = round2(amount / 2);
  return igst ? [["IGST", amount]] : [["CGST", cgst], ["SGST", round2(amount - cgst)], ["Total GST", amount]];
};

/** What a tax invoice and the payment QR need from the saved bill (the server's sale answer). Spread it into the receipt's data. */
export const saleInvoiceDetails = (sale) => ({
  customer: sale?.customer || null,
  igst: Boolean(sale?.igst),
  placeOfSupply: sale?.place_of_supply || "",
  dueAmount: sale?.remaining_amount ?? null,
});
