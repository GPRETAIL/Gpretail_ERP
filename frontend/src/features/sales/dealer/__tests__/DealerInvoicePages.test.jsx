import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import api from "@/shared/api/apiClient";
import { TransferActivityProvider } from "@/features/store/context/TransferActivityContext";
import DealerInvoice from "@/features/sales/dealer/DealerInvoice";
import DealerInvoiceReturn from "@/features/sales/dealer/DealerInvoiceReturn";
import { buildDocumentPrintHtml } from "@/features/printing/utils/documentPrintHtml";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() } }));
vi.mock("react-redux", () => ({ useDispatch: () => vi.fn(), useSelector: (selector) => selector({ auth: { user: { store_id: 1 } } }) }));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

// No product list is asked for: past 200 products it left the tax at 0.
const LABEL = { id: 7, product_id: 3, variant_id: 31, barcode: "SHIRT-S", product_name: "Shirt", qty: 9, mrp: "150.00", final_price: "120.00", cost: "60.00", sales_tax_rate: 5 };
const OPEN = { id: 8, bill_no: "D261225-0001", invoice_date: "2026-12-25", amount: 358, subtotal: "400.00", bill_discount: 20, left_amount: 358,
  items: [{ id: 81, product_id: 3, variant_id: 31, barcode_id: 7, barcode: "SHIRT-S", product_name: "Shirt", quantity: "4.000", price: "100.00", discount: "40.00", tax_rate: 5, left_qty: 4 }] };

beforeEach(() => {
  vi.clearAllMocks();
  api.get.mockImplementation(async (url) => ({ data: { data:
    url === "/customers" ? [{ id: 9, name: "Dealer One" }] :
    url === "/barcodes/physical-stock" ? [LABEL] :
    url === "/dealer-invoices/next-bill-no" ? "D261225-0004" :
    url === "/dealer-invoice-returns/next-return-no" ? "DR261225-0002" :
    url === "/dealer-invoices" ? [OPEN] :
    url === "/dealer-invoices/8" ? OPEN : [] } }));
  api.post.mockResolvedValue({ data: { data: { bill_no: "D261225-0004", return_no: "DR261225-0002" } } });
});
afterEach(cleanup);

const open = async (page, number) => {
  render(<MemoryRouter><TransferActivityProvider>{page}</TransferActivityProvider></MemoryRouter>);
  expect(await screen.findByText(number)).toBeInTheDocument();
  await waitFor(() => expect(screen.queryByText("Loading master data...")).not.toBeInTheDocument());
};
const pick = async (trigger, option) => {
  fireEvent.click(screen.getByText(trigger));
  const found = await screen.findByText(option);
  fireEvent.mouseDown(found);
  fireEvent.click(found);
};

it("an invoice line carries the product's own GST, and the page shows the next number", async () => {
  await open(<DealerInvoice />, "D261225-0004");
  expect(api.get).not.toHaveBeenCalledWith("/products", expect.anything());
  expect(screen.queryByText("Dealer Sales")).not.toBeInTheDocument();
  await pick("Select customer", "Dealer One");
  fireEvent.change(screen.getByPlaceholderText("Scan / enter barcode"), { target: { value: "SHIRT-S" } });
  fireEvent.click(screen.getByRole("button", { name: "Add product" }));
  fireEvent.change(screen.getByPlaceholderText("Enter SO number"), { target: { value: "SO-77" } });
  fireEvent.click(screen.getByRole("button", { name: "Save" }));

  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/dealer-invoices", expect.objectContaining({
    customerId: "9", soNo: "SO-77", items: [expect.objectContaining({ barcodeId: "7", qty: 1, price: 120, tax: 5 })],
  })));
});

it("a return against an invoice takes its goods, price, discount and GST", async () => {
  await open(<DealerInvoiceReturn />, "DR261225-0002");
  await pick("Select customer", "Dealer One");
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/dealer-invoices", { params: { customer_id: "9", returnable: 1, limit: 50 } }));
  await pick("Without an invoice", /D261225-0001, 25\/12\/2026/);
  const qty = await screen.findByLabelText("Quantity of Shirt");
  expect(qty).toHaveValue(4);

  fireEvent.change(qty, { target: { value: "9" } }); // Never more than was sold.
  expect(qty).toHaveValue(4);
  fireEvent.change(qty, { target: { value: "1" } });
  fireEvent.click(screen.getByRole("button", { name: "Save" }));

  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/dealer-invoice-returns", expect.objectContaining({
    customerId: "9", dealerInvoiceId: "8", addlDiscount: 5, // A quarter of the goods, a quarter of the bill's 20.
    items: [expect.objectContaining({ barcodeId: "7", variantId: 31, qty: 1, price: 100, discount: 10, tax: 5 })],
  })));
});

it("the SO number is on the printed invoice", () => {
  expect(buildDocumentPrintHtml("dealer_invoice", { bill_no: "D1", so_no: "SO-77", items: [] })).toContain("SO No: <b>SO-77</b>");
});
