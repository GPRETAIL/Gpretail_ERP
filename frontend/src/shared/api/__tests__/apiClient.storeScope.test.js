import { beforeEach, expect, it, vi } from "vitest";
import axios from "axios";
import api from "@/shared/api/apiClient";
beforeEach(() => { sessionStorage.clear(); localStorage.clear(); });
it("preserves intentional cancellation without logging an API failure", async () => {
  const log = vi.spyOn(console, "error").mockImplementation(() => {});
  const canceled = new axios.CanceledError("canceled");
  try {
    await expect(api.get("/products", { adapter: () => Promise.reject(canceled) })).rejects.toBe(canceled);
    expect(log).not.toHaveBeenCalled();
  } finally { log.mockRestore(); }
});
it("uses an explicit authorized-form scope without overwriting the active workspace store", async () => {
  sessionStorage.setItem("activeStoreId", "2");
  let sent;
  await api.post("/user-access", { store_id: 3 }, { storeScopeId: "3", adapter: async (config) => { sent = config; return { data: {}, status: 200, statusText: "OK", headers: {}, config }; } });
  for (const header of ["X-Company-Scope-Id", "X-Company-Id", "X-Store-Id"]) expect(sent.headers.get(header)).toBe("3");
  expect(sessionStorage.getItem("activeStoreId")).toBe("2");
});
it("keeps ordinary requests in the active workspace store", async () => {
  sessionStorage.setItem("activeStoreId", "2");
  let sent;
  await api.get("/products", { adapter: async (config) => { sent = config; return { data: {}, status: 200, statusText: "OK", headers: {}, config }; } });
  expect(sent.headers.get("X-Company-Scope-Id")).toBe("2");
});
it("mobile all stores: reads send no store, own HR requests go to the home store, other saves send none", async () => {
  sessionStorage.setItem("mobileAllStores", "1");
  sessionStorage.setItem("mobileHomeStoreId", "4");
  const sent = [];
  const adapter = async (config) => { sent.push(config); return { data: {}, status: 200, statusText: "OK", headers: {}, config }; };
  await api.get("/dashboard/overview", { adapter });
  await api.post("/attendance/self-punch", { type: "IN" }, { adapter });
  await api.post("/leave-applications", {}, { adapter });
  await api.post("/leave-applications/9/approve", {}, { adapter });
  await api.post("/backups", {}, { adapter });
  expect(sent.map((c) => c.headers.get("X-Store-Id") ?? null)).toEqual([null, "4", "4", null, null]);
});
