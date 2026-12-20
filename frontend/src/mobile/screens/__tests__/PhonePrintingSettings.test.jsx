import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import SettingsScreen from "../SettingsScreen";
import { getPhonePrintPrefs } from "@/mobile/utils/phonePrintPrefs";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(async () => ({ data: { data: [] } })), post: vi.fn() } }));

beforeEach(() => localStorage.clear());
afterEach(cleanup);

const renderSettings = () => render(
  <SettingsScreen onLogout={vi.fn()} authUser={{ role: "admin" }} appLock={{}} biometrics={{}} displayPrefs={{}} onNavigate={vi.fn()} />,
);

it("defaults the phone to its own print dialog and the store's receipt width", () => {
  expect(getPhonePrintPrefs()).toEqual({ width: "", method: "browser" });
  localStorage.setItem("vx_paper_width", "3-inch"); // A value the old screen saved, which no printer used.
  expect(getPhonePrintPrefs().width).toBe("");
});

it("saves this phone's receipt width and printer choice", () => {
  renderSettings();
  fireEvent.click(screen.getByText("Printing"));
  expect(screen.getByRole("button", { name: "Store setting" })).toHaveAttribute("aria-pressed", "true");
  fireEvent.click(screen.getByRole("button", { name: '2.5"' }));
  fireEvent.click(screen.getByRole("button", { name: /Vynerix print agent/ }));
  fireEvent.click(screen.getByRole("button", { name: "Save" }));
  expect(getPhonePrintPrefs()).toEqual({ width: "2.5", method: "direct" });
});
