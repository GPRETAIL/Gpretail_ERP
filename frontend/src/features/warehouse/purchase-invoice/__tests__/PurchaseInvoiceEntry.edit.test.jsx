import { beforeEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import api from "@/shared/api/apiClient";
import PurchaseInvoiceEntry from "../PurchaseInvoiceEntry";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn(), defaults: {} } }));
vi.mock("react-redux", async (original) => ({ ...(await original()), useSelector: () => ({}), useDispatch: () => vi.fn() }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ printHtml: vi.fn() }) }));

const invoice = {
  id: 5, company_id: 1, company: { id: 1, name: "Main Store" }, supplier_id: 2, supplier: { id: 2, name: "Surat Mill" }, invoice_no: "INV-9", entry_date: "2026-12-20", invoice_date: "2026-12-19",
  lr_entry_no: "12", lr_no: "LR-501", transport_entry_id: 7, bill_value: 1050, net_amount: 1050, base_amount: 1000, tax_charges: 50,
  // As the server keeps a line: without its tax value.
  items: [{ type: "Amount", amount_on: 1000, dis_perc: 0, discount: 0, tax_id: 3, tax_perc: 5, net_amount: 1050 }],
};

beforeEach(() => {
  cleanup();
  api.get.mockImplementation((url) => Promise.resolve({ data: { success: true, data: url === "/invoices/5" ? invoice : [] } }));
  api.put.mockResolvedValue({ data: { success: true } });
});

it("an invoice opened from the search shows its tax, and saving it keeps its LR number", async () => {
  render(<MemoryRouter initialEntries={["/warehouse/invoice?invoice_id=5"]}><PurchaseInvoiceEntry /></MemoryRouter>);
  expect((await screen.findAllByText(/50\.00 @ 5%/, {}, { timeout: 20000 })).length).toBeGreaterThan(0);

  fireEvent.click(screen.getByRole("button", { name: "Save" }));
  await waitFor(() => expect(api.put).toHaveBeenCalled());
  const [url, payload] = api.put.mock.calls[0];
  expect(url).toBe("/invoices/5");
  expect([payload.lrEntryNo, payload.lrNo, payload.netAmount]).toEqual(["12", "LR-501", 1050]);
});
