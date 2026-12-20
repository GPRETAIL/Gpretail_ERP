import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { buildPosSaleReceiptHtml } from "@/features/printing/utils/posReceiptHtml";
import { printPosSaleReceipt } from "@/features/printing/utils/posSaleReceiptPrinter";

vi.mock("@/features/printing/utils/receiptCompanyInfo", () => ({
  fetchReceiptCompanyInfo: vi.fn(async () => ({ name: "Main", address: "", phone: "", gstin: "" })),
  requireReceiptStoreName: vi.fn(() => "Main"),
  getReceiptCompanyId: vi.fn(() => 7),
}));
vi.mock("@/features/printing/utils/posReceiptHtml", () => ({ buildPosSaleReceiptHtml: vi.fn(() => "<html><body>Receipt 201226-0001</body></html>") }));
vi.mock("@/features/sales/customisation/utils/salesReceiptCustomisation", async (actual) => ({
  ...(await actual()),
  fetchSalesReceiptCustomization: vi.fn(async () => ({ printMode: "direct", receiptWidthInches: "3.0", posReceiptPrintCopies: 1 })),
}));

const SALE = { id: 1, bill_no: "201226-0001", items: [], grand_total: 100 };
let print;

beforeEach(() => {
  vi.clearAllMocks();
  print = vi.fn();
  vi.spyOn(HTMLIFrameElement.prototype, "contentWindow", "get").mockImplementation(function () {
    const win = this.contentDocument?.defaultView;
    if (win) win.print = print;
    return win;
  });
});
afterEach(() => {
  document.querySelectorAll('iframe[title="Receipt print"]').forEach((frame) => frame.remove());
  vi.restoreAllMocks();
});

it("uses the print dialog quietly when the print agent cannot be reached from the phone", async () => {
  const queuePrintHtml = vi.fn(async () => null);
  const sentBy = await printPosSaleReceipt(SALE, { api: {}, authUser: { company_id: 7 }, queuePrintHtml, printMode: "direct", fallbackToBrowser: true });
  expect(sentBy).toBe("browser");
  expect(queuePrintHtml).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ quiet: true }));
  expect(document.querySelector('iframe[title="Receipt print"]')).not.toBeNull();
});

it("reports the agent only when it took the job", async () => {
  const queuePrintHtml = vi.fn(async () => "job-1");
  const sentBy = await printPosSaleReceipt(SALE, { api: {}, authUser: { company_id: 7 }, queuePrintHtml, printMode: "direct", fallbackToBrowser: true });
  expect(sentBy).toBe("agent");
  expect(document.querySelector('iframe[title="Receipt print"]')).toBeNull();
});

it("goes straight to the print dialog on the phone's default, even when the store prints through the agent", async () => {
  const queuePrintHtml = vi.fn();
  const sentBy = await printPosSaleReceipt(SALE, { api: {}, authUser: { company_id: 7 }, queuePrintHtml, printMode: "browser", receiptWidthInches: "2.5", fallbackToBrowser: true });
  expect(sentBy).toBe("browser");
  expect(queuePrintHtml).not.toHaveBeenCalled();
  expect(buildPosSaleReceiptHtml.mock.calls[0][1]).toMatchObject({ receiptWidthInches: "2.5" });
});

it("keeps the web's behaviour: no fallback, and the store's own width", async () => {
  const queuePrintHtml = vi.fn(async () => null);
  const sentBy = await printPosSaleReceipt(SALE, { api: {}, authUser: { company_id: 7 }, queuePrintHtml });
  expect(sentBy).toBeNull();
  expect(queuePrintHtml).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ quiet: false }));
  expect(document.querySelector('iframe[title="Receipt print"]')).toBeNull();
  expect(buildPosSaleReceiptHtml.mock.calls[0][1]).toMatchObject({ receiptWidthInches: "3.0" });
});
