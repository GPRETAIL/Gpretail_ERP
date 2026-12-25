import QRCode from "qrcode";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { buildPosReturnReceiptHtml, buildPosSaleReceiptHtml } from "../posReceiptHtml";
import { buildEscposReceiptBytes, isEscposReceiptEligible } from "../escposReceiptBuilder";
import { DEFAULT_DOCUMENT_DESIGN } from "../documentDesign";
import { amountStillDue, saleInvoiceDetails, slipQty } from "../slipValues";
import { DEFAULT_SALES_RECEIPT_CUSTOMIZATION, buildPaymentQrMarkup } from "@/features/sales/customisation/utils/salesReceiptCustomisation";

const settings = { ...DEFAULT_SALES_RECEIPT_CUSTOMIZATION, paymentUpiId: "store@okbank" };
const a4 = { ...settings, receiptWidthInches: "A4" };
const item = (extra) => ({ name: "Silk Saree", qty: 1, rate: 100, amount: 105, discountAmount: 0, taxPerc: 5, taxAmount: 5, baseAmount: 100, taxName: "GST 5", ...extra });
const bill = {
  storeName: "Coffee 1", storeAddress: "12 Bazaar St", billNo: "261205-0001", dateTime: "2026-12-05T16:05:00", customerName: "Bala Traders",
  items: [item()], billAmount: 100, taxAmount: 5, total: 105, paidAmount: 0, receivedAmount: 0, message: "Thank you!",
};
const lines = (data, kind = "sale", custom = settings) => new TextDecoder().decode(buildEscposReceiptBytes(data, custom, { kind })).split("\n");
const line = (rows, word) => rows.find((row) => row.includes(word))?.trim();
const pageText = (html) => new DOMParser().parseFromString(html, "text/html").body.textContent.replace(/\s+/g, " ");
const cells = (html) => [...new DOMParser().parseFromString(html, "text/html").querySelectorAll("td.num")].map((cell) => cell.textContent.trim());

describe("quantity of cut goods", () => {
  it.each([[2, "2"], ["2.000", "2"], [2.5, "2.5"], ["0.125", "0.125"], [0.1 + 0.2, "0.3"], [undefined, "0"]])("%s prints as %s", (value, printed) => expect(slipQty(value)).toBe(printed));

  it("is not rounded on the bill, on goods taken back, or on the return slip", () => {
    const cut = { ...bill, items: [item({ qty: 2.5, amount: 262.5 })], returnItems: [{ name: "Old Cloth", qty: 1.25, amount: 50 }] };
    expect(cells(buildPosSaleReceiptHtml(cut, settings))).toEqual(expect.arrayContaining(["2.5", "1.25"]));
    expect(cells(buildPosReturnReceiptHtml(cut, settings))).toContain("2.5");
    expect(line(lines(cut), "Silk Saree")).toMatch(/2\.5 +100\.00 +262\.50$/);
    expect(line(lines(cut), "Old Cloth")).toMatch(/1\.25 +50\.00$/);
    const third = (qty) => cells(buildPosSaleReceiptHtml({ ...bill, items: [item({ qty })] }, a4));
    expect(third(2.5)).toContain("2.50");
    expect(third(0.125)).toContain("0.125");
  });
});

