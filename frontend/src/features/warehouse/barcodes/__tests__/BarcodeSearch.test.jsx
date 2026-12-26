import { beforeEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";

const mocks = vi.hoisted(() => ({ get: vi.fn(), navigate: vi.fn(), print: vi.fn(), printHtml: vi.fn(), service: { printers: ["HP Laser", { name: "TVSE Label" }], printerRoutes: [{ printer_function: "barcode", printer_name: "TVSE Label" }] } }));
vi.mock("react-router-dom", async original => ({ ...await original(), useNavigate: () => mocks.navigate }));
vi.mock("react-redux", () => ({ useSelector: selector => selector({ auth: { user: { company_id: 3, company_name: "Coffee 1" } } }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: mocks.get } }));
vi.mock("@/shared/utils/tablePreferences", () => ({ fetchTablePreference: vi.fn().mockResolvedValue(null), saveTablePreference: vi.fn() }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ printHtml: mocks.printHtml, connected: true, printer: mocks.service }) }));
vi.mock("@/features/warehouse/barcodes/utils/barcodeCustomisation", () => ({
  DEFAULT_WAREHOUSE_BARCODE_CUSTOMIZATION: { codeType: "barcode" },
  fetchWarehouseBarcodeCustomization: vi.fn().mockResolvedValue({ codeType: "barcode", printMode: "direct" }),
}));
vi.mock("@/features/warehouse/barcodes/BarcodeGeneration", () => ({
  buildStickerLabels: ({ barcodeRows, printAs }) => barcodeRows.map(row => ({ key: row.id, codeValue: row.barcode, codeType: printAs || "barcode" })),
  buildLabelQrSources: vi.fn().mockResolvedValue({}),
  buildBarcodeSheetPreviewHtml: ({ labels }) => `<html><head></head><body>${labels.map(l => l.codeValue).join(" ")}</body></html>`,
  printWarehouseBarcodeLabels: (...args) => mocks.print(...args),
}));
import { fetchWarehouseBarcodeCustomization } from "@/features/warehouse/barcodes/utils/barcodeCustomisation";
import BarcodeSearch from "@/features/warehouse/barcodes/BarcodeSearch";

const rows = [
  { id: 11, barcode: "SC00011", product: { name: "Latte Mug" }, mrp: 250, final_price: 225, direct_purchase: { invoice_no: "INV-9" } },
  { id: 12, barcode: "SC00012", product: { name: "Latte Mug" }, mrp: 250, final_price: 225, direct_purchase: { invoice_no: "INV-9" } },
];

beforeEach(() => {
  cleanup(); vi.clearAllMocks();
  mocks.get.mockResolvedValue({ data: { data: rows, pagination: { mode: "offset", total: 2, total_pages: 1 } } });
  mocks.print.mockResolvedValue({ ok: true, message: "Barcode sticker sheet sent to the local printer connector." });
});

const renderAt = (url) => render(<MemoryRouter initialEntries={[url]}><BarcodeSearch /></MemoryRouter>);

it("filters to the entry it was opened for and reprints the selected existing barcodes", async () => {
  renderAt("/warehouse/barcode/search?direct_purchase_id=7&label=DP-7");
  await screen.findByText("SC00011");
  expect(mocks.get).toHaveBeenCalledWith("/barcodes", expect.objectContaining({ params: expect.objectContaining({ direct_purchase_id: "7" }) }));
  expect(screen.getByText("Entry: DP-7")).toBeTruthy();

  fireEvent.click(screen.getByRole("checkbox", { name: "Select barcode SC00012" }));
  fireEvent.click(screen.getByRole("button", { name: "Print selected (1)" }));

  await waitFor(() => expect(mocks.print).toHaveBeenCalledTimes(1));
  const call = mocks.print.mock.calls[0][0];
  expect(call.labels.map(label => label.codeValue)).toEqual(["SC00012"]);
  expect(call.storeName).toBe("Coffee 1");
  expect(call.jobName).toBe("Reprint SC00012");
  expect(mocks.navigate).not.toHaveBeenCalledWith(expect.stringContaining("/warehouse/barcode?"));
});

it("reprints a single row from its print button without going to barcode generation", async () => {
  renderAt("/warehouse/barcode/search");
  await screen.findByText("SC00011");
  fireEvent.click(screen.getByRole("button", { name: "Reprint SC00011" }));
  await waitFor(() => expect(mocks.print).toHaveBeenCalledTimes(1));
  expect(mocks.print.mock.calls[0][0].labels.map(label => label.codeValue)).toEqual(["SC00011"]);
  expect(mocks.navigate).not.toHaveBeenCalled();
});

