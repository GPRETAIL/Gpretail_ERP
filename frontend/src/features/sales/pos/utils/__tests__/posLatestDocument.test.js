import { expect, it, vi } from "vitest";
import { formatLatestPosDocumentLabel, formatLatestPosDocumentNumber, loadLatestPosDocument } from "@/features/sales/pos/utils/posLatestDocument";
const { get } = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get } }));

it("uses one lightweight request for the last bill instead of four list requests", async () => {
  get.mockResolvedValue({ data: { data: { id: 5, type: "sale", bill_no: "261027-0005", grand_total: 123, documentAt: "2026-10-27T00:00:00Z" } } });
  const bill = await loadLatestPosDocument();
  expect(get).toHaveBeenCalledExactlyOnceWith("/pos-sales/latest-document");
  expect(bill.amount).toBe(123);
  expect(bill.documentAt).toBe("2026-10-27T00:00:00Z");
});

it("shows a return by its own short number", () => {
  const doc = { id: 57, type: "return", return_no: "RET-MAIN-20261225-0002" };
  expect(formatLatestPosDocumentNumber(doc)).toBe("RR/57");
  expect(formatLatestPosDocumentLabel(doc)).toBe("POS Return RR/57");
  expect(formatLatestPosDocumentNumber({ ...doc, display_return_no: "RO/9" })).toBe("RO/9");
});
