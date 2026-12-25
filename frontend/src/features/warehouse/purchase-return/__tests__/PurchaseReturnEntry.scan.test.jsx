import { afterEach, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import api from "@/shared/api/apiClient";
import { handleEnterKeyNavigation } from "@/shared/utils/enterToNextField";
import PurchaseReturnEntry from "../PurchaseReturnEntry";

const state = vi.hoisted(() => ({ auth: { user: { id: 1, store_id: 1 } } }));
vi.mock("react-redux", () => ({ useSelector: (selector) => selector(state) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ printHtml: vi.fn() }) }));
afterEach(() => vi.restoreAllMocks());

it("keeps the scan box ready for the next barcode inside the app layout", async () => {
  // jsdom lays nothing out, so the layout helper would see every field as hidden and do nothing.
  vi.spyOn(HTMLElement.prototype, "getClientRects").mockReturnValue([{ width: 10, height: 10 }]);
  api.get.mockResolvedValue({ data: { data: [] } });
  render(<MemoryRouter><main data-enter-scope="true" onKeyDownCapture={handleEnterKeyNavigation}><PurchaseReturnEntry /></main></MemoryRouter>);
  const scan = await screen.findByPlaceholderText("Scan or write barcode");
  scan.focus();
  fireEvent.change(scan, { target: { value: "LABEL-1" } });
  fireEvent.keyDown(scan, { key: "Enter" });
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/purchase-returns/stock-search", expect.objectContaining({ params: expect.objectContaining({ barcode: "LABEL-1" }) })));
  expect(scan).toHaveFocus();
  // Selected, so the next scan replaces it.
  expect([scan.selectionStart, scan.selectionEnd]).toEqual([0, "LABEL-1".length]);
});
