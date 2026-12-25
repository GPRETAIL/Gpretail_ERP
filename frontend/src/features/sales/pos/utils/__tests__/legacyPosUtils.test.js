import { beforeEach, describe, expect, it } from "vitest";
import {
  barcodeMatchesReturnScan,
  buildPosOldSaleReceiptPayload,
} from "@/features/sales/pos/utils/legacyPosUtils";
import { isSaleBillInput } from "@/features/sales/pos/utils/posBillNumbers";

describe("legacyPosUtils", () => {
  beforeEach(() => sessionStorage.clear());
  it("tells a bill number, also the printed one, from a barcode", () => {
    for (const number of ["SB/42", "108", "261031-0001", "261031-C0001", "261031-F2-0001", "INV-MAIN-20261031-0001"]) expect(isSaleBillInput(number)).toBe(true);
    for (const code of ["", "KURTA-XL", "RR/42"]) expect(isSaleBillInput(code)).toBe(false);
  });

  it("prints the last bill with its own date, biller, payment and saved amounts", () => {
    const payload = buildPosOldSaleReceiptPayload({
      // Made on POS Sales: 5% on top of 100.
      sale: { bill_no: "261031-0001", sale_date: "2026-10-31T10:00:00Z", user_name: "Ravi", counter_name: "Till 2", grand_total: "105.00", paid_amount: "105.00", tax_amount: "5.00", payments: [{ payment_mode: "UPI" }],
        items: [{ quantity: "1.000", selling_price: "100.00", tax_rate: "5.00", tax_amount: "5.00", subtotal: "105.00", product: { name: "Beans" }, barcode: { id: 9, barcode: "LABEL-9" } }] },
      authUser: { name: "Cashier", counter_name: "Till 1" }, receiptCustomization: {}, companyInfo: { storeName: "Coffee" },
    });
    expect(payload).toMatchObject({ dateTime: "2026-10-31T10:00:00Z", cashierName: "Ravi", counterName: "Till 2", taxAmount: 5, refundAmount: 0 });
    expect(payload.paymentMethod).toMatch(/^upi$/i);
    expect(payload.items[0]).toMatchObject({ baseAmount: 100, taxAmount: 5, amount: 105, code: "LABEL-9" });
  });

  it("matches barcodes ignoring leading zeros and formatting punctuation", () => {
    expect(barcodeMatchesReturnScan("00012345", "12345")).toBe(true);
    expect(barcodeMatchesReturnScan("KRT-01", "krt01")).toBe(true);
    expect(barcodeMatchesReturnScan("KRT-01", "KRT-02")).toBe(false);
  });

  it("builds receipt payload from historical PosSale structure", () => {
    const payload = buildPosOldSaleReceiptPayload({
      sale: {
        bill_no: 77,
        grand_total: 1050,
        discount_amount: 50,
        paid_amount: 1050,
        items: [
          {
            quantity: 2,
            selling_price: 550,
            discount: 50,
            tax_rate: 5,
            subtotal: 1050,
            product: { name: "Cotton Saree" },
          },
        ],
      },
      authUser: { company_id: 1, company_name: "Test Store", name: "Cashier" },
      receiptCustomization: {},
      companyInfo: { storeName: "Test Store", storeAddress: "MG Road", storePhone: "9999999999", storeGstNo: "29ABCDE1234F1Z5" },
    });

    expect(payload.storeName).toBe("Test Store");
    expect(payload.total).toBe(1050);
    expect(payload.discountAmount).toBe(50);
    expect(payload.items).toHaveLength(1);
    expect(payload.items[0].name).toBe("Cotton Saree");
    expect(payload.items[0].qty).toBe(2);
  });

  it("uses the sale's store identity and fetched name instead of the cashier's store", () => {
    const payload = buildPosOldSaleReceiptPayload({
      sale: { store_id: 2, bill_no: "281026-0001", grand_total: 0, amount: 999, items: [] },
      authUser: { company_id: 1, company_name: "Wrong branch", name: "Cashier" },
      receiptCustomization: {}, companyInfo: { storeName: "Correct branch" },
    });
    expect(payload.companyId).toBe(2);
    expect(payload.storeName).toBe("Correct branch");
    expect(payload.billNo).toBe("281026-0001");
    expect(payload.total).toBe(0);
  });

  it("refuses to substitute a cashier name when the store name is unavailable", () => {
    expect(() => buildPosOldSaleReceiptPayload({
      sale: {}, authUser: { name: "Cashier" }, receiptCustomization: {}, companyInfo: {},
    })).toThrow("Store name is unavailable");
  });
});
