import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import api from "@/shared/api/apiClient";
import { MobileAccessContext } from "@/mobile/utils/mobileAccessContext";
import AddProductScreen from "../AddProductScreen";
import NewPurchaseScreen from "../NewPurchaseScreen";
import ScanInvoiceScreen from "../ScanInvoiceScreen";
import BusinessProfileScreen from "../BusinessProfileScreen";
import PurchaseCreateMenu from "@/mobile/components/PurchaseCreateMenu";
import LrEntryScreen from "../LrEntryScreen";
import InvoiceEntryScreen from "../InvoiceEntryScreen";
import InventoryEntryScreen from "../InventoryEntryScreen";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }));

const TAXES = [{ id: 1, name: "GST 5%", rate: 5 }, { id: 2, name: "GST 12%", rate: 12 }];
const SHIRT = { id: 31, name: "Cotton Shirt", code: "P-31", hsn_code: "6205", cost_price: 300, selling_price: 499, tax: { rate: 5 } };
const SUPPLIER = { id: 4, name: "Alpha Traders" };
const STORE = { id: 7, name: "Main", code: "393B3C4C", contact_person: "Rajendiran", phone: "7868095100", email: "", gstin: "33AAAAA0000A1Z5", tan_pan: "",
  address: "", city: "", pincode: "", state: "Karnataka", country: "India", is_active: true, locked_fields: ["code", "name", "gstin", "phone", "address", "city", "state", "country", "pincode", "reg_name", "location", "is_active"] };

const LR = { id: 5, lr_no: "LR-0005", lr_date: "2026-12-18", supplier: SUPPLIER, packages_count: 3, master_details: { no_of_pieces: 120 } };
const INV = { id: 12, invoice_no: "YT-77", invoice_date: "2026-12-18", supplier_id: 4, supplier: SUPPLIER };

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
    if (url === "/transports") return { data: { data: [{ id: 3, name: "KPN Parcel" }] } };
    if (url === "/transport-entries") return { data: { data: { data: [LR] } } };
    if (url === "/invoices") return { data: { data: { data: options.params?.transport_entry_id === 5 ? [INV] : [] } } };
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

  expect(await screen.findByRole("status")).toHaveTextContent("Purchase PUR-0009 is saved. Its goods go into stock once their barcodes are made.");
  expect(api.post).toHaveBeenCalledWith("/direct-purchases", expect.objectContaining({
    companyId: 7, supplierId: 4, billValue: 3000, taxAmount: 150, total: 3150,
    items: [expect.objectContaining({ productId: 31, qty: 10, cost: 300, price: 499, amount: 3000, taxAmount: 150 })],
  }));
});

