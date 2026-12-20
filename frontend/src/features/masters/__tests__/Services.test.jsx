import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { beforeEach, expect, it, vi } from "vitest";
import Services from "@/features/masters/Services";

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: api }));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const rows = [{ id: 3, code: "SRV-0001", name: "Blouse stitching", selling_price: 350, tax_id: 2, tax_name: "GST 5%", hsn_code: "998821", is_active: true }];
beforeEach(() => {
  vi.clearAllMocks();
  api.get.mockImplementation(async (url) => ({ data: { data: url === "/services" ? rows : [{ id: 2, name: "GST 5%" }] } }));
  api.post.mockResolvedValue({ data: { data: {} } });
  api.delete.mockResolvedValue({ data: { message: "Service deleted." } });
});

it("lists services and adds one with its price, tax and SAC code", async () => {
  render(<MemoryRouter><Services /></MemoryRouter>);
  expect(await screen.findByText("Blouse stitching")).toBeInTheDocument();
  expect(screen.getByText("998821")).toBeInTheDocument();
  expect(api.get).toHaveBeenCalledWith("/services", { params: { include_inactive: 1 } });

  fireEvent.click(screen.getByRole("button", { name: "New" }));
  fireEvent.change(screen.getByLabelText(/Service name/), { target: { value: "Saree fall" } });
  fireEvent.change(screen.getByLabelText(/Price/), { target: { value: "120" } });
  fireEvent.change(screen.getByLabelText("SAC code"), { target: { value: "998821" } });
  fireEvent.click(screen.getByRole("button", { name: "Save" }));
  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/services", expect.objectContaining({ name: "Saree fall", selling_price: 120, hsn_code: "998821", tax_id: null })));
});

it("asks before deleting and explains a billed service is switched off", async () => {
  render(<MemoryRouter><Services /></MemoryRouter>);
  fireEvent.click(await screen.findByRole("button", { name: "Delete Blouse stitching" }));
  expect(screen.getByText(/switched off instead/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: /^(Confirm|Delete|Yes)/ }));
  await waitFor(() => expect(api.delete).toHaveBeenCalledWith("/services/3"));
});
