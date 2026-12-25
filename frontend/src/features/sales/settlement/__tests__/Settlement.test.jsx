import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router-dom";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock("react-redux", () => ({ useSelector: (selector) => selector({ auth: { user: { id: 1, name: "Asha", store_id: 1, company_id: 1 } } }) }));
vi.mock("@/shared/utils/tablePreferences", () => ({ fetchTablePreference: vi.fn().mockResolvedValue(null), saveTablePreference: vi.fn() }));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ printHtml: vi.fn() }) }));
import Settlement from "@/features/sales/settlement/Settlement";
import { TransferActivityProvider } from "@/features/store/context/TransferActivityContext";

beforeEach(() => {
  mocks.get.mockImplementation(async (url) => ({ data: { success: true, data:
    url === "/settlements/unpaid-bills" ? [{ id: 3, bill_no: "261225-0003", status: "UNSETTLED", amount: 100, remaining_amount: 100, customer_name: "Meena" }] : [] } }));
});
afterEach(cleanup);

it("offers no upload and no delete of bills: neither has anything behind it", async () => {
  render(<MemoryRouter><TransferActivityProvider><Settlement /></TransferActivityProvider></MemoryRouter>);
  expect(screen.queryByRole("button", { name: /upload/i })).toBeNull();

  fireEvent.click(await screen.findByRole("button", { name: /search/i }));
  expect(await screen.findByText("261225-0003")).toBeInTheDocument();
  expect(screen.queryAllByRole("checkbox")).toHaveLength(0);
  expect(screen.queryByText("Order Number")).toBeNull();
});
