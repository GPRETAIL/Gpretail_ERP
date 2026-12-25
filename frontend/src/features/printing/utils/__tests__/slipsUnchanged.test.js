import { expect, it } from "vitest";
import { buildPosReturnReceiptHtml, buildPosSaleReceiptHtml } from "../posReceiptHtml";
import { buildEscposReceiptBytes, isEscposReceiptEligible } from "../escposReceiptBuilder";
import { DEFAULT_DOCUMENT_DESIGN } from "../documentDesign";
import { DEFAULT_SALES_RECEIPT_CUSTOMIZATION } from "@/features/sales/customisation/utils/salesReceiptCustomisation";

/**
 * The snapshots were written by the receipt code as it was before the changes of 25 Dec 2026 (cut goods, GST details, credit
 * note and points on printer text), with the browser in English (India). A slip with none of that data prints the same.
 */
const settings = { ...DEFAULT_SALES_RECEIPT_CUSTOMIZATION, paymentUpiId: "store@okbank" };
const bill = {
  storeName: "Coffee 1", storeAddress: "12 Bazaar St", storeGstNo: "33AAAAA0000A1Z5", storePhone: "9876543210",
  billNo: "261205-0001", billBarcode: "261205-0001", dateTime: "2026-12-05T16:05:00", cashierName: "Asha", counterName: "Till 1", customerName: "Ravi",
  items: [
    { name: "Cotton Shirt Full Sleeve", qty: 2, rate: 500, amount: 945, discountAmount: 100, taxPerc: 5, taxAmount: 45, baseAmount: 900, taxName: "GST 5", hsnCode: "6205" },
    { name: "Belt", qty: 1, rate: 200, amount: 236, discountAmount: 0, taxPerc: 18, taxAmount: 36, baseAmount: 200, taxName: "GST 18" },
  ],
  returnItems: [{ name: "Old Shirt", qty: 1, amount: 100 }], appliedReturnNo: "RR/4",
  billAmount: 1200, discountAmount: 100, taxAmount: 81, total: 1181, paidAmount: 0, receivedAmount: 0, balanceAmount: 0, changeAmount: 0,
  paymentMethod: "Cash", message: "Thank you!",
};
const customer = { name: "Ravi", address: "9 Bazaar St", city: "6", gstin: null };
const back = { ...bill, returnItems: [], billNo: "RR/4", billBarcode: "RR/4", sourceBillNo: "261201-0009", returnReason: "Size", total: -1181, billAmount: -1281 };
// Printer commands as <1b>, the letters as they are. The payment code is left out: slipFindings.test.js reads it.
const text = (data, kind) => Array.from(buildEscposReceiptBytes(data, { ...settings, paymentUpiId: "", receiptCodeType: "barcode" }, { kind }),
  (byte) => (byte === 10 || (byte >= 32 && byte < 127) ? String.fromCharCode(byte) : `<${byte.toString(16)}>`)).join("");
const plain = { ...bill, returnItems: [] };

it("receipt paper, with goods taken back", () => expect(buildPosSaleReceiptHtml(bill, settings)).toMatchSnapshot());
it("receipt paper, with the payment code of an unpaid bill", () => expect(buildPosSaleReceiptHtml({ ...plain, paymentQrMarkup: "<img src='qr'>" }, settings)).toMatchSnapshot());
it("A4 invoice of a customer without a GSTIN", () => expect(buildPosSaleReceiptHtml({ ...plain, customer, igst: false, placeOfSupply: "33-Tamil Nadu" }, { ...settings, receiptWidthInches: "A4" })).toMatchSnapshot());
it("A4 invoice in the store's design", () => expect(buildPosSaleReceiptHtml({ ...plain, customer }, { ...settings, receiptWidthInches: "A4", documentDesign: DEFAULT_DOCUMENT_DESIGN })).toMatchSnapshot());
it("return slip", () => expect(buildPosReturnReceiptHtml(back, settings)).toMatchSnapshot());
it("printer text of a bill and of a return", () => {
  expect(isEscposReceiptEligible(plain, settings)).toBe(true);
  expect(text(plain, "sale")).toMatchSnapshot();
  expect(text(back, "return")).toMatchSnapshot();
});
