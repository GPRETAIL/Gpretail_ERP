import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { beforeEach, expect, it, vi } from "vitest";
import LegacyPos from "@/features/sales/pos/LegacyPos";
import api from "@/shared/api/apiClient";

// POS Old loads the first 2,000 products; in a bigger shop the product panel searches the rest on the server.

const mocks = vi.hoisted(() => ({ user: { id: 1, name: "Cashier", company_id: 1, store_id: 1, counter_id: 1, counter_name: "Till" } }));
vi.mock("react-redux", () => ({ useDispatch: () => vi.fn(), useSelector: selector => selector({ auth: { user: mocks.user } }) }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ connected: true, printHtml: vi.fn() }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock("@/shared/hooks/useStoreDisplayName", () => ({ default: () => "Coffee" }));
vi.mock("react-toastify", () => ({ toast: { error: vi.fn(), success: vi.fn(), info: vi.fn(), warn: vi.fn(), warning: vi.fn() } }));

const beans = { id: 1, barcode: "COFFEE", productName: "Coffee beans", qty: 20, price: 200, mrp: 200, tax: 0 };
const saree = { id: 9001, barcode: "SAREE", productName: "Silk saree", qty: 3, price: 900, mrp: 900, tax: 0 };
let capped;
beforeEach(() => {
  vi.clearAllMocks(); localStorage.clear(); sessionStorage.clear(); sessionStorage.setItem("activeStoreId", "1");
  capped = true;
  api.get.mockImplementation(async (url, { params } = {}) => ({ data: url === "/pos-sales/stock-products"
    ? (params?.search ? { data: [saree] } : { data: [beans], ...(capped ? { capped: true } : {}) })
    : { data: url === "/pos-old-sales/next-bill-no" ? { billNo: "OLD-0001" } : url === "/sales-customization" ? { printMode: "direct" } : [] } }));
});
const open = async () => {
  render(<MemoryRouter><LegacyPos /></MemoryRouter>);
  fireEvent.mouseEnter(await screen.findByTitle("Hover to open Products / Brands"));
  await screen.findByText("Coffee beans");
};
const searches = () => api.get.mock.calls.filter(([url, options]) => url === "/pos-sales/stock-products" && options?.params?.search);

it("finds and sells a product that was not in the first 2,000", async () => {
  await open();
  expect(screen.getByText("Showing the first 2,000 products. Search to find the others.")).toBeInTheDocument();
  fireEvent.change(screen.getByPlaceholderText("Search"), { target: { value: "saree" } });
  fireEvent.click(await screen.findByText("Silk saree"));
  expect(searches()).toEqual([["/pos-sales/stock-products", { params: { limit: 200, search: "saree" } }]]);
  await waitFor(() => expect(screen.getAllByText("Silk saree")).toHaveLength(2)); // the panel and the cart
});

it("searches on the screen alone when every product is loaded", async () => {
  capped = false;
  await open();
  expect(screen.queryByText(/first 2,000/)).not.toBeInTheDocument();
  fireEvent.change(screen.getByPlaceholderText("Search"), { target: { value: "saree" } });
  expect(await screen.findByText("No products found")).toBeInTheDocument();
  await new Promise((resolve) => setTimeout(resolve, 400));
  expect(searches()).toHaveLength(0);
});
