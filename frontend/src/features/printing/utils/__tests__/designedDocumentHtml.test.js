import { describe, expect, it } from "vitest";
import { amountInWords } from "../amountInWords";
import { buildDesignedDocumentHtml } from "../designedDocumentHtml";
import { DOCUMENT_TEMPLATES, normalizeDocumentDesign, readPageSetup } from "../documentDesign";
import { buildDocumentPrintHtml } from "../documentPrintHtml";
import { buildPosSaleReceiptHtml } from "../posReceiptHtml";
import { markReprint } from "../reprintStamp";
import { DOCUMENT_PREVIEWS, samplePreview } from "@/features/sales/customisation/utils/documentPreviewSamples";
import { DEFAULT_SALES_RECEIPT_CUSTOMIZATION, normalizeSalesReceiptCustomization } from "@/features/sales/customisation/utils/salesReceiptCustomisation";
import { salesSettingsSectionPatch } from "@/features/sales/customisation/utils/salesSettingsSections";

const page = (html) => new DOMParser().parseFromString(html, "text/html").body;
const settings = (extra) => normalizeSalesReceiptCustomization({ ...DEFAULT_SALES_RECEIPT_CUSTOMIZATION, receiptWidthInches: "A4", ...extra });
const company = { storeName: "Tex & <b>Co</b>", storeAddress: "Main Road", storePhone: "98", storeGstNo: "33ABCDE1234F1Z5", storeEmail: "a@b.test", storePan: "ABCDE1234F", storeState: "Tamil Nadu" };
const bill = {
  ...company, storeDetails: company, billNo: "261223-0001", dateTime: "2026-12-23T10:00:00", customerName: "Ravi", cashierName: "Asha", paymentMethod: "Cash",
  billAmount: 220, discountAmount: 20, taxAmount: 10, total: 210, paidAmount: 210,
  items: [{ name: "சட்டை <i>", code: "890", hsnCode: "6205", qty: 2, rate: 110, discountAmount: 20, baseAmount: 200, taxPerc: 5, taxAmount: 10, amount: 210 }],
  loyalty: { redeemed: 0, earned: 2, balance: 12 }, vouchers: [{ kind: "CREDIT_NOTE", display_number: "CN1", amount: 60, balance_after: 150 }],
  returnItems: [{ name: "Old shirt", qty: 1, amount: -50 }], appliedReturnNo: "R1",
};

describe("amountInWords", () => {
  it.each([[0, "Rupees Zero Only"], [210, "Rupees Two Hundred Ten Only"], [30471.3, "Rupees Thirty Thousand Four Hundred Seventy One and Thirty Paise Only"], [10657597.6, "Rupees One Crore Six Lakh Fifty Seven Thousand Five Hundred Ninety Seven and Sixty Paise Only"]])("%s", (value, words) => {
    expect(amountInWords(value)).toBe(words);
  });
});

describe("the store's document design", () => {
  it("is only read from an object, and unknown choices fall back to the defaults", () => {
    expect(normalizeDocumentDesign(null)).toBeNull();
    expect(normalizeDocumentDesign("tally")).toBeNull();
    const design = normalizeDocumentDesign({ template: "nope", pageSize: "Letter", accentColor: "red;}", margins: { top: 900 }, columns: { qty: false, total_amt: false } });
    expect(design).toMatchObject({ template: "general", pageSize: "A4", accentColor: "#2563eb", margins: { top: 40, left: 10 } });
    expect(design.columns.qty).toBe(false);
    expect(normalizeDocumentDesign(JSON.parse(JSON.stringify(design)))).toEqual(design);
  });

  it("is left alone when Thermal Receipts is saved", () => {
    expect(salesSettingsSectionPatch(settings({ documentDesign: { template: "tally" } }), "receipt")).not.toHaveProperty("documentDesign");
  });

  it.each(DOCUMENT_TEMPLATES)("%s prints every kind of document with its own numbers", (template) => {
    DOCUMENT_PREVIEWS.forEach(({ id }) => {
      const doc = samplePreview(id, company, settings());
      const text = page(buildDesignedDocumentHtml(doc, { template })).textContent;
      expect(text.toLowerCase()).toContain(doc.title.toLowerCase());
      expect(text).toContain(doc.number);
      expect(text).toContain("Tex & <b>Co</b>");
      expect(text).toContain("33ABCDE1234F1Z5");
      expect(text).toContain(doc.payment ? "15,000.00" : doc.lines[0].name);
      expect(text).not.toMatch(/undefined|null|NaN|\[object/);
    });
  });

  it("uses the chosen sheet, margins and watermark", () => {
    const html = buildDesignedDocumentHtml(samplePreview("pos_sale", company, settings()), { template: "general", pageSize: "A5", orientation: "landscape", margins: { left: 20 }, watermark: { enabled: true, text: "Paid" } });
    expect(readPageSetup(html)).toMatchObject({ widthMm: 210, heightMm: 148, margins: { top: 10, left: 20 }, watermark: { text: "Paid" } });
    expect(html).toContain("@page{size:210mm 148mm;margin:10mm 10mm 10mm 20mm}");
  });
});

describe("POS bills", () => {
  it("print in the design on A4, with the bill's own figures", () => {
    const html = buildPosSaleReceiptHtml(bill, settings({ documentDesign: { template: "tally" } }));
    const text = page(html).textContent;
    ["261223-0001", "Ravi", "சட்டை <i>", "Grand Total₹210.00", "Discount-₹20.00", "You saved ₹20.00.", "Points Balance12", "Credit Note CN1", "Returned Items - R1", "Old shirt", "a@b.test"].forEach((part) => expect(text).toContain(part));
    expect(text).not.toContain("ABCDE1234F "); // PAN is off unless chosen
    expect(page(markReprint(html, { count: 1, at: "2026-12-23T12:00:00", user: "Asha" }, { paper: "a4" })).textContent).toContain("DUPLICATE");
  });

  it("keep the standard A4 invoice without a design, and receipt paper always", () => {
    expect(readPageSetup(buildPosSaleReceiptHtml(bill, settings()))).toBeNull();
    expect(readPageSetup(buildPosSaleReceiptHtml(bill, settings({ receiptWidthInches: "3.5", documentDesign: { template: "tally" } })))).toBeNull();
  });
});

describe("dealer documents and orders", () => {
  const doc = {
    bill_no: "D1", invoice_date: "2026-12-20", status: "CANCELLED", customer: { name: "Dealer", city: "Erode" }, grand_total: 105, paid_amount: 5, balance: 100, remarks: "Handle with care",
    items: [{ product_name: "Belt", quantity: 1, price: 100, discount: 0, tax_amount: 5, total: 105 }], payments: [{ mode: "UPI", amount: 5, reference_no: "77" }],
  };

  it("print in the design when there is one", () => {
    const text = page(buildDocumentPrintHtml("dealer_invoice", doc, { companyInfo: company, design: { template: "classic" } })).textContent;
    ["(CANCELLED)", "D1", "Invoice Total₹105.00", "Balance Due₹100.00", "Payments: UPI ₹5.00 (77)", "Note: Handle with care", "CGST"].forEach((part) => expect(text).toContain(part));
    expect(text).not.toContain("HSN"); // no item has one
  });

  it("keep the standard layout when there is none", () => {
    expect(readPageSetup(buildDocumentPrintHtml("dealer_invoice", doc, { companyInfo: company }))).toBeNull();
  });
});
