import { lineAmounts } from "./posSalesUtils";

const toNum = (value) => {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : 0;
};
const round2 = (value) => Math.round((toNum(value) + Number.EPSILON) * 100) / 100;

/** What a /pos-returns/source-bill line says about money, carried on the cart line for returnLineMoney(). */
export const billLineMoney = (item) => ({
  saleItemId: item.saleItemId ?? null,
  soldQty: Math.max(0, toNum(item.originalQty)),
  leftQty: Math.max(0, toNum(item.maxQty)),
  linePaid: Math.max(0, toNum(item.linePaid)),
  refundLeft: Math.max(0, toNum(item.refundLeft)),
  lineDiscount: Math.max(0, toNum(item.discount)),
});

/**
 * What the customer gets back for a line, by the server's rule (PosReturnWriter): the same share of what the line was
 * paid, and all that is left for its last pieces. Without a bill: the price, and the tax unless the price has it in it.
 */
export const returnLineMoney = (line, qty) => {
  const pieces = Math.max(0, toNum(qty));
  const price = Math.max(0, toNum(line.price));
  const rate = Math.max(0, toNum(line.tax));
  if (toNum(line.soldQty) > 0 && toNum(line.linePaid) > 0) {
    const refund = pieces >= toNum(line.leftQty) ? round2(line.refundLeft) : Math.min(round2(line.refundLeft), round2((line.linePaid * pieces) / line.soldQty));
    return { discount: round2((toNum(line.lineDiscount) * pieces) / line.soldQty), refund, taxAmount: round2(refund - refund / (1 + rate / 100)) };
  }
  const discount = toNum(line.soldQty) > 0 ? round2((toNum(line.lineDiscount) * pieces) / line.soldQty) : 0;
  const { taxAmount, total } = lineAmounts({ qty: pieces, price, discount, tax: rate, taxInclusive: line.taxInclusive });
  return { discount, refund: total, taxAmount };
};

/** A return of a bill that is not fully paid comes off what is still owed first; only the rest is paid back. */
export const splitRefund = (refund, dueAmount) => {
  const total = round2(Math.abs(toNum(refund)));
  const offDue = round2(Math.min(total, Math.max(0, toNum(dueAmount))));
  return { offDue, payBack: round2(total - offDue) };
};

/** The two parts of a saved return, as the cashier and the slip say them. */
export const savedRefundParts = (savedReturn) => splitRefund(savedReturn?.total_refund, savedReturn?.due_adjusted);

/** What the cashier reads after a return is saved: how much to give back, and how much came off the customer's bill. */
export const returnSavedText = (savedReturn, formatMoney) => {
  const { offDue, payBack } = savedRefundParts(savedReturn);
  const number = savedReturn?.display_return_no || savedReturn?.return_no;
  const note = savedReturn?.credit_note;
  return [
    `Return ${number ? `${number} ` : ""}saved.`,
    offDue > 0 ? `₹${formatMoney(offDue)} taken off what the customer owes.` : "",
    note ? `Credit note ${note.display_number} for ₹${formatMoney(note.amount)}${note.expires_on ? `, valid until ${note.expires_on}` : ""}.`
      : payBack > 0 ? `Pay back ₹${formatMoney(payBack)}.` : offDue > 0 ? "Nothing to pay back." : "",
  ].filter(Boolean).join(" ");
};
