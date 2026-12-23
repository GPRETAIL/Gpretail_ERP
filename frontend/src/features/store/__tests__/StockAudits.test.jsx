import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { beforeEach, expect, it, vi } from "vitest";
import StockAudits from "@/features/store/StockAudits";
import api from "@/shared/api/apiClient";
import { TransferActivityProvider } from "@/features/store/context/TransferActivityContext";

vi.mock("react-redux", () => ({ useSelector: (selector) => selector({ auth: { user: { id: 3, store_id: 2, role: "admin" } } }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/shared/utils/tablePreferences", () => ({ fetchTablePreference: vi.fn().mockResolvedValue(null), saveTablePreference: vi.fn() }));

const settings = { approve_role: "supervisor", reason_required: true, blind: true, uncounted: "keep" };
const base = { id: 7, audit_no: "AUD-7", audit_date: "2026-12-23", status: "in_progress", blind: true, scope: null, store: { name: "Main" }, creator: { name: "Asha" }, can_approve: true, settings,
  expected_lines: 4, counted_lines: 1, counted_pieces: 3, counters: [{ name: "Asha", pieces: 3 }], recount: [], recent: [{ id: 50, name: "Cotton Shirt", code: "SHIRT", size: "M", quantity: 3, counted_qty: 3 }] };
const line = (id, more) => ({ id, product_id: id, variant_id: id, name: `Item ${id}`, code: `C${id}`, size: null, design: null, section: null, system_qty: 10, counted_qty: 10, difference_qty: 0, value: 0, moved: false, decision: null, notes: null, applied_qty: null, result: "matched", ...more });
const lines = [line(1), line(2, { counted_qty: 8, difference_qty: -2, value: -100, result: "short" }), line(3, { counted_qty: 11, difference_qty: 1, value: 50, result: "excess", moved: true }),
  line(null, { product_id: 4, variant_id: 4, name: "Item 4", code: "C4", counted_qty: null, difference_qty: -10, value: -500, result: "not_counted" })];
let audit;
const open = (path = "/store/physical-stock-audit/7") => render(<MemoryRouter initialEntries={[path]}><TransferActivityProvider><Routes>
  <Route path="/store/physical-stock-audit" element={<StockAudits />} /><Route path="/store/physical-stock-audit/:id" element={<StockAudits />} />
</Routes></TransferActivityProvider></MemoryRouter>);
const scan = (code, quantity) => {
  if (quantity) fireEvent.change(screen.getByLabelText("Quantity"), { target: { value: quantity } });
  fireEvent.change(screen.getByLabelText("Scan or type a barcode"), { target: { value: code } });
  fireEvent.click(screen.getByRole("button", { name: "Count" }));
};

beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
  audit = base;
  api.get.mockImplementation(async (url) => ({ data: url === "/stock-audits" ? { data: [{ ...base, different_lines: 0 }] }
    : url === "/stock-audits/options" ? { data: { brands: [{ id: 5, name: "Ramraj" }], categories: [], sections: [], settings, can_approve: true } }
      : url.endsWith("/lines") ? { data: lines, shows_value: true } : { data: audit } }));
  api.post.mockResolvedValue({ data: { message: "Done.", data: { id: 51, name: "Cotton Shirt", code: "SHIRT", size: "M", counted_qty: 5, quantity: 2 } } });
});

it("counts a scan, shows the item and its count, and is ready for the next one", async () => {
  open();
  await screen.findByText("1 of 4 items counted");
  scan("SHIRT", "2");
  expect(await screen.findByLabelText("Counted 5")).toBeInTheDocument();
  expect(api.post).toHaveBeenCalledWith("/stock-audits/7/count", expect.objectContaining({ code: "SHIRT", quantity: 2, client_key: expect.any(String) }));
  expect(screen.getByLabelText("Scan or type a barcode")).toHaveValue("");
  expect(screen.getByLabelText("Quantity")).toHaveValue(1);
  // Enter (a scanner's last key) must count, not jump to Quantity.
  expect(screen.getByLabelText("Quantity").closest("form")).toHaveAttribute("data-enter-ignore", "true");
  expect(screen.queryByText(/System stock/)).not.toBeInTheDocument();
});

it("keeps a count made without a connection on this device and sends the same one later", async () => {
  open();
  await screen.findByText("1 of 4 items counted");
  api.post.mockRejectedValueOnce(new Error("Network Error"));
  vi.useFakeTimers();
  scan("SHIRT");
  await act(async () => { await vi.advanceTimersByTimeAsync(10); });
  expect(screen.getByText(/1 count\(s\) are kept on this device/)).toBeInTheDocument();
  expect(JSON.parse(localStorage.getItem("stock-audit-counts:7"))).toHaveLength(1);
  await act(async () => { await vi.advanceTimersByTimeAsync(5000); });
  vi.useRealTimers();
  const sent = api.post.mock.calls.map(([, body]) => body.client_key);
  expect(sent).toHaveLength(2);
  expect(sent[0]).toBe(sent[1]);
  expect(JSON.parse(localStorage.getItem("stock-audit-counts:7"))).toEqual([]);
});

it("says why a scan was refused, asks for a size, and takes a count back", async () => {
  open();
  await screen.findByText("1 of 4 items counted");
  api.post.mockRejectedValueOnce({ response: { status: 422, data: { errors: { code: ["This label is already counted in this audit."] } } } });
  scan("PC-1");
  expect(await screen.findByText(/already counted in this audit/)).toBeInTheDocument();
  api.post.mockRejectedValueOnce({ response: { status: 409, data: { code: "CHOOSE_SIZE", data: { product_id: 9, name: "Shirt", choices: [{ variant_id: 91, label: "M" }, { variant_id: 92, label: "L" }] } } } });
  scan("SHIRT", "4");
  fireEvent.click(await screen.findByRole("button", { name: "L" }));
  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/stock-audits/7/count", expect.objectContaining({ product_id: 9, variant_id: 92, quantity: 4 })));
  await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
  fireEvent.click(screen.getByRole("button", { name: /Take back 3 of Cotton Shirt/ }));
  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/stock-audits/7/counts/50/undo"));
});

it("holds approval until moved items are decided, then asks for a reason", async () => {
  audit = { ...base, status: "review" };
  open();
  expect(await screen.findByText(/1 item\(s\) were sold or received while being counted/)).toBeInTheDocument();
  expect(screen.getByRole("button", { name: "Approve" })).toBeDisabled();
  fireEvent.click(screen.getByRole("button", { name: "Show them" }));
  fireEvent.click(await screen.findByRole("checkbox", { name: "Select Item 3" }));
  lines[2] = { ...lines[2], decision: "accept" };
  fireEvent.click(screen.getByRole("button", { name: "Use the count" }));
  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/stock-audits/7/decide", { items: [3], decision: "accept" }));
  await waitFor(() => expect(screen.getByRole("button", { name: "Approve" })).toBeEnabled());
  expect(screen.getByText("Item 2")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Approve" }));
  const dialog = await screen.findByRole("dialog");
  const confirm = within(dialog).getByRole("button", { name: "Approve and change stock" });
  expect(confirm).toBeDisabled();
  expect(within(dialog).getByText(/Stock will change for 2 item/)).toBeInTheDocument();
  fireEvent.click(within(dialog).getByLabelText(/Set their stock to zero/));
  expect(within(dialog).getByText(/Stock will change for 3 item/)).toBeInTheDocument();
  fireEvent.change(within(dialog).getByRole("textbox"), { target: { value: "Yearly count" } });
  fireEvent.click(confirm);
  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/stock-audits/7/approve", { uncounted: "zero", reason: "Yearly count" }));
});

it("starts an audit for one brand", async () => {
  open("/store/physical-stock-audit");
  const start = await screen.findByRole("button", { name: "Start audit" });
  await waitFor(() => expect(start).toBeEnabled());
  fireEvent.click(start);
  fireEvent.mouseDown(within(await screen.findByRole("dialog")).getByRole("combobox", { name: "What will you count?" }));
  fireEvent.click(await screen.findByRole("option", { name: "One or more brands" }));
  expect(screen.getByRole("button", { name: "Start counting" })).toBeDisabled();
  fireEvent.mouseDown(screen.getByRole("combobox", { name: "Brands" }));
  fireEvent.click(await screen.findByRole("option", { name: "Ramraj" }));
  api.post.mockResolvedValueOnce({ data: { data: { id: 7 } } });
  fireEvent.click(screen.getByRole("button", { name: "Start counting" }));
  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/stock-audits", { scope_type: "brand", scope_ids: [5], blind: true, notes: null }));
});
