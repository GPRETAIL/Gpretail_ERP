import { salesDocument } from "@/features/printing/utils/documentPrintHtml";
import { saleBillDocument } from "@/features/printing/utils/posReceiptHtml";

/** The documents that print in the store's design, each previewed with made-up data in the shape the real one has. */
export const DOCUMENT_PREVIEWS = [
  { id: "pos_sale", label: "POS Bill" },
  { id: "dealer_invoice", label: "Dealer Invoice" },
  { id: "dealer_return", label: "Dealer Return" },
  { id: "dealer_receipt", label: "Dealer Receipt" },
  { id: "customer_order", label: "Customer Order" },
];

const PRODUCTS = [
  { name: "Cotton Formal Shirt", code: "890100000011", hsn: "6205", qty: 10, rate: 980, discount: 490, tax: 5, size_name: "40", colour_name: "Light Blue" },
  { name: "Slim Fit Chinos", code: "890100000028", hsn: "6203", qty: 6, rate: 1240, discount: 0, tax: 12, size_name: "32", colour_name: "Khaki" },
  { name: "Crew Neck T-Shirt", code: "890100000035", hsn: "6109", qty: 20, rate: 420, discount: 840, tax: 5, size_name: "L", colour_name: "Navy" },
  { name: "Leather Belt", code: "890100000042", hsn: "4203", qty: 5, rate: 750, discount: 0, tax: 18, size_name: "", colour_name: "Black" },
].map((p) => {
  const taxable = p.qty * p.rate - p.discount;
  const taxAmount = Math.round(taxable * p.tax) / 100;
  return { ...p, taxable, taxAmount, total: taxable + taxAmount };
});
const total = (key) => Math.round(PRODUCTS.reduce((sum, p) => sum + p[key], 0) * 100) / 100;
export const SAMPLE_TOTAL = total("total");

const DEALER = { name: "Sample Traders", address: "12, Bazaar Street", city: "Erode", pincode: "638001", phone: "9876500000", gstin: "33AAAAA0000A1Z5" };
const DATE = "2026-12-20";
const items = PRODUCTS.map((p) => ({
  product_name: p.name, size_name: p.size_name, colour_name: p.colour_name, quantity: p.qty, price: p.rate, discount: p.discount,
  tax_amount: p.taxAmount, total: p.total, product: { hsn_code: p.hsn, barcode: p.code },
}));

const SAMPLES = {
  dealer_invoice: {
    bill_no: "SAMPLE-001", invoice_date: DATE, customer: DEALER, items, grand_total: SAMPLE_TOTAL, paid_amount: 10000, balance: SAMPLE_TOTAL - 10000,
    payments: [{ mode: "UPI", amount: 10000, reference_no: "123456" }],
  },
  dealer_return: { return_no: "SAMPLE-002", return_date: DATE, customer: DEALER, items: items.slice(0, 1), grand_total: PRODUCTS[0].total, dealer_invoice: { invoice_no: "SAMPLE-001" } },
  dealer_receipt: {
    bill_no: "SAMPLE-003", receipt_date: DATE, customer_name: DEALER.name, amount: 15000, mode: "CHEQUE", reference_no: "000123", cheque_date: DATE,
    allocations: [{ bill_no: "SAMPLE-001", amount: 10000 }, { bill_no: "SAMPLE-004", amount: 5000 }],
  },
  customer_order: {
    order_no: "SAMPLE-005", order_date: DATE, delivery_date: "2026-12-28", customer: DEALER, items, net_amount: SAMPLE_TOTAL, advance_paid: 5000, balance_due: SAMPLE_TOTAL - 5000,
  },
};

export const samplePreview = (type, companyInfo, customization, paymentQrMarkup) => {
  const info = { ...companyInfo, storeName: companyInfo?.storeName || "Your Store" };
  if (type !== "pos_sale") return salesDocument(type, SAMPLES[type], info);
  return saleBillDocument({
    ...info, storeDetails: info, billNo: "SAMPLE-006", dateTime: `${DATE}T10:35:00`, cashierName: "Cashier", counterName: "Counter 1", customerName: "Walking customer",
    paymentMethod: "Cash", message: customization?.thankYouMessage, paymentQrMarkup,
    billAmount: total("taxable") + total("discount"), discountAmount: total("discount"), taxAmount: total("taxAmount"), total: SAMPLE_TOTAL, paidAmount: SAMPLE_TOTAL,
    items: PRODUCTS.map((p) => ({ name: p.name, code: p.code, hsnCode: p.hsn, qty: p.qty, rate: p.rate, discountAmount: p.discount, baseAmount: p.taxable, taxPerc: p.tax, taxAmount: p.taxAmount, amount: p.total, taxName: "GST" })),
  }, customization);
};
