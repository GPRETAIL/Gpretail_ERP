import { cleanup, fireEvent, render, renderHook, screen, act } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { afterEach, beforeEach, expect, it, vi } from "vitest";

vi.mock("react-redux", () => ({ useSelector: (selector) => selector({ auth: { user: { name: "Kavya", store_id: 1, company_name: "Coffee 1", counter_name: "Till 2" } } }) }));
vi.mock("react-toastify", () => ({ toast: { error: vi.fn(), info: vi.fn() } }));
vi.mock("@/shared/hooks/useStoreNameMap", () => ({ default: () => ({}), resolveStoreName: () => "Coffee 1" }));
import PosFocusBar from "@/shared/layout/PosFocusBar";
import { POS_FOCUS_PATHS, usePosFocusPreference, useReportUnsavedBill } from "@/shared/layout/posFocus";

beforeEach(() => localStorage.clear());
afterEach(cleanup);

it("covers the three billing screens, and no other page", () => {
  expect(POS_FOCUS_PATHS).toEqual(["/sales/pos-sales", "/sales/touch-sales", "/sales/pos-old"]);
});

it("shows where the cashier is, and leaves for the dashboard", () => {
  render(
    <MemoryRouter initialEntries={["/sales/pos-sales"]}>
      <Routes>
        <Route path="/sales/pos-sales" element={<PosFocusBar pathname="/sales/pos-sales" onShowMenu={vi.fn()} />} />
        <Route path="/dashboard" element={<div>Dashboard page</div>} />
      </Routes>
    </MemoryRouter>,
  );
  expect(screen.getByRole("heading", { name: "POS Sale" })).toBeInTheDocument();
  expect(screen.getByText(/Coffee 1\s+·\s+Counter Till 2\s+·\s+Kavya/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Exit" }));
  expect(screen.getByText("Dashboard page")).toBeInTheDocument();
});

it("puts Exit after the screen controls, at the right end of the bar", () => {
  render(<MemoryRouter><PosFocusBar pathname="/sales/pos-sales" onShowMenu={vi.fn()} /></MemoryRouter>);
  const names = screen.getAllByRole("button").map((button) => button.textContent);
  expect(names).toEqual(["Full screen", "Show menu", "Exit"]);
});

it("asks before leaving a bill with items, and stays when asked to", () => {
  function Billing() {
    useReportUnsavedBill([{ id: 1 }, { id: 2 }]);
    return <PosFocusBar pathname="/sales/pos-sales" onShowMenu={vi.fn()} />;
  }
  render(
    <MemoryRouter initialEntries={["/sales/pos-sales"]}>
      <Routes>
        <Route path="/sales/pos-sales" element={<Billing />} />
        <Route path="/dashboard" element={<div>Dashboard page</div>} />
      </Routes>
    </MemoryRouter>,
  );
  fireEvent.click(screen.getByRole("button", { name: "Exit" }));
  expect(screen.getByText(/This bill has 2 items that are not saved/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Stay" }));
  expect(screen.queryByText("Dashboard page")).not.toBeInTheDocument();
  // The closing dialog keeps the bar aria-hidden until its exit transition ends.
  fireEvent.click(screen.getByRole("button", { name: "Exit", hidden: true }));
  fireEvent.click(screen.getByRole("button", { name: "Leave and discard" }));
  expect(screen.getByText("Dashboard page")).toBeInTheDocument();
});

it("does not repeat the store when the cashier account carries the store's name", async () => {
  vi.resetModules();
  vi.doMock("react-redux", () => ({ useSelector: (selector) => selector({ auth: { user: { name: "Big Bazar", store_id: 1, company_name: "Big Bazar" } } }) }));
  const { default: Bar } = await import("@/shared/layout/PosFocusBar");
  render(<MemoryRouter><Bar pathname="/sales/pos-sales" onShowMenu={vi.fn()} /></MemoryRouter>);
  expect(screen.getByTitle("Big Bazar")).toHaveTextContent(/^Big Bazar$/);
  vi.doUnmock("react-redux");
});

it("Show menu hands control back to the layout", () => {
  const onShowMenu = vi.fn();
  render(<MemoryRouter><PosFocusBar pathname="/sales/pos-old" onShowMenu={onShowMenu} /></MemoryRouter>);
  expect(screen.getByRole("heading", { name: "POS Old" })).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Show menu" }));
  expect(onShowMenu).toHaveBeenCalled();
});

it("remembers the choice to keep the menus, and is on until then", () => {
  const first = renderHook(() => usePosFocusPreference());
  expect(first.result.current[0]).toBe(true);
  act(() => first.result.current[1](false));
  expect(first.result.current[0]).toBe(false);
  expect(renderHook(() => usePosFocusPreference()).result.current[0]).toBe(false);
  act(() => first.result.current[1](true));
  expect(renderHook(() => usePosFocusPreference()).result.current[0]).toBe(true);
});
