import { beforeEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import api from "@/shared/api/apiClient";
import Supplier from "@/features/masters/Supplier";
import VoucherEntry from "@/features/finance/accounting/VoucherEntry";
import DirectPurchaseEntry from "@/features/warehouse/direct-purchase/DirectPurchaseEntry";
import InventoryEntry from "@/features/warehouse/inventory/InventoryEntry";
import { unsavedMessage } from "../posFocus";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), defaults: {} } }));
vi.mock("@/shared/hooks/useStoreNameMap", () => ({ default: () => ({}), resolveStoreName: () => "" }));
vi.mock("@/shared/components/UploadImportButton", () => ({ default: () => null }));
vi.mock("react-redux", async (original) => {
  const nothing = {};
  return { ...(await original()), useSelector: () => nothing, useDispatch: () => vi.fn() };
});

beforeEach(() => {
  cleanup();
  vi.clearAllMocks();
  api.get.mockResolvedValue({ data: { data: [] } });
  api.post.mockResolvedValue({ data: { data: { id: 1 } } });
});
const show = (page) => render(<MemoryRouter>{page}</MemoryRouter>);

it("Supplier: only typed work counts, and saving clears it", async () => {
  show(<Supplier initialCreate />);
  await waitFor(() => expect(api.get).toHaveBeenCalled());
  expect(unsavedMessage()).toBe("");
  fireEvent.change(document.querySelector('[name="name"]'), { target: { name: "name", value: "Mills" } });
  expect(unsavedMessage()).toContain("this supplier");
  fireEvent.click(screen.getByRole("button", { name: "Save" }));
  await waitFor(() => expect(api.post).toHaveBeenCalled());
  await waitFor(() => expect(unsavedMessage()).toBe(""));
});

it("Voucher Entry: only typed work counts", async () => {
  show(<VoucherEntry />);
  await waitFor(() => expect(api.get).toHaveBeenCalled());
  expect(unsavedMessage()).toBe("");
  fireEvent.change(screen.getAllByLabelText("Debit")[0], { target: { value: "500" } });
  expect(unsavedMessage()).toContain("this voucher");
});

it.each([["Direct Purchase", DirectPurchaseEntry, "this direct purchase"], ["Inventory Entry", InventoryEntry, "this inventory entry"]])("%s: only typed work counts", async (_name, Page, what) => {
  const { container } = show(<Page />);
  await waitFor(() => expect(container.querySelector("input[type='number'], input[name='qty']")).toBeTruthy(), { timeout: 20000 });
  expect(unsavedMessage()).toBe("");
  const boxes = [...container.querySelectorAll("input:not([type='checkbox']):not([type='date']):not([type='file']):not([disabled]):not([readonly])")];
  boxes.forEach((box) => fireEvent.change(box, { target: { value: "12" } }));
  expect(unsavedMessage()).toContain(what);
});
