import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { beforeEach, expect, it, vi } from "vitest";
import PosSales from "@/features/sales/pos/PosSales";
import api from "@/shared/api/apiClient";
import { repriceLines, specialPrice } from "@/features/sales/pos/utils/customerPrices";

const mocks = vi.hoisted(() => ({ print: vi.fn(), user: { id: 1, name: "Cashier", company_id: 1, store_id: 1, counter_id: 1, counter_name: "Till" } }));
vi.mock("react-redux", () => ({ useDispatch: () => vi.fn(), useSelector: selector => selector({ auth: { user: mocks.user } }) }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ connected: true, printHtml: mocks.print }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock("@/shared/hooks/useStoreDisplayName", () => ({ default: () => "Coffee" }));
vi.mock("react-toastify", () => ({ toast: { error: vi.fn(), success: vi.fn(), info: vi.fn() } }));

beforeEach(() => {
  vi.clearAllMocks(); localStorage.clear(); sessionStorage.clear(); sessionStorage.setItem("activeStoreId", "1");
  mocks.print.mockReturnValue(new Promise(() => {}));
  api.get.mockImplementation(async url => ({ data: { data:
    url === "/sales-customization" ? { posPaymentDialogVisible: true, saleSaveAs: "paid_settled", printMode: "direct" } :
    url === "/companies/1" ? { name: "Coffee" } :
    url === "/pos-sales/next-bill-no" ? { billNo: "261220-0001" } :
    url === "/customers" ? [{ id: 7, name: "Ravi Traders", phone: "9876543210" }] :
    url === "/customers/7/prices" ? [{ product_id: 1, variant_id: null, price: 80 }] :
    url === "/pos-sales/barcode-lookup" ? { id: 1, product_id: 1, name: "Coffee beans", barcode: "COFFEE", stock_qty: 20, selling_price: 100 } : []
  } }));
  api.post.mockResolvedValue({ data: { data: { id: 9, bill_no: "261220-0001", store_id: 1, grand_total: 80, paid_amount: 80, items: [] } } });
});

const scan = async (box, text) => {
  fireEvent.change(box, { target: { value: text } });
  fireEvent.keyDown(box, { key: "Enter" });
  await waitFor(() => expect(box).toHaveValue(""));
};
const customerNumber = () => screen.getByText("Customer Number").parentElement.querySelector("input");

it("picking a customer puts their special price on the bill, and clearing them puts the normal price back", async () => {
  render(<MemoryRouter><PosSales /></MemoryRouter>);
  const barcode = screen.getByPlaceholderText("Scan / enter barcode");
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/pos-sales/stock-products"));
  await new Promise((resolve) => setTimeout(resolve, 50));
  await scan(barcode, "COFFEE");
  await screen.findByText("Coffee beans");
  expect(screen.getAllByText(/^100\.00$/).length).toBeGreaterThan(0);

  // Enter looks the number up (it used to read the field's outer box and clear the number instead).
  fireEvent.change(customerNumber(), { target: { value: "9876543210" } });
  fireEvent.keyDown(customerNumber(), { key: "Enter" });
  expect(customerNumber()).toHaveValue("9876543210");
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/customers/7/prices"));
  await waitFor(() => expect(screen.getAllByText(/^80\.00$/).length).toBeGreaterThan(0));

  // A second scan of the same item for this customer is billed at their price too.
  await scan(barcode, "COFFEE");

  fireEvent.click(screen.getByRole("button", { name: "Save", exact: true }));
  const cash = await screen.findByRole("spinbutton", { name: "Cash received" });
  fireEvent.change(cash, { target: { value: "160" } });
  fireEvent.click(screen.getByRole("button", { name: "Save & Print", exact: true }));
  await waitFor(() => expect(api.post).toHaveBeenCalled());
  const body = api.post.mock.calls[0][1];
  expect(body.customerId).toBe("7");
  expect(body.items[0]).toMatchObject({ qty: 2, price: 80 });
});

it("re-prices only lines whose price the cashier did not type over", () => {
  const map = new Map([["1:0", 80], ["2:5", 40]]);
  expect(specialPrice(map, 2, 5)).toBe(40);
  expect(specialPrice(map, 2, 6)).toBeNull();
  const lines = [
    { lineId: "a", productId: 1, price: 100, listPrice: 100 },
    { lineId: "b", productId: 1, price: "95", listPrice: 100 }, // typed over
    { lineId: "c", productId: 3, price: 50, listPrice: 50 },
    { lineId: "d", productId: 1, price: 0, isGift: true },
  ];
  const priced = repriceLines(lines, map);
  expect(priced.map((line) => line.price)).toEqual([80, "95", 50, 0]);
  expect(priced[0]).toMatchObject({ listPrice: 80, catalogPrice: 100, specialPrice: true });
  // Nothing left to change: the same array comes back, so React does not render again.
  expect(repriceLines(priced, map)).toBe(priced);
  // Customer cleared: the catalogue price comes back.
  expect(repriceLines(priced, new Map())[0]).toMatchObject({ price: 100, listPrice: 100, specialPrice: false });
});
