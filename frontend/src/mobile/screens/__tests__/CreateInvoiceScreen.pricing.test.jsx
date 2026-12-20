import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import api from "@/shared/api/apiClient";

vi.mock("react-redux", () => ({ useSelector: (select) => select({ auth: { user: { id: 1, store_id: 1 } } }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock("../../offline/db", () => ({ saveDraft: vi.fn(), addToSyncQueue: vi.fn(), getCachedData: vi.fn(), setCachedData: vi.fn() }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ queuePrintHtml: vi.fn() }) }));
vi.mock("../../hooks/useHaptics", () => ({ default: () => ({ vibrate: vi.fn() }) }));
vi.mock("../../hooks/useNativeShare", () => ({ default: () => ({ isSupported: false, shareFile: vi.fn() }) }));
vi.mock("@/features/printing/utils/htmlToPdf", () => ({ getHtmlAsPdfBlob: vi.fn() }));
vi.mock("@/features/printing/utils/posSaleReceiptPrinter", () => ({ printPosSaleReceipt: vi.fn(), buildPosSaleReceiptHtmlForSale: vi.fn() }));
vi.mock("@/features/sales/customisation/utils/salesReceiptCustomisation", () => ({ fetchSalesReceiptCustomization: () => new Promise(() => {}), buildUpiPaymentUri: () => "upi:test" }));
import CreateInvoiceScreen from "../CreateInvoiceScreen";

const products = [
  { id: 1, name: "Rice bag", sku: "RICE", selling_price: "100.00", sales_tax: { rate: "5.00" } },
  { id: 2, name: "Soap", sku: "SOAP", selling_price: "50.00", sales_tax: { rate: "18.00" } },
];

beforeEach(() => {
  vi.clearAllMocks();
  vi.stubGlobal("BarcodeDetector", undefined);
  Object.defineProperty(navigator, "onLine", { configurable: true, value: true });
  api.get.mockImplementation(async (url) => ({ data: { data:
    url === "/customers" ? [{ id: 7, name: "Ravi Traders" }] :
    url === "/products" ? products :
    url === "/customers/7/prices" ? [{ product_id: 1, variant_id: null, price: 80 }] : [] } }));
  api.post.mockResolvedValue({ data: { data: { id: 3 } } });
});
afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

const add = async (name) => {
  fireEvent.change(screen.getByPlaceholderText("Search catalog or barcode..."), { target: { value: name } });
  fireEvent.click(await screen.findByText(name));
};

it("charges each product's own GST rate and the picked customer's special price", async () => {
  render(<CreateInvoiceScreen onBack={vi.fn()} />);
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/products", expect.anything()));
  await add("Rice bag");
  await add("Soap");
  // 100 + 5% and 50 + 18%: 105 + 59.
  fireEvent.click(screen.getByRole("button", { name: /REVIEW BILL \(2\)/ }));
  expect(await screen.findByText("GRAND TOTAL")).toBeInTheDocument();
  expect(screen.getAllByText(/164\.00/).length).toBeGreaterThan(0);

  fireEvent.change(screen.getByRole("combobox"), { target: { value: "7" } });
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/customers/7/prices"));
  // Rice at Ravi's 80: 84 + 59.
  await waitFor(() => expect(screen.getAllByText(/143\.00/).length).toBeGreaterThan(0));

  fireEvent.click(screen.getByText("Complete & Save Invoice"));
  await waitFor(() => expect(api.post).toHaveBeenCalled());
  const body = api.post.mock.calls[0][1];
  expect(body.customerId).toBe("7");
  expect(body.items).toEqual([
    expect.objectContaining({ productId: 1, qty: 1, price: 80, tax: 5 }),
    expect.objectContaining({ productId: 2, qty: 1, price: 50, tax: 18 }),
  ]);
});
