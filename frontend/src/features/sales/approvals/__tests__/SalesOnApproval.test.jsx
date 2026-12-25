import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router-dom";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), error: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock("react-redux", () => ({ useSelector: (selector) => selector({ auth: { user: { role: "cashier", store_id: 1 } } }) }));
vi.mock("@/shared/utils/tablePreferences", () => ({ fetchTablePreference: vi.fn().mockResolvedValue(null), saveTablePreference: vi.fn() }));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: mocks.error, info: vi.fn(), warning: vi.fn() } }));
import SalesOnApproval from "@/features/sales/approvals/SalesOnApproval";
import { TransferActivityProvider } from "@/features/store/context/TransferActivityContext";

beforeEach(() => {
  Object.values(mocks).forEach((mock) => mock.mockReset());
  mocks.get.mockImplementation(async (url) => ({ data: { data:
    url === "/barcodes/physical-stock" ? [{ id: 7, product_id: 1, variant_id: 1, barcode: "890123", product_name: "Silk Saree", qty: 5, final_price: 100, sales_tax_rate: 5 }]
      : url === "/pos-sales/salesman-lookup" ? { id: 31, employeeCode: "E01", name: "Ravi" } : [] } }));
  mocks.post.mockResolvedValue({ data: { data: { approval_no: "APP-1" } } });
});
afterEach(cleanup);

it("sends the product's own tax, the credit choice and the salesperson's id with the request", async () => {
  render(<MemoryRouter><TransferActivityProvider><SalesOnApproval /></TransferActivityProvider></MemoryRouter>);
  const scan = await screen.findByPlaceholderText("Scan / enter barcode");
  await waitFor(() => expect(mocks.get).toHaveBeenCalledWith("/barcodes/physical-stock", expect.anything()));
  await waitFor(() => {
    fireEvent.change(scan, { target: { value: "890123" } });
    fireEvent.keyDown(scan, { key: "Enter" });
    expect(screen.getByLabelText("Assign sales man")).toBeInTheDocument();
  });

  fireEvent.click(screen.getByLabelText("Assign sales man"));
  const code = await screen.findByPlaceholderText("Write or scan Sales Man ID");
  fireEvent.change(code, { target: { value: "E01" } });
  fireEvent.keyDown(code, { key: "Enter" });
  expect(await screen.findByText("Ravi")).toBeInTheDocument();

  fireEvent.click(screen.getByRole("checkbox", { name: "Credit" }));
  fireEvent.click(screen.getByRole("button", { name: /^save/i }));
  expect(mocks.error).toHaveBeenCalledWith("Select the customer who buys on credit");
  expect(mocks.post).not.toHaveBeenCalled();

  fireEvent.change(screen.getByPlaceholderText("Customer name"), { target: { value: "Meena" } });
  fireEvent.click(screen.getByRole("button", { name: /^save/i }));
  await waitFor(() => expect(mocks.post).toHaveBeenCalledWith("/sales-on-approval", expect.objectContaining({
    isCredit: true, igst: false, placeOfSupplyStateId: null,
    items: [expect.objectContaining({ barcodeId: "7", price: 100, tax: 5, salesManId: 31, salesManName: "Ravi" })],
  })));
});