it("reads a bill with Invoice AI, keeps matched and new products apart, and saves it", async () => {
  api.get.mockImplementation(async (url) => {
    if (url === "/taxes") return { data: { data: TAXES } };
    if (url === "/v1/invoice-ai/margins") return { data: { data: { selling_percent: 40, mrp_percent: 60 } } };
    return { data: { data: [] } };
  });
  api.post.mockImplementation(async (url) => (url === "/v1/invoice-ai/extract"
    ? { data: { success: true, invoice: { supplier: { name: "Sample Traders", gstin: "29AAAAA0000A1Z5" }, invoice: { number: "ST-12", date: "2026-12-01" },
      totals: { grand_total: 1890 }, tax: { cgst: 45, sgst: 45 },
      items: [{ description: "Cotton Shirt", quantity: 2, rate: 300, tax_percent: 5, product: SHIRT }, { description: "Linen Kurta", quantity: 3, rate: 400, tax_percent: 12 }] } } }
    : { data: { success: true, data: { total_items_processed: 2, new_products_created: [{ id: 99 }], barcodes_count: 5 } } }));

  render(withAccess(<ScanInvoiceScreen />));
  fireEvent.change(screen.getByTestId("camera-input"), { target: { files: [new File(["x"], "front.jpg", { type: "image/jpeg" })] } });
  fireEvent.click(await screen.findByRole("button", { name: "Read this bill (1 page)" }));
  expect(await screen.findByText("Product:", { exact: false })).toHaveTextContent("Cotton Shirt");
  expect(screen.getByText("Will be added as a new product.")).toBeInTheDocument();
  const saveButton = screen.getByRole("button", { name: "Save purchase" });
  fireEvent.change(screen.getByDisplayValue("Sample Traders"), { target: { value: "" } });
  fireEvent.click(saveButton);
  expect(saveButton.previousElementSibling).toHaveTextContent("Enter the supplier's name."); // In sight on a long bill.
  fireEvent.change(screen.getAllByRole("textbox")[0], { target: { value: "Sample Traders" } });
  fireEvent.click(saveButton);

  expect(await screen.findByRole("status")).toHaveTextContent("The purchase is saved: 2 items, 1 new products. The goods are in stock, and 5 barcodes are ready to print");
  const payload = api.post.mock.calls.find(([url]) => url === "/v1/invoice-ai/process-flow")[1];
  expect(payload.items[0]).toMatchObject({ product_id: 31, is_new_product: false, quantity: 2, rate: 300 });
  expect(payload.items[1]).toMatchObject({ is_new_product: true, new_product_data: expect.objectContaining({ name: "Linen Kurta", tax_id: 2, selling_price: 560, mrp: 640 }) });
  expect(payload).toMatchObject({ generate_barcodes: true, supplier: { name: "Sample Traders", gstin: "29AAAAA0000A1Z5" } });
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

it("saves an LR with its supplier, transport and bundles, and offers its invoice next", async () => {
  api.post.mockResolvedValue({ data: { data: { id: 5, lr_no: "LR-0005" } } });
  const onNavigate = vi.fn();
  render(withAccess(<LrEntryScreen onNavigate={onNavigate} />, ["lr_entry", "invoice_entry"]));
  fireEvent.click(screen.getByRole("button", { name: "Save LR" }));
  expect(await screen.findByRole("alert")).toHaveTextContent("Choose the supplier.");
  fireEvent.click(await screen.findByRole("button", { name: /Alpha Traders/ }));
  await screen.findByRole("option", { name: "KPN Parcel" });
  fireEvent.change(screen.getByLabelText("Transport"), { target: { value: "3" } });
  fireEvent.change(screen.getByLabelText("Bundles"), { target: { value: "3" } });
  fireEvent.change(screen.getByLabelText("Freight paid"), { target: { value: "450" } });
  fireEvent.click(screen.getByRole("button", { name: "Save LR" }));

  expect(await screen.findByRole("status")).toHaveTextContent("LR LR-0005 is saved.");
  expect(api.post).toHaveBeenCalledWith("/transport-entries", expect.objectContaining({
    companyId: 7, supplierId: 4, transportId: "3", transportName: "KPN Parcel", lrNo: null, noOfBundles: 3, freightCharge: true, freightChargeAmount: 450,
  }));
  fireEvent.click(screen.getByRole("button", { name: "Enter its invoice" }));
  expect(onNavigate).toHaveBeenCalledWith("invoice_entry", expect.objectContaining({ id: 5 }));
});

it("saves an LR's invoice with discount and tax worked out as on the web", async () => {
  api.post.mockResolvedValue({ data: { data: { id: 12, invoice_no: "YT-77" } } });
  render(withAccess(<InvoiceEntryScreen record={LR} />, ["invoice_entry"]));
  expect(screen.getByText("LR LR-0005 · Alpha Traders")).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText("Invoice number"), { target: { value: "YT-77" } });
  fireEvent.change(screen.getByLabelText("Amount 1"), { target: { value: "1000" } });
  fireEvent.change(screen.getByLabelText("Discount 1"), { target: { value: "10" } });
  await screen.findByRole("option", { name: "GST 5%" });
  fireEvent.change(screen.getByLabelText("Tax 1"), { target: { value: "1" } });
  expect(screen.getAllByText("₹ 945.00").length).toBeGreaterThan(0);
  fireEvent.click(screen.getByRole("button", { name: "Save invoice" }));

  expect(await screen.findByRole("status")).toHaveTextContent("Invoice YT-77 is saved against LR LR-0005.");
  expect(api.post).toHaveBeenCalledWith("/invoices", expect.objectContaining({
    transportEntryId: 5, supplierId: 4, invoiceNo: "YT-77", bundles: 3, pieces: 120, baseAmount: 1000, discount: 100, taxCharges: 45, netAmount: 945, billValue: 945,
    items: [expect.objectContaining({ type: "Amount", amountOn: 1000, disPerc: 10, discount: 100, taxId: "1", taxPerc: 5, netAmount: 945 })],
  }));
});

it("receives a product's sizes from an LR invoice into stock", async () => {
  api.post.mockResolvedValue({ data: { data: { id: 40 } } });
  render(withAccess(<InventoryEntryScreen record={LR} />, ["inventory_entry"]));
  await waitFor(() => expect(screen.getByLabelText("Invoice")).toHaveValue("12"));
  fireEvent.change(screen.getByLabelText("Search product"), { target: { value: "cot" } });
  fireEvent.click(await screen.findByRole("button", { name: /Cotton Shirt/ }));
  fireEvent.change(screen.getByLabelText("Size 1"), { target: { value: "M" } });
  fireEvent.change(screen.getByLabelText("Qty 1"), { target: { value: "4" } });
  fireEvent.click(screen.getByRole("button", { name: /Add another size/ }));
  fireEvent.change(screen.getByLabelText("Size 2"), { target: { value: "L" } });
  fireEvent.change(screen.getByLabelText("Qty 2"), { target: { value: "6" } });
  fireEvent.click(screen.getByRole("button", { name: "Save to stock" }));

  expect(await screen.findByRole("status")).toHaveTextContent("10 of Cotton Shirt are in stock.");
  expect(api.post).toHaveBeenCalledWith("/inventory-entries", expect.objectContaining({
    transportEntryId: 5, invoiceId: 12, supplierId: 4, productId: 31, total: 3000,
    items: [expect.objectContaining({ sNo: 1, size: "M", qty: 4, cost: 300, sellingPrice: 499, amount: 1200 }), expect.objectContaining({ sNo: 2, size: "L", qty: 6, amount: 1800 })],
  }));
});
