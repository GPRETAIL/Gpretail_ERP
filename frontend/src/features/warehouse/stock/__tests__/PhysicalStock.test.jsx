import { render, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { expect, it, vi } from "vitest";
import PhysicalStock from "@/features/warehouse/stock/PhysicalStock";
import api from "@/shared/api/apiClient";

const table = vi.hoisted(() => ({ props: null }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn() } }));
vi.mock("@/shared/components/ExportBottomSheet", () => ({ default: () => null }));
vi.mock("@/shared/components/FilterableDataTable", () => ({ default: (props) => { table.props = props; return null; } }));

// The server sends the whole product record in `product`; the list once printed it as "[object Object]".
it("shows the product's name, not the record", async () => {
  api.get.mockResolvedValue({ data: { data: [
    { id: 1, barcode: "SS00100", product_name: "Cotton Shirt", product: { id: 5, name: "Shirt" }, qty: 1 },
    { id: 2, barcode: "SS00099", product_name: null, product: { id: 5, name: "Shirt" }, qty: 1 },
    { id: 3, barcode: "SS00098", product_name: null, product: null, qty: 1 },
  ], pagination: { total: 3, totalPages: 1 } } });
  render(<MemoryRouter><PhysicalStock /></MemoryRouter>);
  await waitFor(() => expect(table.props.rows).toHaveLength(3));
  const column = table.props.columns.find((item) => item.key === "product");
  expect(table.props.rows.map((row) => column.valueGetter(row))).toEqual(["Cotton Shirt", "Shirt", ""]);
});