describe("printer text", () => {
  it("keeps every digit of a price of 10,000 and more, on the narrowest paper too", () => {
    const dear = { ...bill, items: [item({ qty: 5, rate: 25000, amount: 131250, baseAmount: 125000, taxAmount: 6250 })] };
    ["2.5", "3.0"].forEach((receiptWidthInches) => {
      const rows = lines(dear, "sale", { ...settings, receiptWidthInches });
      expect(line(rows, "25000.00")).toMatch(/ 5 +25000\.00 +131250\.00$/);
      expect(line(rows, "GST 5")).toMatch(/5\.00 +125000\.00 +6250\.00$/);
      expect(line(rows, "131250.00").length).toBeLessThanOrEqual(receiptWidthInches === "2.5" ? 36 : 42); // characters on the paper
    });
  });

  it("has the credit note of a return and the points of a bill", () => {
    const creditNote = { display_number: "CN261205-0001", amount: 210, expires_on: "2027-03-05" };
    const back = lines({ ...bill, creditNote }, "return");
    expect(line(back, "Number")).toMatch(/CN261205-0001$/);
    expect(line(back, "Value")).toMatch(/210\.00$/);
    expect(line(back, "Valid Until")).toMatch(/2027-03-05$/);
    expect(back.join("\n")).not.toContain("Points");
    const points = lines({ ...bill, loyalty: { redeemed: 100, earned: 9, balance: 318 } });
    expect([line(points, "Points Redeemed"), line(points, "Points Earned"), line(points, "Points Balance")].map((row) => row.split(" ").pop())).toEqual(["100", "9", "318"]);
  });

  it("is not used when a printed text has letters the printer cannot read", () => {
    expect(isEscposReceiptEligible(bill, settings)).toBe(true);
    [{ items: [item({ name: "முருகன் சேலை" })] }, { customerName: "René" }, { message: "Save ₹50" }, { storeAddress: "12\u00a0Bazaar St" }, { returnItems: [{ name: "சட்டை" }] }]
      .forEach((extra) => expect(isEscposReceiptEligible({ ...bill, ...extra }, settings)).toBe(false));
  });

  it("breaks a long address between words", () => {
    const rows = lines({ ...bill, storeAddress: "12 Bazaar Street, Near Clock Tower, Erode, Tamil Nadu, 638001" });
    const at = rows.findIndex((row) => row.includes("12 Bazaar Street"));
    expect(rows.slice(at, at + 2).map((row) => row.replace(/[^\x20-\x7e]/g, "").replace(/^!E/, ""))).toEqual([expect.stringMatching(/Erode,$/), "Tamil Nadu, 638001"]);
  });
});

it("a return of an unpaid bill says what came off the balance and what was paid back", () => {
  const back = { ...bill, total: -500, dueAdjusted: 300, refundPaid: 200 };
  expect(pageText(buildPosReturnReceiptHtml(back, settings))).toContain("Off Bill Balance300.00Paid Back200.00");
  expect(line(lines(back, "return"), "Off Bill Balance")).toMatch(/300\.00$/);
  expect(pageText(buildPosReturnReceiptHtml({ ...back, dueAdjusted: 0 }, settings))).not.toContain("Paid Back");
});

describe("the date", () => {
  const real = { date: Date.prototype.toLocaleDateString, time: Date.prototype.toLocaleTimeString };
  beforeEach(() => {
    // A browser in English (United States).
    vi.spyOn(Date.prototype, "toLocaleDateString").mockImplementation(function (locale, options) { return real.date.call(this, locale || "en-US", options); });
    vi.spyOn(Date.prototype, "toLocaleTimeString").mockImplementation(function (locale, options) { return real.time.call(this, locale?.length ? locale : "en-US", options); });
  });
  afterEach(() => vi.restoreAllMocks());

  it("is day first on every slip, whatever the browser's language", () => {
    const pages = [buildPosSaleReceiptHtml(bill, settings), buildPosSaleReceiptHtml(bill, a4), buildPosReturnReceiptHtml(bill, settings)].map(pageText);
    [...pages, lines(bill).join("\n"), lines(bill, "return").join("\n")].forEach((text) => {
      expect(text).toContain("5/12/2026");
      expect(text).toContain("04:05 pm");
      expect(text).not.toContain("12/5/2026");
    });
  });
});

