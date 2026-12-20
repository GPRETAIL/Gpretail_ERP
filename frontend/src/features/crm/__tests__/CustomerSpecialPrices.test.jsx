import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import CustomerSpecialPrices from "@/features/crm/CustomerSpecialPrices";
import api from "@/shared/api/apiClient";
import { toast } from "react-toastify";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), put: vi.fn() } }));
vi.mock("react-toastify", () => ({ toast: { error: vi.fn(), success: vi.fn(), info: vi.fn() } }));

const rows = [
  { id: 1, product_id: 10, variant_id: null, product_name: "Cotton saree", product_code: "P10", list_price: 1200, price: 1000 },
  { id: 2, product_id: 11, variant_id: null, product_name: "Silk saree", product_code: "P11", list_price: 5000, price: 4500 },
];

beforeEach(() => {
  vi.clearAllMocks();
  api.get.mockResolvedValue({ data: { data: rows } });
  api.put.mockImplementation(async (url, body) => ({ data: { data: body.prices.map((row) => ({ ...rows.find((r) => r.product_id === row.product_id), price: row.price })) } }));
});
afterEach(cleanup);

it("shows each special price against the normal price, and saves the edited list", async () => {
  render(<CustomerSpecialPrices customerId="7" />);
  expect(await screen.findByText("Cotton saree")).toBeInTheDocument();
  expect(api.get).toHaveBeenCalledWith("/customers/7/prices");
  expect(screen.getByText("-200.00")).toBeInTheDocument();
  const save = screen.getByRole("button", { name: /Save/ });
  expect(save).toBeDisabled();

  fireEvent.change(screen.getByLabelText("Special price for Cotton saree"), { target: { value: "950" } });
  fireEvent.click(screen.getByRole("button", { name: "Remove Silk saree" }));
  expect(screen.queryByText("Silk saree")).not.toBeInTheDocument();
  fireEvent.click(save);

  await waitFor(() => expect(api.put).toHaveBeenCalledWith("/customers/7/prices", { prices: [{ product_id: 10, variant_id: null, price: 950 }] }));
  expect(toast.success).toHaveBeenCalledWith("Special prices saved.");
});

it("will not save a product without a price", async () => {
  render(<CustomerSpecialPrices customerId="7" />);
  fireEvent.change(await screen.findByLabelText("Special price for Cotton saree"), { target: { value: "" } });
  fireEvent.click(screen.getByRole("button", { name: /Save/ }));
  expect(toast.error).toHaveBeenCalledWith("Enter a price for every product, or remove it from the list.");
  expect(api.put).not.toHaveBeenCalled();
});

it("shows the server's reason when saving is refused", async () => {
  api.put.mockRejectedValue({ response: { status: 403, data: { message: "You do not have permission to change master data." } } });
  render(<CustomerSpecialPrices customerId="7" />);
  fireEvent.change(await screen.findByLabelText("Special price for Cotton saree"), { target: { value: "900" } });
  fireEvent.click(screen.getByRole("button", { name: /Save/ }));
  await waitFor(() => expect(toast.error).toHaveBeenCalledWith("You do not have permission to change master data."));
});
