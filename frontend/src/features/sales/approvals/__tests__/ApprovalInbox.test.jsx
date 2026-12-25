import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router-dom";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
import ApprovalInbox from "@/features/sales/approvals/ApprovalInbox";

const APPROVAL = {
  id: 5, approval_no: "APP-1", sale_at: "2026-12-20 10:00:00", status: "BILLED", amount: 199.5, bill_no: "261220-0004", customer_name: "Meena",
  customer: { name: "Meena", phone: "9000000001", email: "meena@example.test" },
  items: [{ id: 1, barcode: "890123", product_name: "Silk Saree", quantity: "2.000", price: "100.00", tax_rate: "5.00", discount: "10.00", total: 199.5 }],
};

beforeEach(() => {
  mocks.get.mockReset();
  mocks.get.mockImplementation(async (url, config) => ({ data: { data:
    url === "/sales-on-approval" ? [APPROVAL]
      : url === "/sales-on-approval/5" ? APPROVAL
        : url === "/products" ? (config?.params?.search ? [{ id: 9, name: "Old Dhoti" }] : [{ id: 1, name: "Silk Saree" }])
          : [] } }));
});
afterEach(cleanup);

it("shows the bill number, the customer's contacts and each line's label, quantity, tax and total", async () => {
  render(<MemoryRouter><ApprovalInbox /></MemoryRouter>);
  expect(await screen.findByText("261220-0004")).toBeInTheDocument();

  fireEvent.click(screen.getByRole("button", { name: /view/i }));
  const row = (await screen.findByText("890123")).closest("tr");
  expect(within(row).getAllByRole("cell").map((cell) => cell.textContent)).toEqual(["890123", "Silk Saree", "2", "100.00", "5.00", "10.00", "199.50"]);
  expect(screen.getByText("Mobile: 9000000001")).toBeInTheDocument();
  expect(screen.getByText("Email: meena@example.test")).toBeInTheDocument();
});

it("finds any product of the store for the filter, not only those on the newest labels", async () => {
  render(<MemoryRouter><ApprovalInbox /></MemoryRouter>);
  await screen.findByText("261220-0004");
  fireEvent.click(await screen.findByText("All products"));
  fireEvent.change(screen.getByPlaceholderText("Search product..."), { target: { value: "dhoti" } });
  fireEvent.click(await screen.findByText("Old Dhoti"));
  fireEvent.click(screen.getByRole("button", { name: /search/i }));

  await waitFor(() => expect(mocks.get).toHaveBeenCalledWith("/sales-on-approval", expect.objectContaining({ params: expect.objectContaining({ product: "Old Dhoti" }) })));
});
