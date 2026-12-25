import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { Provider } from "react-redux";
import { configureStore } from "@reduxjs/toolkit";
import { afterEach, beforeEach, expect, it, vi } from "vitest";

const mocks = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: mocks.get, post: vi.fn() } }));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn(), warn: vi.fn() } }));
vi.mock("@/shared/theme/themeContext", async (original) => ({ ...(await original()), useTheme: () => ({ theme: "light" }) }));
vi.mock("@/shared/components/ExportBottomSheet", () => ({ default: () => null }));
vi.mock("@/shared/components/FilterableDataTable", () => ({ default: ({ rows, columns }) => (
  <table><tbody>{rows.map((row) => <tr key={row.id}>{columns.map((column) => {
    const value = column.valueGetter ? column.valueGetter(row) : row[column.key];
    return <td key={column.key} title={column.label}>{column.render ? column.render(value, row) : value}</td>;
  })}</tr>)}</tbody></table>
) }));
import SupplierPayment from "@/features/finance/SupplierPayment";

const PAYMENT = { id: 4, payment_no: "SPAY-4", payment_date: "2026-12-05T00:00:00.000000Z", amount: "5800.00", payment_mode: "UPI", reference_no: "UTR9", supplier: { name: "Surat Fabrics" }, creator: { name: "Asha" } };
const BILL = { id: 9, invoice_type: "direct", invoice_no: "P-2", supplier_name: "Surat Fabrics", invoice_date: "2026-12-10", due_date: "2026-12-15", overdue: true, total: 5900, paid: 0, returned_amount: 100, balance: 5800, days: 5, discount_perc: 0 };

beforeEach(() => {
  mocks.get.mockReset();
  mocks.get.mockImplementation(async (url) => ({ data: {
    data: url === "/supplier-payments/history" ? [PAYMENT] : url === "/supplier-payments/pending" ? [BILL] : [], pagination: { total: 1, totalPages: 1 }, totalPayable: 5800,
  } }));
});
afterEach(cleanup);

const open = () => render(
  <Provider store={configureStore({ reducer: { auth: () => ({ user: { id: 1 }, permissions: [] }) } })}>
    <MemoryRouter><SupplierPayment /></MemoryRouter>
  </Provider>
);

it("payments made show their number, date, supplier, amount and mode", async () => {
  open();
  fireEvent.click(screen.getAllByRole("button", { name: /search/i })[0]);
  expect(await screen.findByText("SPAY-4")).toBeInTheDocument();
  expect(screen.getByTitle("Date")).toHaveTextContent("2026-12-05");
  expect(screen.getByTitle("Supplier Name")).toHaveTextContent("Surat Fabrics");
  expect(screen.getByTitle("Amount")).toHaveTextContent("5,800");
  expect(screen.getByTitle("Mode")).toHaveTextContent("UPI");
  expect(screen.getByTitle("Paid By")).toHaveTextContent("Asha");
});

it("only filters the server applies are on the page, and open bills show their due date and what was returned", async () => {
  const { container } = open();
  ["Retail Location", "Agent", "Section"].forEach((label) => expect(screen.queryByText(label)).not.toBeInTheDocument());
  fireEvent.change(container.querySelectorAll('input[type="date"]')[0], { target: { value: "2026-12-01" } });
  fireEvent.click(screen.getAllByRole("button", { name: /search/i }).at(-1));
  expect(await screen.findByTitle("Due Date")).toHaveTextContent("2026-12-15");
  expect(screen.getByTitle("Returned / Set Off")).toHaveTextContent("100");
  await waitFor(() => expect(mocks.get).toHaveBeenCalledWith("/supplier-payments/pending", expect.objectContaining({ params: expect.objectContaining({ from_date: "2026-12-01" }) })));
});
