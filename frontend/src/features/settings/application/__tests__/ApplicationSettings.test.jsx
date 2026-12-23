import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import process from "node:process";
import { fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { beforeEach, expect, it, vi } from "vitest";
import LoyaltyManagement from "@/features/crm/LoyaltyManagement";
import ApplicationSettings from "@/features/settings/application/ApplicationSettings";
import { USED_KEYS, settingRows } from "@/features/settings/application/utils/catalogue";
import api from "@/shared/api/apiClient";
import { isRegisteredProtectedPath } from "@/app/routes";

const user = { id: 1, store_id: 2, role: "admin" };
vi.mock("react-redux", () => ({ useSelector: (selector) => selector({ auth: { user } }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn() } }));

const values = {
  sales: { saleSaveAs: "unsettled", creditNoteExpiryDays: 45, documentDesign: false }, warehouse: {}, invoice: { selling_percent: 40, mrp_percent: 35 },
  audit: { approve_role: "manager", reason_required: true, blind: true, uncounted: "keep" },
  loyalty: { enabled: true, spend_per_point: 100, redeem_value: 1, min_points: 100, max_percent: 50, expiry_months: 12, otp_required: true, tiers: [{ name: "Gold", min_spend: 5000, multiplier: 2 }] },
  crm: { groups: { new_days: 30, attention_days: 60, risk_days: 90, lost_days: 180, loyal_bills: 5, champion_bills: 10, champion_spend: 0 } },
  attendance: { shift_start: "09:30", late_cutoff: "10:00", default_working_hour_id: null, default_working_hour: null, lat: 11.1, lng: 77.3, radius_m: 100, selfie_required: false },
  payroll: { "pf.enabled": true, "pf.employee_pct": 12, "pf.employer_pct": 12, "pf.cap_wages": true, "pf.wage_ceiling": 15000, "esi.enabled": true, "esi.employee_pct": 0.75, "esi.employer_pct": 3.25, "esi.gross_limit": 21000,
    pt_state: "Tamil Nadu", "ot.multiplier": 1, "ot.hours_per_day": 8, "ot.requires_approval": true, "batta.per_day": 0, "exit.notice_days": 30, "gratuity.enabled": true, "gratuity.min_years": 5, "gratuity.days": 15, "gratuity.divisor": 26, "gratuity.cap": 2000000 },
  messaging: { sms: true, whatsapp: false, email: false },
  backup: { schedule_enabled: true, schedule_frequency: "weekly", schedule_time: "14:05", schedule_day_of_week: 5, encrypted: true },
};
const at = "2026-12-23T06:00:00+00:00";
const changes = {
  "sales.saleSaveAs": { by: "Meena", at, first: false }, // changed for real
  "sales.billNumberReset": { by: "Meena", at, first: true }, // first save, still the standard value
  "sales.creditNoteExpiryDays": { by: "Ravi", at, first: true }, // first save, with a different value
};
const valueOf = (label) => settingRows({ values, changes }).find((row) => row.label === label);
const open = (path = "/settings/application-settings") => render(<MemoryRouter initialEntries={[path]}><ApplicationSettings /></MemoryRouter>);

beforeEach(() => {
  vi.clearAllMocks();
  user.role = "admin";
  api.get.mockResolvedValue({ data: { data: { values, changes } } });
});

it("lists the same settings as the server, and links only to pages that exist", () => {
  const php = readFileSync(resolve(process.cwd(), "../backend/app/Services/Settings/ApplicationSettings.php"), "utf8");
  const block = php.slice(php.indexOf("KEYS = ["), php.indexOf("STORE_COLUMNS"));
  const server = [...block.matchAll(/'(\w+)' => \[([^\]]*)\]/g)].flatMap(([, area, keys]) => [...keys.matchAll(/'([\w.]+)'/g)].map(([, key]) => `${area}.${key}`));
  expect(server.length).toBeGreaterThan(60);
  expect([...new Set(USED_KEYS)].sort()).toEqual([...server, "messaging.sms", "messaging.whatsapp", "messaging.email"].sort());
  const rows = settingRows({ values, changes });
  expect(rows.filter((row) => !isRegisteredProtectedPath(row.path.split("?")[0]))).toEqual([]);
  expect(new Set(rows.map((row) => row.id)).size).toBe(rows.length);
  expect(rows.filter((row) => !row.value || /undefined|NaN|null|\[object/.test(row.value))).toEqual([]);
});

it("reads values the way the settings pages show them", () => {
  expect(valueOf("Sale save as").value).toBe("Unsettled");
  expect(valueOf("Payment dialogue").value).toBe("No page"); // unsettled bills are not paid at the counter
  expect(valueOf("Credit note validity").value).toBe("45 days");
  expect(valueOf("Phone check-in location").value).toBe("Within 100 m of the store");
  expect(valueOf("Loyalty tiers").value).toBe("Gold: from ₹5,000, 2x points");
  expect(valueOf("Automatic backup").value).toBe("Weekly on Friday at 2:05 PM");
  expect(valueOf("Automatic backups kept").value).toBe("The latest 4");
  expect(valueOf("Allow sales when the item is out of stock").value).toBe("Off");
});

it("shows who changed a setting, but not a first save that kept the standard value", () => {
  expect(valueOf("Sale save as").change.by).toBe("Meena");
  expect(valueOf("Credit note validity").change.by).toBe("Ravi");
  expect(valueOf("Sales number reset").change).toBeNull();
});

it("shows one module per tab and searches through all of them", async () => {
  open("/settings/application-settings?tab=crm");
  expect(await screen.findByText("Loyalty tiers")).toBeInTheDocument();
  expect(screen.queryByText("Sale save as")).not.toBeInTheDocument();
  fireEvent.change(screen.getByLabelText("Search settings"), { target: { value: "save SALE" } });
  const row = screen.getByText("Sale save as").closest("[role=listitem]");
  expect(within(row).getByText("Unsettled")).toBeInTheDocument();
  expect(within(row).getByText(/Changed by Meena/)).toBeInTheDocument();
  expect(within(row).getByRole("link", { name: "Change Sale save as" })).toHaveAttribute("href", "/sales/customisation");
  fireEvent.change(screen.getByLabelText("Search settings"), { target: { value: "zebra" } });
  expect(screen.getByText(/No setting matches "zebra"/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Clear search" }));
  expect(screen.getByText("Loyalty tiers")).toBeInTheDocument();
});

it("opens the Loyalty page at the tab where the setting is", async () => {
  api.get.mockResolvedValue({ data: { data: values.loyalty } });
  render(<MemoryRouter initialEntries={["/crm/loyalty-management?tab=settings"]}><LoyaltyManagement /></MemoryRouter>);
  expect(await screen.findByLabelText("Minimum points to redeem")).toHaveValue(100);
});

it("leaves out the link to a page the person cannot open", async () => {
  user.role = "user";
  user.page_permissions = { "/settings/application-settings": { view: true }, "/sales/customisation": { view: true } };
  open();
  await screen.findByText("Sale save as");
  expect(screen.getByRole("link", { name: "Change Sale save as" })).toBeInTheDocument();
  expect(screen.queryByRole("link", { name: "Change SMS" })).not.toBeInTheDocument();
  delete user.page_permissions;
});

it("shows the server's reason when the settings cannot be loaded", async () => {
  api.get.mockRejectedValue({ response: { data: { message: "Select a store at the top to see its settings." } } });
  open();
  expect(await screen.findByText("Select a store at the top to see its settings.")).toBeInTheDocument();
});
