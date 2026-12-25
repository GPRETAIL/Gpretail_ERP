import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router-dom";

const api = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: api }));
vi.mock("react-redux", () => ({ useSelector: (pick) => pick({ auth: { user: { id: 1, role: "admin", store_id: 1 } } }) }));
vi.mock("@/shared/utils/tablePreferences", () => ({ fetchTablePreference: vi.fn().mockResolvedValue(null), saveTablePreference: vi.fn() }));
import { TransferActivityProvider } from "@/features/store/context/TransferActivityContext";
import ChangeLog from "../ChangeLog";
import { headingRows, lineTables, summary, valueOf } from "../utils/entries";

const bill = { id: 9, at: "2026-12-25T04:30:00Z", user_name: "Ravi", action: "deleted", action_name: "Deleted", subject: "pos_sales", subject_name: "POS bill", label: "INV-9", amount: 1250, changes: [], store_name: "Main Branch", source: "web", source_name: "Website", ip_address: "10.0.0.9", has_document: true };
const price = { id: 8, at: "2026-12-25T04:00:00Z", user_name: null, action: "changed", action_name: "Changed", subject: "products", subject_name: "Product", label: "Shirt (P1)", amount: null, store_name: "Main Branch", source: "system", source_name: "The app itself", ip_address: null, has_document: false,
  changes: [{ field: "Selling price", from: "100.00", to: "80.00" }] };
const copy = {
  record: { id: 5, invoice_no: "INV-9", customer_id: 3, sale_date: "2026-12-25 04:00:00", grand_total: "1250.00", round_off: "0.00", counter_id: 4, master_details: { remarks: "Gift wrap" } },
  lines: { Items: [{ product_id: 7, quantity: "2.00", selling_price: "625.00", discount: "0.00", is_gift: 0 }], Payments: [{ payment_mode: "CASH", amount: "1250.00" }] },
  names: { customer_id: { 3: "Anbu" }, product_id: { 7: "Cotton shirt" } },
};

const listCalls = () => api.get.mock.calls.filter(([url]) => url === "/change-log").map(([, { params }]) => params);
const open = () => render(<MemoryRouter><TransferActivityProvider><ChangeLog /></TransferActivityProvider></MemoryRouter>);

beforeEach(() => {
  vi.clearAllMocks();
  api.get.mockImplementation(async (url) => {
    if (url === "/change-log/options") return { data: { data: { actions: [{ value: "deleted", label: "Deleted" }], subjects: [{ value: "pos_sales", label: "POS bill" }], users: [{ value: 2, label: "Ravi" }] } } };
    if (url === "/change-log/9") return { data: { data: { ...bill, document: copy } } };
    if (url === "/change-log/8") return { data: { data: { ...price, document: null } } };
    return { data: { data: [bill, price], pagination: { mode: "offset", total: 2, total_pages: 1 } } };
  });
});

describe("Change Log", () => {
  it("lists who did what and opens a deleted bill with its items", async () => {
    open();
    expect(await screen.findByText("INV-9")).toBeTruthy();
    expect(screen.getByText("Selling price: 100.00 to 80.00")).toBeTruthy();
    expect(screen.getAllByText("The app itself").length).toBeGreaterThan(0);

    fireEvent.click(screen.getByRole("button", { name: "Open POS bill INV-9" }));
    const dialog = await screen.findByRole("dialog", { name: "POS bill INV-9: deleted" });
    const items = await within(dialog).findByRole("table", { name: "Items" });
    expect(within(items).getAllByRole("columnheader").map((head) => head.textContent)).toEqual(["Product", "Quantity", "Selling price"]);
    expect(within(items).getByText("Cotton shirt")).toBeTruthy();
    expect(within(dialog).getByText("As it was when it was deleted")).toBeTruthy();
    expect(within(dialog).getByText("Anbu")).toBeTruthy();
    fireEvent.click(within(dialog).getByRole("button", { name: "Close" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("shows before and after of a change that has no document", async () => {
    open();
    fireEvent.click(await screen.findByRole("button", { name: "Open Product Shirt (P1)" }));
    const table = await screen.findByRole("table", { name: "What changed" });
    expect(within(table).getAllByRole("cell").map((one) => one.textContent)).toEqual(["Selling price", "100.00", "80.00"]);
  });

  it("asks the server for the chosen dates and goes back to everything", async () => {
    open();
    await screen.findByText("INV-9");
    fireEvent.change(screen.getByLabelText("From"), { target: { value: "2026-12-01" } });
    await waitFor(() => expect(listCalls().at(-1)).toMatchObject({ from: "2026-12-01", page: 1 }));
    fireEvent.click(await screen.findByRole("button", { name: "Clear" }));
    await waitFor(() => expect(listCalls().at(-1)).not.toHaveProperty("from"));
  });

  it("says when the list could not be loaded", async () => {
    api.get.mockImplementation(async (url) => {
      if (url === "/change-log/options") return { data: { data: {} } };
      throw { response: { data: { message: "Select a store first" } } };
    });
    open();
    expect(await screen.findByText("Select a store first")).toBeTruthy();
  });
});

describe("words of an entry", () => {
  it("puts the first changes on one line", () => {
    const change = (field, from, to) => ({ field, from, to });
    expect(summary([change("Password", null, "changed")])).toBe("Password changed");
    expect(summary([change("Role", "cashier", "manager"), change("Phone", "98", null), change("Name", null, "Kavi")])).toBe("Role: cashier to manager. Phone: 98 removed, and 1 more");
  });

  it("leaves out empty and internal columns and never shows a bare number for a name", () => {
    const heading = Object.fromEntries(headingRows(copy));
    expect(heading).toMatchObject({ Remarks: "Gift wrap", "Invoice number": "INV-9", Customer: "Anbu", "Grand total": "1250.00" });
    expect(Object.keys(heading)).not.toEqual(expect.arrayContaining(["Counter"]));
    expect(heading).not.toHaveProperty("Round off");
    expect(lineTables({ lines: { Items: [{ product_id: 7, product_name: "Shirt", variant_id: 3, size: "40", quantity: "2.000", qty: "2.000", cost: "10.00", cost_price: "12.00" }] }, names: { product_id: { 7: "Cotton shirt" }, variant_id: { 3: "SKU" } } })[0])
      .toMatchObject({ columns: [{ label: "Product name" }, { label: "Size" }, { label: "Quantity" }, { label: "Cost" }, { label: "Cost price" }], rows: [["Shirt", "40", "2", "10.00", "12.00"]] });
    expect(lineTables(copy).map(({ title, rows }) => [title, rows.length])).toEqual([["Items", 1], ["Payments", 1]]);
    expect(valueOf("lr_date", "2026-12-01")).toContain("Dec");
    expect(valueOf("payments", [{ mode: "CASH", amount: 5 }, { mode: "UPI", amount: 7 }])).toBe("CASH 5; UPI 7");
  });
});
