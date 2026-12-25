import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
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
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/size-groups", expect.anything()));
  fireEvent.mouseDown(screen.getAllByText("Select Sales Tax")[0]);
  fireEvent.click(screen.getAllByText("Select Sales Tax")[0]);
  expect(await screen.findByText("GST (5%)")).toBeInTheDocument();
  expect(screen.getByText("TCS (1%)")).toBeInTheDocument();
});

const CHOICES = {
  "/taxes": [{ id: 2, name: "GST", tax_percentage: 5 }],
  "/brands": [{ id: 7, name: "Ramraj" }],
  "/attributes/barcodeid": [{ id: 57, name: "EAN13" }],
  "/attributes/division": [{ id: 9, name: "North" }],
  "/attributes/dumpinggroup": [{ id: 10, name: "Old stock" }],
};
const PRODUCT = { id: 3, code: "P-3", name: "Shirt", hsn: "6205", brand_id: 7, barcode: "P-3", barcode_id: 57, section: "North", sales_tax_id: 2, purchase_tax_id: 2 };
const box = (name) => document.querySelector(`[name="${name}"]`);
const texts = (name) => [...box(name).options].map((option) => option.textContent);

it("offers every choice of its lists, and an edit keeps the brand, barcode and Barcode ID", async () => {
  api.get.mockImplementation(async (url) => ({ data: { data: url === "/products/3" ? PRODUCT : CHOICES[url] || [] } }));
  api.put.mockResolvedValue({ data: {} });
  render(<MemoryRouter initialEntries={["/masters/product/3"]}><Routes><Route path="/masters/product/:code" element={<ProductForm />} /></Routes></MemoryRouter>);
  await waitFor(() => expect(box("name").value).toBe("Shirt"));
  await waitFor(() => expect(texts("brand")).toContain("Ramraj"));
  expect(texts("section")).toContain("North");
  expect(texts("dumpingValue")).toContain("Old stock");
  expect([box("brand").value, box("barcodeID").value, box("barcode").value]).toEqual(["7", "57", "P-3"]);
  // The whole list, not the first 50.
  ["/brands", "/size-groups", "/attributes/productgroups"].forEach((url) => expect(api.get).toHaveBeenCalledWith(url, expect.objectContaining({ params: expect.objectContaining({ all: "true" }) })));

  fireEvent.change(box("name"), { target: { value: "Shirt New" } });
  fireEvent.click(screen.getByRole("button", { name: "Save" }));
  await waitFor(() => expect(api.put).toHaveBeenCalled());
  expect(api.put.mock.calls[0][1]).toMatchObject({ name: "Shirt New", brand_id: 7, barcode: "P-3", barcode_id: 57 });
});
