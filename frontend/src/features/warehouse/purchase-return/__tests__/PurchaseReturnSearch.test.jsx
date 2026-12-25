import { beforeEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import api from "@/shared/api/apiClient";
import PurchaseReturnSearch from "../PurchaseReturnSearch";

const printHtml = vi.fn();
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), delete: vi.fn() } }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ printHtml }) }));
vi.mock("@/shared/components/ExportBottomSheet", () => ({ default: ({ onExportRows }) => <button onClick={onExportRows}>Export</button> }));
vi.mock("@/shared/utils/tablePreferences", () => ({ fetchTablePreference: vi.fn().mockResolvedValue(null), saveTablePreference: vi.fn() }));
vi.mock("@/shared/hooks/useRowVirtualization", () => ({
  default: ({ count }) => ({ virtualItems: Array.from({ length: count }, (_, index) => ({ index, start: index * 33, end: (index + 1) * 33 })), totalSize: count * 33, scrollToOffset: () => {}, scrollToIndex: () => {} }),
}));

const saved = (id, transport) => ({
  id, return_no: `PRET-${id}`, return_date: "2026-12-20T00:00:00.000000Z", store_id: 1, store: { id: 1, name: "Main Store" }, supplier: { name: "Return Mill" },
  transport: { name: transport }, lr_no: "LR-77", subtotal: "1000.00", discount_amount: "100.00", packing_price: "100.00", tax_amount: "50.00", total_amount: "1050.00",
  items: [{ id: 9, quantity: "2.000", rate: "500.00", tax_amount: "45.00", total: "945.00", barcode: { barcode: "LABEL-1", design_no: "D9" }, product: { name: "Saree", barcode: "PRODUCT-CODE" } }],
});
const all = [saved(1, "KPN"), saved(2, "ABT")];
const wholeListReads = () => api.get.mock.calls.filter(([, config]) => config?.params?.all).map(([, config]) => config.params);

beforeEach(async () => {
  cleanup();
  printHtml.mockReset();
  api.get.mockReset();
  api.get.mockImplementation((url, { params = {} } = {}) => Promise.resolve({ data: params.all ? { success: true, data: all, next_before_id: null }
    : { success: true, data: all.slice(0, 1), pagination: { mode: "offset", total: 2, total_pages: 2 } } }));
  render(<MemoryRouter><PurchaseReturnSearch /></MemoryRouter>);
  await screen.findByText("PRET-1", {}, { timeout: 20000 });
});

it("shows the store, transport and quantity, and opens the saved return instead of a blank form", async () => {
  expect(screen.getByText("Main Store")).toBeTruthy();
  expect(screen.getByText("KPN")).toBeTruthy();
  expect(screen.getByText("20/12/2026")).toBeTruthy();
  fireEvent.click(screen.getByTitle("Open"));
  const view = within(await screen.findByRole("dialog"));
  expect(view.getByText("LABEL-1")).toBeTruthy();
  expect(view.getByText("LR-77")).toBeTruthy();
  fireEvent.click(view.getByRole("button", { name: "Print" }));
  const [html] = printHtml.mock.calls[0];
  for (const text of ["LABEL-1", "20/12/2026", "Main Store", "KPN", "1050.00"]) expect(html).toContain(text);
  expect(html).not.toContain("PRODUCT-CODE");
});

it("filters every return by the column, and exports only what the search on screen finds", async () => {
  fireEvent.click(screen.getByTitle("Filter Transport"));
  fireEvent.change(screen.getByPlaceholderText("Enter filter value"), { target: { value: "ABT" } });
  await waitFor(() => { expect(screen.queryByText("PRET-2")).toBeTruthy(); expect(screen.queryByText("PRET-1")).toBeNull(); }, { timeout: 20000 });

  fireEvent.change(screen.getByPlaceholderText("Search in purchase return fields..."), { target: { value: "mill" } });
  await waitFor(() => expect(api.get.mock.calls.some(([, config]) => config?.params?.search === "mill")).toBe(true), { timeout: 20000 });
  api.get.mockClear();
  fireEvent.click(screen.getByText("Export"));
  await waitFor(() => expect(wholeListReads().at(-1)?.search).toBe("mill"));
});
