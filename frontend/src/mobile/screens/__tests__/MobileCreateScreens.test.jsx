import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import api from "@/shared/api/apiClient";
import { MobileAccessContext } from "@/mobile/utils/mobileAccessContext";
import AddProductScreen from "../AddProductScreen";
import NewPurchaseScreen from "../NewPurchaseScreen";
import ScanInvoiceScreen from "../ScanInvoiceScreen";
import BusinessProfileScreen from "../BusinessProfileScreen";
import PurchaseCreateMenu from "@/mobile/components/PurchaseCreateMenu";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }));

const TAXES = [{ id: 1, name: "GST 5%", rate: 5 }, { id: 2, name: "GST 12%", rate: 12 }];
const SHIRT = { id: 31, name: "Cotton Shirt", code: "P-31", hsn_code: "6205", cost_price: 300, selling_price: 499, tax: { rate: 5 } };
const SUPPLIER = { id: 4, name: "Alpha Traders" };
const STORE = { id: 7, name: "Main", code: "393B3C4C", contact_person: "Rajendiran", phone: "7868095100", email: "", gstin: "33AAAAA0000A1Z5", tan_pan: "",
  address: "", city: "", pincode: "", state: "Karnataka", country: "India", is_active: true, locked_fields: ["code", "name", "gstin", "phone", "address", "city", "state", "country", "pincode", "reg_name", "location", "is_active"] };

const withAccess = (ui, screens = ["new_purchase", "scan_invoice", "business_profile", "business_profile_edit"]) => (
  <MobileAccessContext.Provider value={{ screens, store: { id: 7, name: "Main" }, stores: [] }}>{ui}</MobileAccessContext.Provider>
);

beforeEach(() => {
  vi.clearAllMocks();
  api.get.mockImplementation(async (url, options = {}) => {
    if (url === "/taxes") return { data: { data: TAXES } };
    if (url === "/suppliers") return { data: { data: [SUPPLIER] } };
    if (url === "/products") return { data: { data: options.params?.search ? [SHIRT] : [] } };
    if (url === "/v1/invoice-ai/margins") return { data: { data: { selling_percent: 40, mrp_percent: 60 } } };
    if (url.startsWith("/v1/invoice-ai/product-variants/")) return { data: { data: [] } };
    if (url === "/companies/7") return { data: { data: STORE } };
    return { data: { data: [] } };
  });
});
afterEach(cleanup);

it("adds a product with name, HSN, tax and price, the tax used for selling and buying", async () => {
  api.post.mockResolvedValue({ data: { data: { code: "P-0042" } } });
  render(<AddProductScreen />);
  fireEvent.click(screen.getByRole("button", { name: "Save product" }));
  expect(await screen.findByRole("alert")).toHaveTextContent("Enter the product name.");

  fireEvent.change(screen.getByPlaceholderText("e.g. Cotton saree"), { target: { value: "Silk Saree" } });
  const inputs = screen.getAllByRole("textbox");
  fireEvent.change(inputs[1], { target: { value: "5007" } });
  await screen.findByRole("option", { name: "GST 12%" });
  fireEvent.change(screen.getByLabelText("Tax"), { target: { value: "2" } });
  fireEvent.change(inputs[2], { target: { value: "1200" } });
  fireEvent.click(screen.getByRole("button", { name: "Save product" }));

  expect(await screen.findByRole("status")).toHaveTextContent("Silk Saree is saved as P-0042.");
  expect(api.post).toHaveBeenCalledWith("/products", expect.objectContaining({
    name: "Silk Saree", hsn_code: "5007", sales_tax_id: "2", purchase_tax_id: "2", selling_price: 1200, mrp: 1200, unit: "PCS",
  }));
});

