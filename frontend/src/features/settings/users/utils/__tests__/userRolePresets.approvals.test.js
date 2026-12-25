import { describe, expect, it } from "vitest";
import { getUserRolePresetPermissions, USER_ROLE_PRESET_OPTIONS } from "@/features/settings/users/utils/userRolePresets";

describe("approval authority in role presets", () => {
  it("offers Supervisor when creating a user", () => {
    expect(USER_ROLE_PRESET_OPTIONS.map((option) => option.value)).toContain("supervisor");
  });

  it("shows the Approvals page only to approver roles", () => {
    expect(getUserRolePresetPermissions("supervisor")["/sales/approvals"]).toMatchObject({ view: true, edit: true });
    expect(getUserRolePresetPermissions("supervisor")["/sales/pos-sales"]).toMatchObject({ view: true, add: true });
    expect(getUserRolePresetPermissions("manager")["/sales/approvals"]?.view).toBe(true);
    expect(getUserRolePresetPermissions("cashier")["/sales/approvals"]?.view).not.toBe(true);
  });

  it("ticks what the role can really do in the books and at a stock audit", () => {
    const manager = getUserRolePresetPermissions("manager");
    expect(manager["/finance/gstr-1"]?.view).toBe(true);
    expect(manager["/finance/gstr-3b"]?.view).toBe(true);
    expect(manager["/finance/opening-balance"]).toMatchObject({ view: true, add: true, edit: true });
    expect(getUserRolePresetPermissions("store_user")["/store/physical-stock-audit"]).toMatchObject({ view: true, add: true, edit: false, delete: false });
  });
});
