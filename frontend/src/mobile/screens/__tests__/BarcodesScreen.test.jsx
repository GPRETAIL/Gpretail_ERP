import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import api from "@/shared/api/apiClient";
import { MobileAccessContext } from "@/mobile/utils/mobileAccessContext";
import { buildBarcodeSheetPreviewHtml } from "@/features/warehouse/barcodes/BarcodeGeneration";
import BarcodesScreen from "../BarcodesScreen";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }));
vi.mock("@/features/warehouse/barcodes/utils/barcodeCustomisation", async (actual) => ({
  ...(await actual()),
  fetchWarehouseBarcodeCustomization: vi.fn(async () => ({ codeType: "barcode", printMode: "direct", labelsPerRow: 2 })),
}));
vi.mock("@/features/warehouse/barcodes/BarcodeGeneration", async (actual) => ({
  ...(await actual()),
  buildLabelQrSources: vi.fn(async () => ({})),
  buildBarcodeSheetPreviewHtml: vi.fn(() => "<html><body><div class='sheet'>labels</div></body></html>"),
}));

const PURCHASE = {
  id: 9, purchase_no: "PUR-0009", supplier: { name: "Alpha Traders" },
  items: [
    { id: 51, product_id: 31, product: { name: "Cotton Shirt" }, qty: 3, cost: 300, price: 499, size: "M" },
    { id: 52, product_id: 32, product: { name: "Linen Kurta" }, qty: 2, cost: 400, price: 699, size: "" },
  ],
};
let codes = [];

const renderScreen = (record, onNavigate = vi.fn()) => render(
  <MobileAccessContext.Provider value={{ screens: ["barcodes"], store: { id: 7, name: "Main" }, stores: [] }}>
    <BarcodesScreen record={record} onNavigate={onNavigate} />
  </MobileAccessContext.Provider>,
);

beforeEach(() => {
  vi.clearAllMocks();
  codes = [{ id: 1, barcode: "1000001", direct_purchase_item_id: 51, mrp: 499, selling_price: 499, final_price: 499 }];
  api.get.mockImplementation(async (url) => {
    if (url === "/direct-purchases") return { data: { data: { data: [{ ...PURCHASE, barcodes_count: 0, purchase_date: "2026-12-20" }] } } };
    if (url === "/transport-entries") return { data: { data: { data: [{ id: 5, lr_no: "LR-0005", status: "barcode_generated" }] } } };
    if (url === "/direct-purchases/9") return { data: { data: PURCHASE } };
    if (url === "/barcodes") return { data: { data: codes } };
    return { data: { data: [] } };
  });
  api.put.mockResolvedValue({ data: { success: true } });
});
afterEach(cleanup);

it("lists purchases and LRs with whether their barcodes are made, and opens one", async () => {
  const onNavigate = vi.fn();
  renderScreen(null, onNavigate);
  expect(await screen.findByText("Needs barcodes")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: /PUR-0009/ }));
  expect(onNavigate).toHaveBeenCalledWith("barcodes", { kind: "direct", id: 9 });

  fireEvent.click(screen.getByRole("button", { name: "LR goods" }));
  expect(await screen.findByText("Barcodes made")).toBeInTheDocument();
  expect(screen.getByText("LR LR-0005")).toBeInTheDocument();
});

it("makes barcodes only for the goods without them, which puts the purchase into stock", async () => {
  api.post.mockImplementation(async () => {
    codes = [...codes, { id: 2, barcode: "1000002", direct_purchase_item_id: 52 }, { id: 3, barcode: "1000003", direct_purchase_item_id: 52 }];
    return { data: { data: { created: [{}, {}], skipped: [] } } };
  });
  renderScreen({ kind: "direct", id: 9 });
  expect(await screen.findByText("PUR-0009")).toBeInTheDocument();
  expect(screen.getByText("No barcode")).toBeInTheDocument();
  fireEvent.click(await screen.findByRole("button", { name: "Make 2 barcodes" }));

  expect(await screen.findByRole("status")).toHaveTextContent("2 barcodes are made, and the goods are in stock.");
  expect(api.post).toHaveBeenCalledWith("/barcodes/generate", {
    directPurchaseId: 9, codeType: "barcode",
    items: [expect.objectContaining({ sourceItemId: "52", directPurchaseItemId: 52, productId: 32, productName: "Linen Kurta", qty: 2, mrp: 699, finalPrice: 699 })],
  });
  expect(api.put).toHaveBeenCalledWith("/direct-purchases/9", { invoiceWorkflowStatus: "invoice_progress" });
  await waitFor(() => expect(screen.queryByText("No barcode")).toBeNull());
});

it("previews every label in the app and prints the sheet from there, with no pop-up window", async () => {
  const open = vi.spyOn(window, "open");
  renderScreen({ kind: "direct", id: 9 });
  const printLabels = await screen.findByRole("button", { name: /Print 3 labels/ });
  await waitFor(() => expect(printLabels).toBeEnabled());
  fireEvent.click(printLabels);

  const sheet = await screen.findByTitle("Label sheet");
  const call = buildBarcodeSheetPreviewHtml.mock.calls.at(-1)[0];
  expect(call.labels.map((label) => label.codeValue)).toEqual(["1000001", "1000001", "1000001"]);
  expect(call.storeName).toBe("Main");
  const print = vi.fn();
  Object.defineProperty(sheet, "contentWindow", { value: { focus: vi.fn(), print } });
  fireEvent.click(screen.getByRole("button", { name: "Print" }));
  expect(print).toHaveBeenCalled();
  expect(open).not.toHaveBeenCalled();

  fireEvent.click(screen.getByRole("button", { name: "Close preview" }));
  expect(screen.queryByTitle("Label sheet")).toBeNull();
});

it("keeps a completed purchase completed when more barcodes are made", async () => {
  const usual = api.get.getMockImplementation();
  api.get.mockImplementation(async (url) => (url === "/direct-purchases/9" ? { data: { data: { ...PURCHASE, invoice_workflow_status: "invoice_completed" } } } : usual(url)));
  api.post.mockResolvedValue({ data: { data: { created: [{}, {}], skipped: [] } } });
  renderScreen({ kind: "direct", id: 9 });
  fireEvent.click(await screen.findByRole("button", { name: "Make 2 barcodes" }));
  await waitFor(() => expect(api.put).toHaveBeenCalledWith("/direct-purchases/9", { invoiceWorkflowStatus: "invoice_completed" }));
});
