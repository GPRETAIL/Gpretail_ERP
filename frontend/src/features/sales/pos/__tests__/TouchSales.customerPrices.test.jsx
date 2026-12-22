import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router-dom";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock("react-toastify", () => ({ toast: mocks.toast }));
vi.mock("react-redux", () => ({ useDispatch: () => vi.fn(), useSelector: (selector) => selector({ auth: { user: { id: 5, name: "Anbu", role: "cashier", store_id: 1, counter_id: 3 } } }) }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ queuePrintHtml: vi.fn() }) }));
vi.mock("@/shared/api/realtimeClient", () => ({ listen: vi.fn(() => () => {}), personalChannel: vi.fn(() => "user.5") }));
vi.mock("@/features/sales/pos/hooks/useBillingDate", () => ({ default: () => ({ state: null, saving: false, change: vi.fn() }) }));
vi.mock("@/features/sales/pos/components/BillingDateBanner", () => ({ default: () => null }));
import TouchSales from "@/features/sales/pos/TouchSales";
import { TransferActivityProvider } from "@/features/store/context/TransferActivityContext";

beforeEach(() => {
  [mocks.get, mocks.post].forEach((m) => m.mockReset());
  mocks.get.mockImplementation(async (url) => ({ data: { data:
    url === "/barcodes/physical-stock" ? [{ id: 11, product_id: 2, variant_id: 1, barcode: "SHIRT-1", product_name: "Cotton Shirt", qty: "4", selling_price: "1000.00" }]
      : url === "/customers" ? [{ id: 9, name: "Meena", phone: "9876543210" }]
        : url === "/customers/9/prices" ? [{ product_id: 2, variant_id: null, price: 850 }]
          : url === "/services" ? [{ id: 30, code: "SRV-0001", name: "Shirt alteration", selling_price: 150, tax_rate: 0 }]
          : url === "/touch-sales/next-bill-no" ? { bill_no: "261220-0001" }
            : [] } }));
  mocks.post.mockResolvedValue({ data: { data: { id: 1, bill_no: "261220-0001" } } });
});
afterEach(cleanup);

it("bills the customer's special price once their number is entered", async () => {
  render(<MemoryRouter><TransferActivityProvider><TouchSales /></TransferActivityProvider></MemoryRouter>);
  const search = await screen.findByPlaceholderText(/Search product, barcode/);
  await waitFor(() => expect(mocks.get).toHaveBeenCalledWith("/barcodes/physical-stock", { params: { view: "picker", all: "true", batch: 1 } }));
  fireEvent.change(search, { target: { value: "s" } });
  fireEvent.click((await screen.findAllByRole("button", { name: "Add To Cart" }))[0]);

  const mobile = screen.getByPlaceholderText("Customer mobile number");
  fireEvent.change(mobile, { target: { value: "9876543210" } });
  await waitFor(() => expect(mocks.get).toHaveBeenCalledWith("/customers/9/prices"));
  fireEvent.click(screen.getByRole("button", { name: /^Save$/ }));
  await waitFor(() => expect(mocks.post).toHaveBeenCalledWith("/pos-sales", expect.objectContaining({
    customerId: 9, items: [expect.objectContaining({ productId: 2, price: 850 })],
  })));
});

it("puts the normal price back when the customer number is cleared", async () => {
  render(<MemoryRouter><TransferActivityProvider><TouchSales /></TransferActivityProvider></MemoryRouter>);
  const search = await screen.findByPlaceholderText(/Search product, barcode/);
  await waitFor(() => expect(mocks.get).toHaveBeenCalledWith("/barcodes/physical-stock", { params: { view: "picker", all: "true", batch: 1 } }));
  const mobile = screen.getByPlaceholderText("Customer mobile number");
  fireEvent.change(mobile, { target: { value: "9876543210" } });
  await waitFor(() => expect(mocks.get).toHaveBeenCalledWith("/customers/9/prices"));
  fireEvent.change(search, { target: { value: "s" } });
  fireEvent.click((await screen.findAllByRole("button", { name: "Add To Cart" }))[0]);
  fireEvent.change(mobile, { target: { value: "" } });
  fireEvent.click(screen.getByRole("button", { name: /^Save$/ }));
  await waitFor(() => expect(mocks.post).toHaveBeenCalledWith("/pos-sales", expect.objectContaining({
    items: [expect.objectContaining({ productId: 2, price: 1000 })],
  })));
});

it("sells a service with no stock and no barcode label", async () => {
  render(<MemoryRouter><TransferActivityProvider><TouchSales /></TransferActivityProvider></MemoryRouter>);
  const search = await screen.findByPlaceholderText(/Search product, barcode/);
  await waitFor(() => expect(mocks.get).toHaveBeenCalledWith("/services"));
  fireEvent.change(search, { target: { value: "alteration" } });
  expect(await screen.findByText(/\| Service$/)).toBeInTheDocument();
  fireEvent.click((await screen.findAllByRole("button", { name: "Add To Cart" }))[0]);
  fireEvent.click(screen.getByRole("button", { name: /^Save$/ }));
  await waitFor(() => expect(mocks.post).toHaveBeenCalledWith("/pos-sales", expect.objectContaining({
    items: [expect.objectContaining({ productId: 30, barcodeId: null, price: 150 })],
  })));
});
