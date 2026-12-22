import { beforeEach, expect, it, vi } from "vitest";
import { toast } from "react-toastify";
import api from "@/shared/api/apiClient";
import fetchAllRows from "@/shared/api/fetchAllRows";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn() } }));
vi.mock("react-toastify", () => ({ toast: { warn: vi.fn() } }));

beforeEach(() => vi.clearAllMocks());

/** A server holding `rows`, newest first, that sends `size` at a time. */
const serve = (rows, size, order) => api.get.mockImplementation(async (_url, { params }) => {
  const left = rows.filter((row) => !params.before_id || row.id < params.before_id);
  const data = left.slice(0, size);
  return { data: { data, order, next_before_id: left.length > size ? data.at(-1).id : null } };
});

it("reads every batch, so the total covers more than 2,000 records", async () => {
  const rows = Array.from({ length: 2500 }, (_, index) => ({ id: 2500 - index, amount: 2 }));
  serve(rows, 1000, { id: "desc" });
  const all = await fetchAllRows("/pos-sales", { params: { view: "report" } });
  expect(all).toHaveLength(2500);
  expect(all.reduce((sum, row) => sum + row.amount, 0)).toBe(5000);
  expect(api.get.mock.calls.map(([, { params }]) => params)).toEqual([
    { view: "report", all: "true", batch: 1 },
    { view: "report", all: "true", batch: 1, before_id: 1501 },
    { view: "report", all: "true", batch: 1, before_id: 501 },
  ]);
});

it("puts the joined rows in the list's own order", async () => {
  serve([{ id: 4, name: "beta" }, { id: 3, name: "Alpha" }, { id: 2, name: "Beta" }, { id: 1, name: "aaron" }], 2, { name: "asc" });
  expect((await fetchAllRows("/customers")).map((row) => row.id)).toEqual([1, 3, 4, 2]);
});

it("fails as a whole when a later batch fails, instead of returning part of the records", async () => {
  api.get.mockResolvedValueOnce({ data: { data: [{ id: 9 }], next_before_id: 9 } }).mockRejectedValueOnce(new Error("offline"));
  await expect(fetchAllRows("/pos-sales")).rejects.toThrow("offline");
});

it("tells the user when the server left records out", async () => {
  api.get.mockResolvedValue({ data: { data: [{ id: 1 }], capped: true } });
  expect(await fetchAllRows("/warehouse-reports/data/po_lines")).toHaveLength(1);
  expect(toast.warn).toHaveBeenCalledTimes(1);
});
