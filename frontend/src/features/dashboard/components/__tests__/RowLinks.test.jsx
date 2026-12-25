import { afterEach, expect, it } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { MemoryRouter, useLocation } from "react-router-dom";
import SalesRecentSalesTable from "@/features/dashboard/components/sales/SalesRecentSalesTable";
import WarehouseIncomingShipmentsTable from "@/features/dashboard/components/warehouse/WarehouseIncomingShipmentsTable";
import { DataQualityGapsCard } from "@/features/dashboard/components/masters/MastersKpiSummary";

function Where() {
  const { pathname, search } = useLocation();
  return <p data-testid="where">{pathname + search}</p>;
}
const show = (page) => render(<MemoryRouter initialEntries={["/dashboard"]}>{page}<Where /></MemoryRouter>);
const where = () => screen.getByTestId("where").textContent;
afterEach(cleanup);

it("a recent sale opens that bill, not an empty one", () => {
  show(<SalesRecentSalesTable recentSales={[{ id: 1, invoice_no: "INV/7", customer_name: "Ravi", grand_total: 10 }]} />);
  fireEvent.click(screen.getByText("INV/7"));
  expect(where()).toBe("/sales/bill-reprint?q=INV%2F7");
});

it("an incoming shipment opens that purchase", () => {
  show(<WarehouseIncomingShipmentsTable incoming={[{ id: 12, purchase_no: "DP-12", supplier_name: "Mill" }]} />);
  fireEvent.click(screen.getByText("DP-12"));
  expect(where()).toBe("/warehouse/direct-purchase?edit=12");
});

it("the missing HSN count is not a link to a list that shows every product", () => {
  show(<DataQualityGapsCard summary={{ missing_hsn_count: 25 }} />);
  expect(screen.getByText("25")).toBeInTheDocument();
  expect(screen.queryByRole("button")).not.toBeInTheDocument();
});