describe("A4 tax invoice", () => {
  const customer = { name: "Bala Traders", billing_name: "Bala Traders & Co", address: "9 Bazaar St", city: "Erode", pincode: "638001", gstin: "33AAAPL1231C1Z5" };
  const saved = { customer, igst: false, place_of_supply: "33-Tamil Nadu", remaining_amount: 0 };
  const odd = { ...bill, items: [item({ taxAmount: 4.55 })] };
  const invoice = (sale, custom = a4) => pageText(buildPosSaleReceiptHtml({ ...odd, ...saleInvoiceDetails(sale) }, custom));

  it.each([["the standard layout", a4], ["the store's design", { ...a4, documentDesign: DEFAULT_DOCUMENT_DESIGN }]])("has the customer's GSTIN, address, place of supply and tax split, in %s", (_, custom) => {
    const text = invoice(saved, custom);
    ["Bala Traders & Co", "33AAAPL1231C1Z5", "9 Bazaar St, Erode, 638001", "33-Tamil Nadu", "CGST", "SGST", "2.28", "2.27", "4.55"].forEach((part) => expect(text).toContain(part));
    expect(text).not.toContain("IGST");
    const other = invoice({ ...saved, igst: true, place_of_supply: "29-Karnataka" }, custom);
    expect(other).toContain("IGST");
    expect(other).toContain("29-Karnataka");
    expect(other).not.toMatch(/CGST|SGST/);
  });

  it("leaves out a city that is only its Configuration number, and a place that is not known", () => {
    const text = invoice({ ...saved, customer: { ...customer, city: "6" }, place_of_supply: undefined });
    expect(text).toContain("9 Bazaar St, 638001");
    expect(text).not.toContain("Place of Supply");
  });

  it("adds nothing to receipt paper", () => {
    expect(buildPosSaleReceiptHtml({ ...odd, ...saleInvoiceDetails(saved) }, settings)).toBe(buildPosSaleReceiptHtml(odd, settings));
  });
});

describe("Scan to Pay", () => {
  afterEach(() => vi.restoreAllMocks());
  const asked = (make) => {
    const create = vi.spyOn(QRCode, "create");
    make();
    const uri = create.mock.calls.map(([text]) => String(text)).find((text) => text.startsWith("upi:"));
    create.mockRestore();
    return uri ? new URL(uri).searchParams.get("am") : null;
  };

  it("works out what is still due", () => {
    expect(amountStillDue({ total: 472.5 })).toBe(472.5); // a sample bill
    expect(amountStillDue({ total: 472.5, receivedAmount: 100 })).toBe(372.5);
    expect(amountStillDue({ total: 500, receivedAmount: 100, returnItems: [{ amount: 150 }], returnAdjustment: -150 })).toBe(250);
    expect(amountStillDue({ total: 500, receivedAmount: 600 })).toBe(0);
    expect(amountStillDue({ total: 500, receivedAmount: 0, dueAmount: 120 })).toBe(120);
  });

  it("asks for the amount still due, and is left out of a paid bill", async () => {
    const paymentQrMarkup = await buildPaymentQrMarkup(settings, { billAmount: 105, billNo: bill.billNo, storeName: bill.storeName });
    const page = (receivedAmount, custom = settings) => buildPosSaleReceiptHtml({ ...bill, receivedAmount, paymentQrMarkup }, custom);
    [settings, a4, { ...a4, documentDesign: DEFAULT_DOCUMENT_DESIGN }].forEach((custom) => {
      expect(page(0, custom)).toContain(paymentQrMarkup);
      expect(asked(() => page(40, custom))).toBe("65.00");
      expect(page(40, custom)).toContain("Scan to Pay");
      expect(page(40, custom)).not.toContain(paymentQrMarkup);
      expect(page(105, custom)).not.toContain("Scan to Pay");
    });
    const size = /width="(\d+)" height="\1" style="[^"]*"/;
    expect(size.exec(page(40))[0]).toBe(size.exec(paymentQrMarkup)[0]);
  });

  it("does the same on printer text", () => {
    expect(asked(() => lines(bill))).toBe("105.00");
    expect(asked(() => lines({ ...bill, receivedAmount: 40 }))).toBe("65.00");
    expect(lines({ ...bill, receivedAmount: 105 }).join("\n")).not.toContain("Scan to Pay");
  });
});
