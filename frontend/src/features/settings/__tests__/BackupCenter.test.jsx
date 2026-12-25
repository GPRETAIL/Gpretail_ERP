import { beforeEach, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import BackupCenter from "@/features/settings/BackupCenter";
const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get, post } }));
vi.mock("react-redux", () => ({ useSelector: select => select({ auth: { user: { id: 1, role: "admin", can_switch_stores: true } } }) }));
vi.mock("@/shared/api/runtimeRouting", () => ({ getRuntimeRoutingSnapshot: () => ({ currentTarget: "local" }) }));
vi.mock("@/shared/components/FilterableDataTable", () => ({ default: () => <div /> }));
vi.mock("@/shared/utils/tablePreferences", () => ({ fetchTablePreference: vi.fn().mockResolvedValue(null), saveTablePreference: vi.fn() }));
beforeEach(() => {
  sessionStorage.clear(); sessionStorage.setItem("activeStoreId", "2"); vi.clearAllMocks();
  get.mockResolvedValue({ data: { data: { companies: [{ id: 2, name: "Coffee" }, { id: 3, name: "Second" }], moduleOptions: [], setting: {}, stats: {}, backups: [], restores: [] } } });
});

it("lets an authorized tenant admin select backup scope without changing workspace store or node", async () => {
  render(<BackupCenter />);
  await screen.findByText("Backup Scope");
  expect(get).toHaveBeenCalledWith("/backups/overview", expect.objectContaining({ storeScopeId: "2", __backupTarget: "local" }));
  const selected = screen.getAllByRole("combobox").find(element => element.textContent.includes("Coffee"));
  expect(selected).toBeDefined();
  fireEvent.mouseDown(selected);
  fireEvent.click(await screen.findByRole("option", { name: "Second" }));
  await waitFor(() => expect(get).toHaveBeenCalledWith("/backups/overview", expect.objectContaining({ storeScopeId: "3", params: { companyId: "3" }, __backupTarget: "local" })));
  expect(sessionStorage.getItem("activeStoreId")).toBe("2");
});

const question = { response: { status: 409, data: { code: "NEWER_RECORDS", message: "This backup was taken on 25 Dec 2026. Saved since then: POS bills (12)." } } };

it("asks before a restore when bills were saved after the backup, and restores only on yes", async () => {
  const overview = await get().then(res => res.data.data);
  get.mockResolvedValue({ data: { data: { ...overview, backups: [{ id: 7, file_name: "shop.zip", backup_type: "full", company_id: 2 }] } } });
  post.mockRejectedValue(question);
  render(<BackupCenter />);
  await screen.findByText("Backup Scope");
  const picker = screen.getByText("Selected Backup").parentElement.querySelector("[role=combobox]");
  fireEvent.mouseDown(picker);
  fireEvent.click(await screen.findByRole("option", { name: "#7 shop.zip" }));
  fireEvent.click(screen.getByRole("button", { name: "Run Restore" }));
  expect(await screen.findByText(/POS bills \(12\)/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
  await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
  expect(post).toHaveBeenCalledTimes(1);
  expect(post.mock.calls[0][1].confirmNewer).toBeUndefined();

  fireEvent.click(screen.getByRole("button", { name: "Run Restore" }));
  await screen.findByText(/POS bills \(12\)/);
  post.mockResolvedValue({ data: { message: "Restore completed", data: { status: "success", summary: {} } } });
  fireEvent.click(screen.getByRole("button", { name: "Restore anyway" }));
  await waitFor(() => expect(post).toHaveBeenCalledTimes(3));
  expect(post).toHaveBeenLastCalledWith("/backups/7/restore", expect.objectContaining({ backupId: 7, confirmNewer: true }), expect.anything());
});

it("asks the same before importing a file, and sends the file again on yes", async () => {
  post.mockRejectedValueOnce(question).mockResolvedValueOnce({ data: { message: "Backup imported" } });
  const { container } = render(<BackupCenter />);
  await screen.findByText("Backup Scope");
  fireEvent.change(container.querySelector("input[type=file]"), { target: { files: [new File(["zip"], "shop.zip")] } });
  fireEvent.click(screen.getByRole("button", { name: "Import Backup" }));
  fireEvent.click(await screen.findByRole("button", { name: "Restore anyway" }));
  await waitFor(() => expect(post).toHaveBeenCalledTimes(2));
  expect(post.mock.calls[0][1].get("confirmNewer")).toBeNull();
  expect(post.mock.calls[1][1].get("confirmNewer")).toBe("1");
  expect(post.mock.calls[1][1].get("backupFile").name).toBe("shop.zip");
});

it("says when the nightly copy was made and that it is on this server only", async () => {
  const overview = await get().then(res => res.data.data);
  get.mockResolvedValue({ data: { data: { ...overview, nightlyCopy: { enabled: true, copied_at: "2026-12-25T19:40:00Z", size_label: "4.2 MB", offsite: false } } } });
  render(<BackupCenter />);
  expect(await screen.findByText(/copies the whole database every night.*4\.2 MB.*on this server only/)).toBeInTheDocument();
});
