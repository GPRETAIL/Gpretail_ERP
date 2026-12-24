import { afterEach, expect, it, vi } from "vitest";
import { pushDeviceState } from "@/features/notifications/utils/webPush";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn() } }));

const browser = (userAgent) => {
  vi.stubGlobal("isSecureContext", true);
  vi.stubGlobal("PushManager", class {});
  vi.stubGlobal("Notification", class {});
  vi.stubGlobal("navigator", { userAgent, serviceWorker: { getRegistration: async () => undefined } });
};
afterEach(() => vi.unstubAllGlobals());

it("offers push in a browser that has it, but not in the desktop app", async () => {
  browser("Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/159.0.0.0 Safari/537.36 Edg/159.0.0.0");
  expect((await pushDeviceState()).supported).toBe(true);
  browser("Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/159.0.0.0 Safari/537.36 Edg/159.0.0.0 VynerixDesktop/0.1.0");
  expect((await pushDeviceState()).supported).toBe(false);
});
