import { act, cleanup, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import PwaInstallPrompt from "@/shared/layout/PwaInstallPrompt";

const EDGE = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/159.0.0.0 Safari/537.36 Edg/159.0.0.0";
const openWith = (userAgent) => {
  vi.stubGlobal("navigator", { userAgent, maxTouchPoints: 0 });
  render(<PwaInstallPrompt />);
  // What "Install Desktop App" in the user menu sends.
  act(() => { window.dispatchEvent(new CustomEvent("pwa-show-install-prompt")); });
};

beforeEach(() => {
  localStorage.clear();
  vi.stubGlobal("matchMedia", () => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
});
afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

it("offers the web app in a browser", () => {
  openWith(EDGE);
  expect(screen.getByText("Install on This Computer")).toBeInTheDocument();
});

it("offers nothing to install inside the desktop app", () => {
  openWith(`${EDGE} VynerixDesktop/0.1.0`);
  expect(document.body).toHaveTextContent(/^$/);
});
