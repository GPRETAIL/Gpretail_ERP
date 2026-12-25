import { expect, it } from "vitest";
import { buildSimplePosReturnReceiptData, buildSimplePosSaleReceiptData } from "@/features/printing/utils/posSaleReceiptPrinter";

const shop = { receiptCustomization: {}, companyInfo: { storeName: "Coffee" } };

it("a bill paid with a return lists the goods that came back, on the first print and on a reprint", async () => {
  const data = await buildSimplePosSaleReceiptData({ id: 9, bill_no: "261225-0002", grand_total: "100.00", paid_amount: "0.00", items: [],
    applied_return: { id: 58, total_refund: "236.00", items: [{ quantity: "1.000", subtotal: "236.00", product: { name: "Shirt" }, barcode: { barcode: "S-1" } }] } }, shop);
  expect(data).toMatchObject({ returnAdjustment: -236, refundAmount: 136, balanceAmount: 0, appliedReturnNo: "RR/58", returnItems: [{ name: "Shirt", qty: 1, amount: 236, code: "S-1" }] });
});

it("a credit bill shows what is still owed, and a return says what came off it", async () => {
  expect(await buildSimplePosSaleReceiptData({ id: 9, bill_no: "261225-0002", grand_total: "100.00", paid_amount: "40.00", items: [] }, shop)).toMatchObject({ balanceAmount: 60, returnItems: [], refundAmount: 0 });
  expect(await buildSimplePosReturnReceiptData({ id: 57, total_refund: "50.00", due_adjusted: "50.00", items: [] }, shop)).toMatchObject({ paymentMethod: "Off bill balance", dueAdjusted: 50, refundPaid: 0, total: -50 });
});
