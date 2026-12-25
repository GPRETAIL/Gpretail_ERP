import { DEFAULT_SALES_RECEIPT_MESSAGE, getPosBillBarcodeValue, getPosReturnBarcodeValue } from "@/features/sales/customisation/utils/salesReceiptCustomisation";
import { saleInvoiceDetails } from "@/features/printing/utils/slipValues";
import { getReceiptCompanyId, requireReceiptStoreName } from "@/features/printing/utils/receiptCompanyInfo";
import { getSaleReceiptPaymentMethod, receiptReturnItems } from "@/features/printing/utils/posSaleReceiptPrinter";

export const mapCustomerRow = (r) => ({
  value: String(r.id),
  label: `${r.name || "Unnamed"}${r.phone ? ` (${r.phone})` : ""}`,
  id: String(r.id),
  name: r.name || "",
  mobileNo: r.phone || "",
});

export const normalize = (v) => String(v || "").trim().toLowerCase();

/** A row of /pos-sales/stock-products as POS Old keeps it. */
export const mapStockProduct = (row) => ({
  id: String(row.id),
  productId: row.productId ?? row.id,
  variantId: row.variantId ?? null,
  isService: Boolean(row.isService),
  hsnCode: row.hsnCode || "",
  sellingMode: row.sellingMode || "PIECE",
  requiresQuantityPrompt: !!row.requiresQuantityPrompt,
  barcode: row.barcode || "",
  code: row.code || "",
  productName: row.productName || "Unknown",
  qty: Math.max(0, toNum(row.qty, 0)),
  cost: toNum(row.cost, 0),
  price: toNum(row.price || row.mrp, 0),
  mrp: toNum(row.mrp, 0),
  tax: toNum(row.tax, 0),
  taxName: row.taxName || "",
  taxType: row.taxType || "",
  brandId: row.brandId || null,
  brandName: row.brandName || "",
});
export const compactBarcode = (v) => String(v || "").replace(/[^0-9a-z]/gi, "").toLowerCase();
export const toNum = (v, f = 0) => { const n = Number(v); return Number.isFinite(n) ? n : f; };
// Prices arrive as decimal strings and "0.00" is truthy, so `a || b` would pick a zero price.
export const firstPrice = (...values) => values.map((v) => toNum(v, 0)).find((v) => v > 0) ?? 0;
export const toInt = (v, f = 0) => { const n = parseInt(v, 10); return Number.isInteger(n) ? n : f; };
export const round2 = (v) => Math.round((toNum(v, 0) + Number.EPSILON) * 100) / 100;
export const formatMoney = (v) =>
  Number(v || 0).toLocaleString("en-IN", { minimumFractionDigits: 1, maximumFractionDigits: 1 });
export const formatEditableDecimal = (value) => {
  const numeric = round2(toNum(value, 0));
  return numeric > 0 ? String(numeric) : "";
};
export const formatQty = (v) => {
  const n = toNum(v, 0);
  return Number.isInteger(n) ? String(n) : String(Number(n.toFixed(2)));
};
export const stripLeadingBarcodeZeros = (value) => {
  const raw = String(value || "").trim();
  if (!/^\d+$/.test(raw)) return raw;
  return raw.replace(/^0+/, "") || "0";
};
export const barcodeMatchesReturnScan = (lineBarcode, scannedRaw) => {
  const scanned = String(scannedRaw || "").trim().toLowerCase();
  if (!scanned) return false;
  const lineBc = String(lineBarcode || "").trim().toLowerCase();
  if (lineBc && lineBc === scanned) return true;
  if (/^\d+$/.test(scanned) && lineBc && /^\d+$/.test(lineBc)) {
    if (stripLeadingBarcodeZeros(scanned) === stripLeadingBarcodeZeros(lineBc)) return true;
  }
  return compactBarcode(lineBarcode) === compactBarcode(scannedRaw);
};

/** Matches POS Return: barcode-only lines are not capped by a source bill. */
export const STANDALONE_MAX_QTY = 999999;
export const WALKING_CUSTOMER_NAME = "Walking customer";
export const isExchangeReturnLine = (line) => Boolean(line?.isExchangeReturn);

