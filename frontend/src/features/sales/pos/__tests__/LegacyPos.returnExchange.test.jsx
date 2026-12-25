import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { beforeEach, expect, it, vi } from "vitest";
import LegacyPos from "@/features/sales/pos/LegacyPos";
import api from "@/shared/api/apiClient";

// POS Old: Return and Exchange by the number printed on the bill.

const mocks = vi.hoisted(() => ({ queue: vi.fn(), user: { id: 1, name: "Cashier", company_id: 1, store_id: 1, counter_id: 1, counter_name: "Till" } }));
vi.mock("react-redux", () => ({ useDispatch: () => vi.fn(), useSelector: selector => selector({ auth: { user: mocks.user } }) }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ connected: true, printHtml: mocks.queue, queuePrintHtml: mocks.queue }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock("@/shared/hooks/useStoreDisplayName", () => ({ default: () => "Coffee" }));
vi.mock("@/features/printing/utils/receiptCompanyInfo", async importOriginal => ({ ...(await importOriginal()), fetchReceiptCompanyInfo: async () => ({ storeName: "Coffee" }) }));
const toastMock = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn(), warning: vi.fn() }));
vi.mock("react-toastify", () => ({ toast: toastMock }));

const beans = { id: 1, barcode: "COFFEE", productName: "Coffee beans", qty: 20, price: 200, mrp: 200, tax: 0 };
// Two sizes of one shirt, 118 and 236 with the tax; 100 of the bill is still owed.
const bill = { id: 7, billNo: "261225-0001", dueAmount: 100, items: [
  { saleItemId: 71, productId: 3, variantId: 31, barcodeId: 9, barcode: "SHIRT-S", productName: "Shirt S", qty: 1, maxQty: 1, originalQty: 1, returnedQty: 0, price: 100, tax: 18, discount: 0, linePaid: 118, refundLeft: 118 },
  { saleItemId: 72, productId: 3, variantId: 32, barcodeId: 10, barcode: "SHIRT-L", productName: "Shirt L", qty: 1, maxQty: 1, originalQty: 1, returnedQty: 0, price: 200, tax: 18, discount: 0, linePaid: 236, refundLeft: 236 },
] };

beforeEach(() => {
  vi.clearAllMocks(); localStorage.clear(); sessionStorage.clear(); sessionStorage.setItem("activeStoreId", "1");
  api.get.mockImplementation(async url => ({ data: { data:
    url === "/pos-sales/stock-products" ? [beans] :
    url === "/pos-old-sales/next-bill-no" ? { billNo: "261225-0002" } :
    url === "/pos-returns/next-return-no" ? "RET-MAIN-20261225-0002" :
    url === "/pos-returns/source-bill" ? bill :
    url === "/configurations/return_reason" ? [{ id: 5, name: "Wrong size" }] :
    url === "/sales-customization" ? { printMode: "direct" } : []
  } }));
});

const loadBill = async (button) => {
  render(<MemoryRouter><LegacyPos /></MemoryRouter>);
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/pos-returns/next-return-no"));
  await screen.findByPlaceholderText("Barcode or product name");
  fireEvent.click(screen.getByRole("button", { name: button }));
  const box = await screen.findByPlaceholderText(/Number on the bill/);
  fireEvent.change(box, { target: { value: "261225-0001" } });
  fireEvent.keyDown(box, { key: "Enter" });
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/pos-returns/source-bill", { params: { billNo: "261225-0001" } }));
  fireEvent.click(await screen.findByText("Wrong size"));
  await screen.findByText("Shirt L");
  fireEvent.click(screen.getAllByRole("button", { name: "Remove line" })[0]); // The small one stays with the customer.
};

it("saves a return of the piece that came back, tells what to pay back, and prints its slip", async () => {
  api.post.mockResolvedValue({ data: { data: { id: 57, display_return_no: "RR/57", source_bill_no: "261225-0001", total_refund: "236.00", due_adjusted: "100.00",
    items: [{ quantity: "1.000", refund_price: "200.00", tax_rate: "18.00", tax_amount: "36.00", subtotal: "236.00", discount: "0.00", product: { name: "Shirt" }, barcode: { barcode: "SHIRT-L" } }] } } });
  await loadBill("Return");
  expect(screen.getByText("RET-MAIN-20261225-0002")).toBeInTheDocument();
  expect(screen.getByText("Off what is owed: 100.0 · Pay back: 136.0")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Save & Print" }));

  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/pos-returns", expect.objectContaining({
    sourcePosSaleId: 7, items: [expect.objectContaining({ saleItemId: 72, productId: 3, variantId: 32, barcodeId: 10, qty: 1 })],
  })));
  await waitFor(() => expect(toastMock.success).toHaveBeenCalledWith("Return RR/57 saved. ₹100.0 taken off what the customer owes. Pay back ₹136.0."));
  await waitFor(() => expect(mocks.queue).toHaveBeenCalled());
  const { receiptData } = mocks.queue.mock.calls[0][1];
  expect(receiptData).toMatchObject({ billNo: "RR/57", sourceBillNo: "261225-0001", total: -236, dueAdjusted: 100, refundPaid: 136 });
  expect(receiptData.items[0]).toMatchObject({ name: "Shirt", qty: 1, amount: 236, code: "SHIRT-L" });
});

it("exchanges a piece of the bill for a new item, with the credit the server gives", async () => {
  api.post.mockResolvedValue({ data: { data: { id: 8, bill_no: "261225-0002", grand_total: "400.00", paid_amount: "164.00", payments: [{ payment_mode: "CASH" }], items: [], coupons_issued: [{ number: "CP1" }],
    applied_return: { id: 58, total_refund: "236.00", items: [{ quantity: "1.000", subtotal: "236.00", product: { name: "Shirt" } }] } } } });
  await loadBill("Exchange");
  fireEvent.click(screen.getByRole("button", { name: "Apply to bill" }));
  expect(toastMock.success).toHaveBeenCalledWith("Exchange amount Rs.236.0 applied. Add new items.");
  const scan = screen.getByPlaceholderText("Barcode or product name");
  for (let i = 0; i < 2; i += 1) { fireEvent.change(scan, { target: { value: "COFFEE" } }); fireEvent.keyDown(scan, { key: "Enter" }); }
  fireEvent.keyDown(window, { key: "F8" });

  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/pos-old-sales", expect.objectContaining({
    isExchange: true, returnSaleId: 7, returnSaleType: "pos_sale", paidCash: 164,
    returnItems: [expect.objectContaining({ saleItemId: 72, productId: 3, variantId: 32, qty: 1 })],
    items: [expect.objectContaining({ barcodeId: "1", qty: 2, price: 200 })],
  })));
  await waitFor(() => expect(mocks.queue).toHaveBeenCalled());
  expect(mocks.queue.mock.calls[0][1].receiptData).toMatchObject({ balanceAmount: 0, refundAmount: 0, paymentMethod: "Cash", appliedReturnNo: "RR/58",
    returnItems: [{ name: "Shirt", qty: 1, amount: 236 }], couponsIssued: [{ number: "CP1" }] });
});