it("reprints barcode stickers as QR codes when QR is chosen", async () => {
  renderAt("/warehouse/barcode/search");
  await screen.findByText("SC00011");
  fireEvent.mouseDown(screen.getByRole("combobox", { name: "Print as" }));
  fireEvent.click(await screen.findByRole("option", { name: "QR code" }));
  fireEvent.click(screen.getByRole("button", { name: "Reprint SC00011" }));
  await waitFor(() => expect(mocks.print).toHaveBeenCalledTimes(1));
  expect(mocks.print.mock.calls[0][0].labels.map(label => `${label.codeValue}:${label.codeType}`)).toEqual(["SC00011:code"]);
});

it("prints every sticker of a chosen invoice, not only the page shown, and leaves out sold pieces", async () => {
  // Newest first, in two replies, the way the server sends a long list.
  const label = (id, more) => ({ id, barcode: `SC${id}`, product: { name: "Shirt" }, is_active: true, ...more });
  mocks.get.mockImplementation((url, { params } = {}) => {
    if (url === "/barcodes/invoices") return Promise.resolve({ data: { data: [{ source: "direct_purchase_id", source_id: 7, invoice_no: "INV-9", supplier_name: "Mill", date: null, labels: 3 }] } });
    if (params?.batch) return Promise.resolve({ data: params.before_id ? { data: [label(2, { is_active: false }), label(1)] } : { data: [label(4), label(3)], next_before_id: 3 } });
    return Promise.resolve({ data: { data: rows, pagination: { mode: "offset", total: 2, total_pages: 1 } } });
  });
  renderAt("/warehouse/barcode/search");
  await screen.findByText("SC00011");
  expect(screen.getByRole("button", { name: "Print whole invoice" })).toBeDisabled();

  fireEvent.click(screen.getByText("Choose an invoice..."));
  fireEvent.click(await screen.findByText("INV-9 | Mill | 3 stickers"));
  await waitFor(() => expect(mocks.get).toHaveBeenCalledWith("/barcodes", expect.objectContaining({ params: expect.objectContaining({ direct_purchase_id: "7" }) })));
  fireEvent.click(screen.getByRole("button", { name: "Print whole invoice" }));

  expect(await screen.findByText("Whole invoice INV-9")).toBeTruthy();
  expect(screen.getByText("Sold or sent back pieces are left out: 1.")).toBeTruthy();
  expect(mocks.print).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole("button", { name: "Print 3" }));
  await waitFor(() => expect(mocks.print).toHaveBeenCalledTimes(1));
  expect(mocks.print.mock.calls[0][0].labels.map(l => l.codeValue)).toEqual(["SC1", "SC3", "SC4"]);
  expect(mocks.print.mock.calls[0][0].jobName).toBe("Invoice INV-9");
});

it("shows the stickers inside the app first when that is set, and prints the chosen range and copies to the label printer", async () => {
  fetchWarehouseBarcodeCustomization.mockResolvedValueOnce({ codeType: "barcode", printMode: "browser" });
  renderAt("/warehouse/barcode/search");
  await screen.findByText("SC00011");
  fireEvent.click(screen.getByRole("checkbox", { name: "Select barcode SC00011" }));
  fireEvent.click(screen.getByRole("checkbox", { name: "Select barcode SC00012" }));
  fireEvent.click(screen.getByRole("button", { name: "Print selected (2)" }));

  await waitFor(() => expect(screen.getByTitle("Sticker preview").getAttribute("srcdoc")).toContain("SC00011 SC00012"));
  expect(mocks.print).not.toHaveBeenCalled();
  expect(screen.getByRole("combobox", { name: "Printer" })).toHaveTextContent("TVSE Label");
  fireEvent.change(screen.getByLabelText("From sticker"), { target: { value: "2" } });
  fireEvent.change(screen.getByLabelText("Copies of each"), { target: { value: "3" } });
  fireEvent.click(screen.getByRole("button", { name: "Print 3" }));

  await waitFor(() => expect(mocks.print).toHaveBeenCalledTimes(1));
  const call = mocks.print.mock.calls[0][0];
  expect(call.labels.map(l => l.codeValue)).toEqual(["SC00012", "SC00012", "SC00012"]);
  expect([call.printerName, call.customization.printMode]).toEqual(["TVSE Label", "direct"]);
  await waitFor(() => expect(screen.queryByTitle("Sticker preview")).toBeNull());
});
