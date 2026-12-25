import { configureStore } from "@reduxjs/toolkit";
import { Provider } from "react-redux";
import { beforeEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import api from "@/shared/api/apiClient";
import authReducer from "@/features/auth/authSlice";
import Employee from "@/features/hr/Employee";
import HrConfiguration from "@/features/hr/HrConfiguration";
import Agent from "@/features/masters/Agent";
import Brand from "@/features/masters/Brand";
import Configuration from "@/features/masters/Configuration";
import Item from "@/features/masters/Item";
import ProductAttributes from "@/features/masters/ProductAttributes";
import Supplier from "@/features/masters/Supplier";
import Tax from "@/features/masters/Tax";
import Transport from "@/features/masters/Transport";
import UserAccess from "@/features/settings/users/UserAccess";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), delete: vi.fn() } }));
vi.mock("@/shared/hooks/useStoreNameMap", () => ({ default: () => ({}) }));
vi.mock("@/shared/components/SearchableSelect", () => ({ default: ({ label, name, value, options, onChange }) => <label>{label}<select name={name} value={value} onChange={onChange}><option value="" />{options.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}</select></label> }));
vi.mock("@/shared/components/UploadImportButton", () => ({ default: () => null }));
vi.mock("@/shared/components/ExportBottomSheet", () => ({ default: () => null }));
vi.mock("@/shared/utils/tablePreferences", () => ({ fetchTablePreference: vi.fn().mockResolvedValue(null), saveTablePreference: vi.fn() }));
vi.mock("@/shared/hooks/useRowVirtualization", () => ({
  default: ({ count }) => ({ virtualItems: Array.from({ length: count }, (_, index) => ({ index, start: index * 33, end: (index + 1) * 33 })), totalSize: count * 33, scrollToOffset: () => {}, scrollToIndex: () => {} }),
}));

const RECORDS = ["Old Stock", "New Arrival", "Old Season", "Regular"].map((name, index) => ({
  id: index + 1, code: `R${index + 1}`, tax_code: `R${index + 1}`, employee_code: `R${index + 1}`, name, selling_name: name,
  is_active: index !== 3, active: index !== 3, is_sales: index !== 3, login_status: index === 3 ? "logged_out" : "logged_in", is_disabled: index === 3, is_sales_tax: true,
}));
const signedIn = configureStore({
  reducer: { auth: authReducer },
  preloadedState: { auth: { token: "test-token", user: { id: 10, role: "super_admin", name: "Owner" }, loading: false, error: null, isAuthenticated: true } },
});
let records;
const allReads = () => api.get.mock.calls.filter(([, config]) => config?.params?.all).length;

/** The list at `path` holds `records`, and its page on screen only the first of them. */
const openList = async (path, Page, [label, type] = []) => {
  api.get.mockImplementation((url, { params = {} } = {}) => Promise.resolve({ data: url !== path ? { data: [] }
    : params.all ? { success: true, data: records, next_before_id: null }
      : { success: true, data: records.slice(0, 1), pagination: { mode: "offset", total: records.length, total_pages: records.length } } }));
  render(<Provider store={signedIn}><MemoryRouter><Page /></MemoryRouter></Provider>);
  if (type) fireEvent.change(screen.getByLabelText(label), { target: { value: type } });
  await screen.findByText("Old Stock", {}, { timeout: 20000 });
};
const filter = (label, operator, value) => {
  fireEvent.click(screen.getByTitle(`Filter ${label}`));
  fireEvent.change(screen.getByDisplayValue("Contain"), { target: { value: operator } });
  fireEvent.change(screen.getByPlaceholderText("Enter filter value"), { target: { value } });
};
const expectShown = (...names) => waitFor(
  () => expect(RECORDS.map((row) => row.name).filter((name) => screen.queryAllByText(name).length)).toEqual(names),
  { timeout: 20000 }
);

beforeEach(() => {
  cleanup();
  records = RECORDS;
  api.get.mockReset();
});

it.each([
  ["/employees", Employee], ["/agents", Agent], ["/brands", Brand], ["/suppliers", Supplier], ["/taxes", Tax, { yes: ["Is Disabled", "no"] }], ["/transports", Transport],
  ["/items", Item, { name: "Selling Name" }],
  ["/user-access", UserAccess, { name: "User Name", yes: ["Logged", "logged in"] }],
  ["/configurations/city", Configuration, { type: ["Configuration Type", "CITY"] }],
  ["/attributes/style", ProductAttributes, { type: ["Product Type", "STYLE"] }],
  ["/size-groups", ProductAttributes, { type: ["Product Type", "SIZEGROUP"] }],
  ["/hr-sections", HrConfiguration, { type: ["HR Type", "section"], yes: ["Is Sales", "yes"] }],
])("%s filters every record, not only the page on screen, by what the column shows", async (path, Page, { type, name = "Name", yes: [column, value] = ["Active", "yes"] } = {}) => {
  await openList(path, Page, type);
  filter(name, "not_contains", "old");
  await expectShown("New Arrival", "Regular");

  filter(column, "equal", value);
  await expectShown("New Arrival");
  // Some endpoints answer a request that asks for `paginate` with one page, whatever else it asks for.
  expect(api.get.mock.calls.filter(([, config]) => config?.params?.all).every(([, config]) => !config.params.paginate)).toBe(true);
});

it("reads every record again when the list was, and not when a row is ticked", async () => {
  await openList("/agents", Agent);
  filter("Name", "contains", "old");
  await expectShown("Old Stock", "Old Season");
  // The page asks for its own list a moment after a filter is typed.
  await waitFor(() => expect(api.get.mock.calls.some(([url, config]) => url === "/agents" && config?.params?.column_filters)).toBe(true), { timeout: 20000 });
  await expectShown("Old Stock", "Old Season");

  const before = allReads();
  fireEvent.click(within(screen.getByText("Old Season").closest("tr")).getByLabelText("Select row"));
  expect(await screen.findByText("1 row selected", {}, { timeout: 20000 })).toBeTruthy();
  expect(allReads()).toBe(before);

  records = RECORDS.slice(0, 2);
  fireEvent.click(screen.getAllByText("Search", { selector: "button" }).at(-1));
  await expectShown("Old Stock");
});
