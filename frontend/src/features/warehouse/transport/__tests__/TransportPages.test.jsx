import { beforeEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import api from "@/shared/api/apiClient";
import TransportEntry from "../TransportEntry";
import TransportIssueSearch from "../TransportIssueSearch";
import TransportIssueEntry from "../TransportIssueEntry";
import TransportReceiptEntry from "../TransportReceiptEntry";
import { unsavedMessage } from "@/shared/layout/posFocus";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn(), defaults: {} } }));
vi.mock("react-redux", async (original) => ({ ...(await original()), useSelector: () => ({}), useDispatch: () => vi.fn() }));
vi.mock("@/shared/components/ExportBottomSheet", () => ({ default: () => null }));
vi.mock("@/shared/utils/tablePreferences", () => ({ fetchTablePreference: vi.fn().mockResolvedValue(null), saveTablePreference: vi.fn() }));
vi.mock("@/shared/hooks/useRowVirtualization", () => ({
  default: ({ count }) => ({ virtualItems: Array.from({ length: count }, (_, index) => ({ index, start: index * 33, end: (index + 1) * 33 })), totalSize: count * 33, scrollToOffset: () => {}, scrollToIndex: () => {} }),
}));

const answers = {
  "/transport-entries/issues": [{ id: 1, transport_entry_id: 7, issue_no: "ISSUE-ST1-1", issue_date: "2026-12-19", booking_office: "KPN", supplier: "Surat Mill", status: "issued" }],
  "/transport-entries/7": { id: 7, company_id: 1, lr_no: "LR-501", lr_date: "2026-12-18", attachments: [{ id: 3, file_name: "lr copy.pdf", file_type: "LR Copy" }] },
  "/companies": [{ id: 1, name: "Main Store" }],
};

beforeEach(() => {
  cleanup();
  api.get.mockReset();
  api.get.mockImplementation((url) => Promise.resolve({ data: { success: true, data: answers[url] ?? [] } }));
});

it("Transport Issue Search lists the saved issues", async () => {
  render(<MemoryRouter><TransportIssueSearch /></MemoryRouter>);
  expect(await screen.findByText("ISSUE-ST1-1", {}, { timeout: 20000 })).toBeTruthy();
  expect(screen.getByText("19/12/2026")).toBeTruthy();
  expect(screen.getByText("Not received yet")).toBeTruthy();
});

it("Edit in the Transport Entry list opens that entry with its files, and new files are all sent", async () => {
  api.post.mockResolvedValue({ data: { data: [{ id: 4, file_name: "a.pdf" }, { id: 5, file_name: "b.pdf" }] } });
  const { container } = render(<MemoryRouter initialEntries={["/warehouse/transport-entry?edit=7"]}><TransportEntry /></MemoryRouter>);
  expect(await screen.findByDisplayValue("LR-501", {}, { timeout: 20000 })).toBeTruthy();
  expect(screen.getByText("lr copy.pdf")).toBeTruthy();

  fireEvent.change(container.querySelector("#fileUpload"), { target: { files: [new File(["a"], "a.pdf"), new File(["b"], "b.pdf")] } });
  await waitFor(() => expect(screen.getByText("b.pdf")).toBeTruthy());
  const [url, body] = api.post.mock.calls[0];
  expect(url).toBe("/transport-entries/7/attachments");
  expect(body.getAll("files[]").map((file) => file.name)).toEqual(["a.pdf", "b.pdf"]);
});

it("Transport Entry counts typed work as not saved, not a page that was only opened or just saved", async () => {
  api.post.mockResolvedValue({ data: { data: { id: 9 } } });
  render(<MemoryRouter initialEntries={["/warehouse/transport-entry?id=7"]}><TransportEntry /></MemoryRouter>);
  const lrNo = await screen.findByDisplayValue("LR-501", {}, { timeout: 20000 });
  expect(unsavedMessage()).toBe("");
  fireEvent.change(lrNo, { target: { value: "LR-502" } });
  expect(unsavedMessage()).toContain("this transport entry");
  api.put.mockResolvedValue({ data: { data: { id: 7 } } });
  fireEvent.click(screen.getByRole("button", { name: "Save" }));
  await waitFor(() => expect(api.put).toHaveBeenCalled());
  await waitFor(() => expect(unsavedMessage()).toBe(""));
});

it.each([["Issue", TransportIssueEntry], ["Receipt", TransportReceiptEntry]])("Transport %s opened from the menu has a way to the Warehouse Dashboard", async (_name, Page) => {
  render(<MemoryRouter initialEntries={["/start"]}><Routes><Route path="/start" element={<Page />} /><Route path="/warehouse/dashboard" element={<p>Dashboard page</p>} /></Routes></MemoryRouter>);
  fireEvent.click(await screen.findByRole("button", { name: "Open Warehouse Dashboard" }, { timeout: 20000 }));
  expect(screen.getByText("Dashboard page")).toBeTruthy();
});
