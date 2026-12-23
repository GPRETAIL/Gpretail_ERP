import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { toast } from "react-toastify";
import { beforeEach, expect, it, vi } from "vitest";
import PosReturn from "@/features/sales/pos/PosReturn";
import api from "@/shared/api/apiClient";
const mocks = vi.hoisted(() => ({ user: { id: 1, name: "Cashier", company_id: 1, store_id: 1, counter_id: 1, counter_name: "Till" } }));
vi.mock("react-redux", () => ({ useDispatch: () => vi.fn(), useSelector: selector => selector({ auth: { user: mocks.user } }) }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ connected: true, printHtml: vi.fn() }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock("@/shared/hooks/useStoreDisplayName", () => ({ default: () => "Coffee" }));
vi.mock("@/shared/components/UploadImportButton", () => ({ default: () => null }));
vi.mock("react-toastify", () => ({ toast: { error: vi.fn(), success: vi.fn(), info: vi.fn() } }));
beforeEach(() => {
  vi.clearAllMocks(); localStorage.clear(); sessionStorage.clear(); sessionStorage.setItem("activeStoreId", "1");
  api.get.mockImplementation(async url => ({ data: { data:
    url === "/pos-returns/next-return-no" ? { returnNo: "RR/1" } :
    url === "/pos-returns/source-bill" ? { id: 7, billNo: "261031-0001", items: [{ productId: 3, productName: "Coffee beans", barcode: "COFFEE", qty: 1, maxQty: 1, price: 900 }] } : []
  } }));
});

it("opens with no bill selected and loads a bill by the number printed on the receipt", async () => {
  render(<MemoryRouter><PosReturn /></MemoryRouter>);
  const lookup = await screen.findByPlaceholderText("Bill (SB/…) or product barcode");
  fireEvent.change(lookup, { target: { value: "261031-0001" } });
  fireEvent.keyDown(lookup, { key: "Enter" });
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/pos-returns/source-bill", { params: { billNo: "261031-0001" } }));
  expect(api.get).not.toHaveBeenCalledWith("/pos-returns/return-product-barcode", expect.anything());
  await screen.findByText("Coffee beans");
  // The explanation opens from the (i) beside Selected Bill, not as text on the page.
  expect(screen.queryByText(/Source bill #/)).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "About this bill return" }));
  expect(await screen.findByText(/Source bill #/)).toBeInTheDocument();
});

it("keeps two sizes as separate return lines, adds one when a size is scanned again, and counts a single-piece label once", async () => {
  api.get.mockImplementation(async (url, options) => {
    const code = options?.params?.barcode;
    return { data: { data: url === "/pos-returns/next-return-no" ? { returnNo: "RR/1" }
      : url === "/pos-returns/return-product-barcode" ? { standalone: true, items: [{ productId: 4, variantId: code === "VAR-4-1" ? 1 : 2, barcodeId: code === "CX1" ? 9 : null, singlePiece: code === "CX1", barcode: code, productName: "New check", qty: 1, price: 100 }] } : [] } };
  });
  render(<MemoryRouter><PosReturn /></MemoryRouter>);
  const lookup = await screen.findByPlaceholderText("Bill (SB/…) or product barcode");
  for (const code of ["VAR-4-1", "VAR-4-2", "VAR-4-2", "CX1", "CX1"]) {
    const calls = api.get.mock.calls.length;
    fireEvent.change(lookup, { target: { value: code } });
    fireEvent.keyDown(lookup, { key: "Enter" });
    await waitFor(() => expect(api.get.mock.calls.length).toBeGreaterThan(calls));
    await screen.findByText(code);
    await waitFor(() => expect(lookup).toHaveValue(""));
  }
  expect(screen.getAllByText("New check")).toHaveLength(3);
  expect(screen.getAllByRole("spinbutton").map((box) => box.value)).toEqual(["1", "2", "1"]);
  expect(toast.error).toHaveBeenCalledWith(expect.stringContaining("CX1 is already in this return"));
});
