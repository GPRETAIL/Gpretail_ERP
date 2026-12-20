import { useEffect, useState } from "react";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it } from "vitest";
import PermissionMatrix from "../PermissionMatrix";
import { setSectionAction } from "@/features/settings/users/utils/permissionMatrixActions";
import { getPermissionCatalog } from "@/features/auth/utils/pagePermissionCatalog";

afterEach(cleanup);

const latest = { current: {} };
function Harness({ disabled = false }) {
  const [permissions, setPermissions] = useState({});
  useEffect(() => { latest.current = permissions; });
  return <PermissionMatrix permissions={permissions} disabled={disabled} onToggleAction={() => {}}
    onToggleSectionAction={(section, action, checked) => setPermissions((prev) => setSectionAction(prev, section.pages.map((p) => p.path), action, checked))} />;
}

it("ticks and clears one action on every page from its column header", () => {
  render(<Harness />);
  const pages = getPermissionCatalog().flatMap((section) => section.pages);
  const viewAll = screen.getByRole("checkbox", { name: "view on all pages" });
  fireEvent.click(viewAll);
  expect(pages.every((page) => latest.current[page.path]?.view)).toBe(true);
  expect(pages.some((page) => latest.current[page.path]?.add)).toBe(false);
  expect(viewAll).toBeChecked();
  fireEvent.click(viewAll);
  expect(Object.keys(latest.current)).toHaveLength(0);
});

it("is locked while an access group decides the pages", () => {
  render(<Harness disabled />);
  expect(screen.getByRole("checkbox", { name: "delete on all pages" })).toBeDisabled();
});
