import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { beforeEach, expect, it, vi } from "vitest";
import CrmAnalyser from "@/features/crm/CrmAnalyser";
import api from "@/shared/api/apiClient";
import { TransferActivityProvider } from "@/features/store/context/TransferActivityContext";

vi.mock("react-redux", () => ({ useSelector: (selector) => selector({ auth: { user: { id: 3, store_id: 2, role: "manager" } } }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn(), warn: vi.fn() } }));
vi.mock("@/shared/utils/tablePreferences", () => ({ fetchTablePreference: vi.fn().mockResolvedValue(null), saveTablePreference: vi.fn() }));

const rules = { new_days: 30, attention_days: 60, risk_days: 90, lost_days: 180, loyal_bills: 5, champion_bills: 10, champion_spend: 0 };
const labels = { new: "New", champions: "Champions", loyal: "Loyal", active: "Active", attention: "Needs attention", at_risk: "At risk", lost: "Lost", one_bill: "One bill only" };
const groups = Object.fromEntries(Object.entries(labels).map(([key, label]) => [key, { label, count: key === "lost" ? 4 : 1, pct: 9.1, spent: 1200 }]));
const customer = { id: 9, name: "Lakshmi", phone: "9876500000", group: "Lost", last_visit: "2026-05-04", days_since: 233, first_visit: "2025-01-02", bills: 3, spent: 4500, average_bill: 1500, usual_gap: 243, points: 20 };
let summary;

const open = (path = "/crm/analyser") => render(<MemoryRouter initialEntries={[path]}><TransferActivityProvider><Routes>
  <Route path="/crm/analyser" element={<CrmAnalyser />} /><Route path="/crm/customer/:id/profile" element={<p>Profile page</p>} />
</Routes></TransferActivityProvider></MemoryRouter>);
const listCalls = () => api.get.mock.calls.filter(([url]) => url === "/crm/analyser/customers").map(([, options]) => options.params);

beforeEach(() => {
  vi.clearAllMocks();
  summary = { rules, defaults: rules, groups, customers: 11, without_bills: 2, can_edit: true };
  api.get.mockImplementation(async (url) => ({ data: { data: url === "/crm/analyser" ? summary : url === "/crm/analyser/customers" ? [customer]
    : url === "/crm/analyser/returning" ? [{ month: "2026-11", customers: 4, returned: [1] }, { month: "2026-12", customers: 0, returned: [] }]
      : url === "/crm/analyser/celebrations" ? [{ customer_id: 9, name: "Lakshmi", phone: "9876500000", event: "Birthday", date: "2026-12-30", points: 20 }] : [] } }));
  api.put.mockResolvedValue({ data: { message: "Group rules saved." } });
});

it("shows each group with its rule, and a click lists only that group", async () => {
  open();
  expect(await screen.findByText("No bill for 180 days or more")).toBeInTheDocument();
  expect(screen.getByText("Last bill 60 to 89 days ago")).toBeInTheDocument();
  expect(screen.getByText(/2 more customers have no POS bill yet/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: /^Lost/ }));
  await waitFor(() => expect(listCalls().at(-1)).toMatchObject({ group: "lost" }));
  fireEvent.click((await screen.findAllByRole("button", { name: "Profile" }))[0]);
  expect(await screen.findByText("Profile page")).toBeInTheDocument();
});

it("lets a manager change the rules and shows the server's reason when they do not fit", async () => {
  open();
  fireEvent.click(await screen.findByRole("button", { name: "Rules" }));
  fireEvent.change(screen.getByLabelText("Lost: days without a bill"), { target: { value: "80" } });
  api.put.mockRejectedValueOnce({ response: { data: { errors: { lost_days: ["Lost must be more days than At risk."] } } } });
  fireEvent.click(screen.getByRole("button", { name: "Save rules" }));
  expect(await screen.findByText("Lost must be more days than At risk.")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Use standard rules" }));
  fireEvent.click(screen.getByRole("button", { name: "Save rules" }));
  await waitFor(() => expect(screen.queryByText("Group rules for this store")).not.toBeInTheDocument());
  expect(api.put).toHaveBeenLastCalledWith("/crm/analyser/rules", rules);
});

it("hides the rules button from people who cannot change them", async () => {
  summary = { ...summary, can_edit: false };
  open();
  await screen.findByText("No bill for 180 days or more");
  expect(screen.queryByRole("button", { name: "Rules" })).not.toBeInTheDocument();
});

it("shows returning customers with their share, and the lists to act on", async () => {
  open("/crm/analyser?tab=returning");
  expect(await screen.findByText("1 (25%)")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("tab", { name: "Birthdays and anniversaries" }));
  expect(await screen.findByText("30-12-2026")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("tab", { name: "Not seen lately" }));
  await waitFor(() => expect(listCalls().at(-1)).toMatchObject({ inactive_days: "90" }));
});