it("saves a direct purchase to the chosen store with its items, cost and GST", async () => {
  api.post.mockResolvedValue({ data: { data: { purchase_no: "PUR-0009" } } });
  render(withAccess(<NewPurchaseScreen />));
  fireEvent.click(await screen.findByRole("button", { name: /Alpha Traders/ }));
  fireEvent.change(screen.getByLabelText("Search product"), { target: { value: "cot" } });
  fireEvent.click(await screen.findByRole("button", { name: /Cotton Shirt/ }));
  const qty = screen.getAllByRole("textbox").find((input) => input.value === "1");
  fireEvent.change(qty, { target: { value: "10" } });
  expect(screen.getByText("₹ 3,150.00")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Save purchase" }));

  expect(await screen.findByRole("status")).toHaveTextContent("Purchase PUR-0009 is saved. Its goods go into stock once their barcodes are generated");
  expect(api.post).toHaveBeenCalledWith("/direct-purchases", expect.objectContaining({
    companyId: 7, supplierId: 4, billValue: 3000, taxAmount: 150, total: 3150,
    items: [expect.objectContaining({ productId: 31, qty: 10, cost: 300, price: 499, amount: 3000, taxAmount: 150 })],
  }));
});

it("reads a bill with Invoice AI, keeps matched and new products apart, and saves it", async () => {
  api.get.mockImplementation(async (url, options = {}) => {
    if (url === "/products") return { data: { data: options.params?.search?.startsWith("Cotton") ? [SHIRT] : [] } };
    if (url === "/taxes") return { data: { data: TAXES } };
    if (url === "/v1/invoice-ai/margins") return { data: { data: { selling_percent: 40, mrp_percent: 60 } } };
    return { data: { data: [] } };
  });
  api.post.mockImplementation(async (url) => (url === "/v1/invoice-ai/extract"
    ? { data: { success: true, invoice: { supplier: { name: "Yogeshwara Textiles", gstin: "29AZSPM9566G1ZD" }, invoice: { number: "YT328", date: "2026-12-01" },
      totals: { grand_total: 1890 }, tax: { cgst: 45, sgst: 45 },
      items: [{ description: "Cotton Shirt", quantity: 2, rate: 300, tax_percent: 5 }, { description: "Linen Kurta", quantity: 3, rate: 400, tax_percent: 12 }] } } }
    : { data: { success: true, data: { total_items_processed: 2, new_products_created: [{ id: 99 }], barcodes_count: 5 } } }));

  render(withAccess(<ScanInvoiceScreen />));
  fireEvent.change(screen.getByTestId("file-input"), { target: { files: [new File(["x"], "bill.jpg", { type: "image/jpeg" })] } });
  expect(await screen.findByText("Product:", { exact: false })).toHaveTextContent("Cotton Shirt");
  expect(screen.getByText("Will be added as a new product.")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Save purchase" }));

  expect(await screen.findByRole("status")).toHaveTextContent("The purchase is saved: 2 items, 1 new products. The goods are in stock, and 5 barcodes are ready to print");
  const payload = api.post.mock.calls.find(([url]) => url === "/v1/invoice-ai/process-flow")[1];
  expect(payload.items[0]).toMatchObject({ product_id: 31, is_new_product: false, quantity: 2, rate: 300 });
  expect(payload.items[1]).toMatchObject({ is_new_product: true, new_product_data: expect.objectContaining({ name: "Linen Kurta", tax_id: 2, selling_price: 560, mrp: 640 }) });
  expect(payload).toMatchObject({ generate_barcodes: true, supplier: { name: "Yogeshwara Textiles", gstin: "29AZSPM9566G1ZD" } });
});

it("lists every purchase entry on the + menu and opens only the ones the phone can do", () => {
  const onNavigate = vi.fn();
  render(withAccess(<PurchaseCreateMenu open onClose={() => {}} onNavigate={onNavigate} />, ["scan_invoice"]));
  for (const label of ["LR Entry", "Invoice Entry", "Inventory Entry", "Direct Purchase", "Invoice AI"]) {
    expect(screen.getByText(label)).toBeInTheDocument();
  }
  expect(screen.getByRole("button", { name: /Direct Purchase/ })).toBeDisabled();
  expect(screen.getByRole("button", { name: /LR Entry/ })).toBeDisabled();
  fireEvent.click(screen.getByRole("button", { name: /Invoice AI/ }));
  expect(onNavigate).toHaveBeenCalledWith("scan_invoice");
});

it("edits only the business profile fields the web allows, and locks the rest", async () => {
  api.put.mockResolvedValue({ data: { data: { ...STORE, tan_pan: "ABCDE1234F" } } });
  render(withAccess(<BusinessProfileScreen />));
  expect(await screen.findByText("393B3C4C")).toBeInTheDocument();
  expect(screen.getByRole("button", { name: "Add PAN number" })).toBeInTheDocument();
  expect(screen.queryByRole("button", { name: "Add Address" })).toBeNull(); // Set by the Vynerix provider.

  fireEvent.click(screen.getByRole("button", { name: /Edit/ }));
  expect(screen.queryByLabelText("GSTIN")).toBeNull();
  fireEvent.change(screen.getByLabelText("PAN number"), { target: { value: "ABCDE1234F" } });
  fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
  await waitFor(() => expect(api.put).toHaveBeenCalledWith("/companies/7", { contact_person: "Rajendiran", email: "", tan_pan: "ABCDE1234F" }));
  expect(await screen.findByText("ABCDE1234F")).toBeInTheDocument();
});

it("shows the business profile without editing when the user may only view it", async () => {
  render(withAccess(<BusinessProfileScreen />, ["business_profile"]));
  expect(await screen.findByText("393B3C4C")).toBeInTheDocument();
  expect(screen.queryByRole("button", { name: /Edit/ })).toBeNull();
  expect(screen.queryByRole("button", { name: "Add PAN number" })).toBeNull();
});