export const buildPosOldSaleReceiptPayload = ({
  sale,
  authUser,
  receiptCustomization,
  companyInfo,
  stockRows = [],
  customerNameOverride = "",
}) => {
  const receiptCompanyId = getReceiptCompanyId(sale, { company_id: authUser?.company_id });
  const savedBillNo = sale?.bill_no ?? sale?.billNo;
  const displayBillNo = getPosBillBarcodeValue(savedBillNo);
  // A re-fetched historical sale (last-receipt/lookup-sale) returns the
  // real PosSale columns (grand_total/discount_amount/paid_amount), not
  // the cart-draft field names (amount/totalDiscount/paidCash) - both are
  // handled so reprinting doesn't zero out the whole bill summary.
  const totalAmount = round2(toNum(sale?.grand_total ?? sale?.amount, 0));
  const receiptDiscountAmount = round2(Math.max(0, toNum(sale?.discount_amount ?? sale?.total_discount ?? sale?.totalDiscount, 0)));
  const saleAmount = round2(
    (sale?.items || []).reduce((sum, item) => sum + Math.max(0, toNum(item.subtotal ?? item.total, 0)), 0)
  );
  const paidCash = round2(Math.max(0, toNum(sale?.paid_amount ?? sale?.paid_cash ?? sale?.paidCash, 0)));
  // An exchange: the value of the goods given back pays for the bill, and what is over goes back to the customer.
  const appliedReturn = sale?.applied_return || null;
  const returnCredit = round2(Math.abs(toNum(appliedReturn?.total_refund, 0)));
  const balanceAmount = round2(Math.max(0, totalAmount - paidCash - returnCredit));
  const receiptItems = (sale?.items || []).map((item) => {
    // A freshly-saved sale (still in memory) uses the cart-line shape
    // (qty/price/discountAmt/barcode); a re-fetched historical sale (via
    // last-receipt/lookup-sale) returns the real PosSaleItem columns
    // instead (quantity/selling_price/discount/tax_rate, product name only
    // under the nested product relation) - both are handled here so
    // reprinting an old bill doesn't silently blank out every line.
    const barcodeId = item.barcode_id ?? item.barcodeId;
    const stockLine = stockRows.find((row) => String(row.id) === String(barcodeId));
    const qty = Math.max(0, toNum(item.quantity ?? item.qty, 0));
    const rate = Math.max(0, toNum(item.selling_price ?? item.price, 0));
    const discountAmount = Math.max(0, toNum(item.discount ?? item.discount_amt ?? item.discountAmt, 0));
    const taxPerc = Math.max(0, toNum(item.tax_rate ?? item.taxPerc ?? stockLine?.tax, 0));
    // The saved amounts, when the bill has them: a bill made on POS Sales adds the tax on top, POS Old has it in the price.
    const stored = item.subtotal != null && item.tax_amount != null;
    const lineAmount = stored ? round2(item.subtotal) : round2(Math.max(qty * rate - discountAmount, 0));
    const taxAmount = stored ? round2(item.tax_amount) : round2(lineAmount - lineAmount / (1 + (taxPerc / 100)));
    const baseAmount = round2(lineAmount - taxAmount);
    const label = typeof item.barcode === "string" ? item.barcode : item.barcode?.barcode;
    const productName = String(
      item.product?.name
      ?? item.product_name
      ?? item.productName
      ?? item.barcodeRef?.product_name
      ?? label
      ?? stockLine?.productName
      ?? ""
    ).trim();

    return {
      name: productName || "-",
      qty,
      rate,
      taxPerc,
      taxName: item.tax_name || (taxPerc > 0 ? "GST" : ""),
      taxType: item.tax_type || (taxPerc > 0 ? "GST" : ""),
      baseAmount,
      taxAmount,
      discountAmount,
      amount: lineAmount,
      code: label || item.barcodeRef?.barcode || item.product?.barcode || "",
    };
  });
  const receiptTaxAmount = round2(receiptItems.reduce((sum, item) => sum + toNum(item.taxAmount, 0), 0));
  const receiptCustomerName =
    String(customerNameOverride || sale?.customer_name || sale?.customerName || sale?.customer?.name || "").trim()
    || WALKING_CUSTOMER_NAME;

  return {
    companyId: receiptCompanyId,
    receiptCustomization,
    storeName:
      requireReceiptStoreName(companyInfo),
    storeDetails: companyInfo,
    ...saleInvoiceDetails(sale),
    storeAddress: companyInfo?.storeAddress || "",
    storePhone: companyInfo?.storePhone || "",
    storeGstNo: companyInfo?.storeGstNo || "",
    billNo: displayBillNo,
    billBarcode: displayBillNo,
    dateTime: sale?.sale_date || sale?.sale_at || sale?.saleAt || new Date().toISOString(),
    cashierName: String(sale?.user_name || sale?.user?.name || authUser?.name || authUser?.email || "POS").trim(),
    counterName: String(sale?.counter_name || authUser?.counter_name || "").trim(),
    customerName: receiptCustomerName,
    items: receiptItems,
    billAmount: round2(totalAmount < 0 ? totalAmount : saleAmount + receiptDiscountAmount),
    discountAmount: receiptDiscountAmount,
    taxAmount: receiptTaxAmount,
    total: totalAmount,
    paidAmount: paidCash,
    receivedAmount: paidCash,
    balanceAmount,
    changeAmount: Math.max(0, toNum(sale?.change_amount, 0)),
    refundAmount: round2(Math.max(0, returnCredit - totalAmount)),
    appliedReturnNo: appliedReturn ? getPosReturnBarcodeValue(appliedReturn.id) : "",
    returnItems: receiptReturnItems(appliedReturn),
    paymentMethod: getSaleReceiptPaymentMethod({ payments: sale?.payments }) || (appliedReturn ? "Exchange" : getSaleReceiptPaymentMethod(sale)) || "Cash",
    generalTaxVisible: Boolean(receiptCustomization.generalFields?.tax?.visible),
    generalPaidVisible: Boolean(receiptCustomization.generalFields?.paid?.visible),
    generalReceivedVisible: Boolean(receiptCustomization.generalFields?.receivedAmount?.visible),
    generalBalanceVisible: Boolean(receiptCustomization.generalFields?.balanceAmt?.visible),
    generalYouSavedVisible: Boolean(receiptCustomization.generalFields?.youSaved?.visible),
    loyalty: sale?.loyalty || null, // points redeemed / earned / balance (sale response)
    vouchers: sale?.vouchers || [], // gift vouchers, credit notes and coupons the bill used (sale response)
    couponsIssued: sale?.coupons_issued || [], // coupons the bill earned (sale response)
    message: receiptCustomization.thankYouMessage || DEFAULT_SALES_RECEIPT_MESSAGE,
  };
};

/* ───────────────── COMPONENT ───────────────── */
