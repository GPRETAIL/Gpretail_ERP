import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import api from "@/shared/api/apiClient";
import ProductForm from "../ProductForm";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }));
afterEach(cleanup);

it("still lists the taxes when the user may not open another list the form loads", async () => {
  vi.spyOn(console, "error").mockImplementation(() => {});
  api.get.mockImplementation(async (url) => {
    if (url === "/taxes") return { data: { data: [{ id: 2, name: "GST", tax_percentage: 5 }, { id: 1, name: "TCS", tax_percentage: 1 }] } };
    if (url === "/size-groups") throw Object.assign(new Error("Forbidden"), { response: { status: 403 } });
    return { data: { data: [] } };
  });
  render(<MemoryRouter initialEntries={["/masters/product/new"]}><ProductForm /></MemoryRouter>);
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/size-groups"));
  fireEvent.mouseDown(screen.getAllByText("Select Sales Tax")[0]);
  fireEvent.click(screen.getAllByText("Select Sales Tax")[0]);
  expect(await screen.findByText("GST (5%)")).toBeInTheDocument();
  expect(screen.getByText("TCS (1%)")).toBeInTheDocument();
});
