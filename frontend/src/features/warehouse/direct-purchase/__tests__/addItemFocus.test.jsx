import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import api from "@/shared/api/apiClient";
import { handleEnterKeyNavigation } from "@/shared/utils/enterToNextField";
import DirectPurchaseEntry from "../DirectPurchaseEntry";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), defaults: {} } }));
vi.mock("@/shared/hooks/useStoreNameMap", () => ({ default: () => ({}), resolveStoreName: () => "" }));
vi.mock("@/shared/components/UploadImportButton", () => ({ default: () => null }));
vi.mock("react-redux", async (original) => {
  const nothing = {};
  return { ...(await original()), useSelector: () => nothing, useDispatch: () => vi.fn() };
});

beforeEach(() => {
  api.get.mockImplementation(async (url) => ({ data: { data: String(url).includes("/products") ? [{ id: 7, name: "BEDSHEET", selling_mode: "PIECE" }] : [] } }));
  // jsdom has no layout, and the Enter key only moves between boxes that can be seen.
  vi.spyOn(HTMLElement.prototype, "getClientRects").mockReturnValue([{}]);
  document.addEventListener("keydown", handleEnterKeyNavigation, true);
});
afterEach(() => {
  document.removeEventListener("keydown", handleEnterKeyNavigation, true);
  cleanup();
  vi.restoreAllMocks();
});

const pick = async (trigger, search, option) => {
  fireEvent.click(trigger);
  const box = await screen.findByPlaceholderText(search);
  fireEvent.click([...document.querySelectorAll("li")].find((row) => row.textContent === option));
  await waitFor(() => expect(box).not.toBeInTheDocument());
};

it.each(["the Enter key", "a click"])("after adding an item with %s the cursor is in the Product list, not in the table's search", async (how) => {
  const { container } = render(<MemoryRouter><div data-enter-scope="true"><DirectPurchaseEntry /></div></MemoryRouter>);
  expect(await screen.findByText("No items added yet.", {}, { timeout: 20000 })).toBeInTheDocument();
  await waitFor(() => expect(api.get.mock.calls.some(([url]) => String(url).includes("/products"))).toBe(true));
  await pick(screen.getByRole("button", { name: "Product..." }), "Search product...", "BEDSHEET");
  await pick(screen.getByRole("button", { name: /^(Jump|Size\.\.\.)$/ }), "Search size...", "Size...");
  fireEvent.change(container.querySelector('[name="qty"]'), { target: { name: "qty", value: "16" } });
  fireEvent.change(container.querySelector('[name="cost"]'), { target: { name: "cost", value: "215" } });
  // Let the cursor moves of the picks above finish, and close the list the last one opened.
  await new Promise((done) => setTimeout(done, 120));
  fireEvent.mouseDown(document.body);

  const add = screen.getByTitle("Add Item");
  add.focus();
  if (how === "a click") fireEvent.click(add);
  else fireEvent.keyDown(add, { key: "Enter" });

  await waitFor(() => expect(screen.queryByText("No items added yet.")).not.toBeInTheDocument());
  await waitFor(() => expect(document.activeElement).toBe(screen.getByPlaceholderText("Search product...")));
  expect(document.activeElement).not.toBe(screen.getByPlaceholderText("Search product"));
  expect(screen.getByRole("button", { name: "Product..." })).toBeInTheDocument();
}, 60000);
