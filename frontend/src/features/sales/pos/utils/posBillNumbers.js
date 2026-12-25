export const formatSaleBillNo = value => {
  const raw = String(value ?? "").trim();
  return /^\d+$/.test(raw) ? `SB/${raw}` : raw;
};

/** RR/57 for a saved return, RO/57 for an old one; the next number (RET-MAIN-20261225-0002) is shown as it is. */
export const formatReturnNo = value => {
  const raw = String(value ?? "").trim().toUpperCase();
  return /^\d+$/.test(raw) ? `RR/${raw}` : raw;
};

/**
 * What a cashier types or scans for a bill: SB/165 or 165, the printed number (261031-0001, C for the cloud counter,
 * F2 for a bill made offline), or the full INV-… invoice number. Anything else is a product barcode.
 */
export const isSaleBillInput = value => /^(?:(?:sb\/)?\d+|\d{6}-(?:c?\d+|f\d+-\d+)|inv-\S+)$/i.test(String(value || "").trim());
