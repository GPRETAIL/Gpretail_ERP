import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { beforeEach, expect, it, vi } from "vitest";
import LegacyPos from "@/features/sales/pos/LegacyPos";
import api from "@/shared/api/apiClient";

const mocks = vi.hoisted(() => ({ user: { id: 1, name: "Cashier", company_id: 1, store_id: 1, counter_id: 1, counter_name: "Till" } }));
vi.mock("react-redux", () => ({ useDispatch: () => vi.fn(), useSelector: selector => selector({ auth: { user: mocks.user } }) }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ connected: true, printHtml: vi.fn() }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock("@/shared/hooks/useStoreDisplayName", () => ({ default: () => "Coffee" }));
vi.mock("react-toastify", () => ({ toast: { error: vi.fn(), success: vi.fn(), info: vi.fn(), warning: vi.fn() } }));

beforeEach(() => {
  vi.clearAllMocks(); localStorage.clear(); sessionStorage.clear(); sessionStorage.setItem("activeStoreId", "1");
  api.get.mockImplementation(async url => ({ data: { data:
    url === "/pos-sales/stock-products" ? [{ id: 1, productId: 1, barcode: "COFFEE", productName: "Coffee beans", qty: 20, price: 200, mrp: 200, tax: 0 }] :
    url === "/customers" ? [{ id: 7, name: "Ravi Traders", phone: "9876543210" }] :
    url === "/customers/7/prices" ? [{ product_id: 1, variant_id: null, price: 160 }] :
    url === "/pos-old-sales/next-bill-no" ? { billNo: "OLD-0001" } :
    url === "/sales-customization" ? { printMode: "direct" } : []
  } }));
});

const scan = (value) => {
  const barcode = screen.getByPlaceholderText("Barcode or product name");
  fireEvent.change(barcode, { target: { value } });
  fireEvent.keyDown(barcode, { key: "Enter" });
};
const lineRow = () => screen.getAllByText("Coffee beans").map((cell) => cell.closest("tr")).find(Boolean);

it("puts the existing customer's special price on POS Old lines, and the normal price back when the customer is cleared", async () => {
  render(<MemoryRouter><LegacyPos /></MemoryRouter>);
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/pos-sales/stock-products", expect.anything()));
  await waitFor(() => { scan("COFFEE"); expect(screen.getAllByText("Coffee beans").length).toBeGreaterThan(0); });
  expect(within(lineRow()).getAllByText(/^200\.0$/).length).toBeGreaterThan(0);

  fireEvent.mouseDown(screen.getByText("Walk-in Customer"));
  fireEvent.click(await screen.findByRole("option", { name: "Existing Customer" }));
  const number = screen.getByPlaceholderText("Customer number, press Enter");
  fireEvent.change(number, { target: { value: "9876543210" } });
  fireEvent.keyDown(number, { key: "Enter" });
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/customers/7/prices"));
  await waitFor(() => expect(within(lineRow()).getAllByText(/^160\.0$/).length).toBeGreaterThan(0));

  fireEvent.change(number, { target: { value: "" } });
  await waitFor(() => expect(within(lineRow()).getAllByText(/^200\.0$/).length).toBeGreaterThan(0));
});
