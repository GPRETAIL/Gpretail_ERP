import { render, screen } from "@testing-library/react";
import { expect, it, vi } from "vitest";
import PivotTable from "@/shared/components/PivotTable";

const exported = vi.hoisted(() => ({ rows: [] }));
vi.mock("@/shared/components/ExportBottomSheet", () => ({ default: ({ rows }) => { exported.rows = rows; return null; } }));

it("says how many rows are shown and keeps Others in the table and the export", () => {
  render(<PivotTable title="T" rows={[{ key: "1", label: "Shirt" }, { key: "__others__", label: "Others (60 more)", count: 60 }]} columns={[{ key: "9", label: "Mill" }]}
    cells={{ 1: { 9: 100 }, __others__: { 9: 40 } }} rowTotals={{ 1: 100, __others__: 40 }} colTotals={{ 9: 140 }} grandTotal={140} />);
  expect(screen.getByText(/1 of 61 rows shown, the rest under Others, 1 column$/)).toBeInTheDocument();
  expect(screen.getByText("Others (60 more)")).toBeInTheDocument();
  expect(exported.rows.map((row) => row.total)).toEqual([100, 40, 140]);
});
