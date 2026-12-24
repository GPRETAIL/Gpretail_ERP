import { beforeEach, expect, it, vi } from "vitest";
import { deleteRecords } from "@/shared/utils/deleteRecords";

const { remove, toast } = vi.hoisted(() => ({ remove: vi.fn(), toast: { success: vi.fn(), info: vi.fn(), error: vi.fn() } }));
vi.mock("@/shared/api/apiClient", () => ({ default: { delete: remove } }));
vi.mock("react-toastify", () => ({ toast }));

const deleted = { data: { success: true, message: "\"Saree\" deleted.", data: { switched_off: false } } };
const switchedOff = { data: { success: true, message: "\"Saree\" is used in other records, so it was switched off instead of deleted.", data: { switched_off: true } } };
const refused = Object.assign(new Error("422"), { response: { data: { message: "It is switched off already." } } });

beforeEach(() => vi.clearAllMocks());

it("shows the server's words for one record", async () => {
  remove.mockResolvedValueOnce(deleted);
  expect(await deleteRecords([{ url: "/items/1" }])).toBe(1);
  expect(toast.success).toHaveBeenCalledWith("\"Saree\" deleted.");

  remove.mockResolvedValueOnce(switchedOff);
  await deleteRecords([{ url: "/items/1" }]);
  expect(toast.info).toHaveBeenCalledWith(switchedOff.data.message, expect.anything());

  remove.mockRejectedValueOnce(refused);
  expect(await deleteRecords([{ url: "/items/1" }])).toBe(0);
  expect(toast.error).toHaveBeenCalledWith("Not deleted. It is switched off already.");
});

it("counts what happened to each of many records and carries on after a failure", async () => {
  remove.mockImplementation((url) => (url.endsWith("/2") ? Promise.resolve(switchedOff) : url.endsWith("/3") ? Promise.reject(refused) : Promise.resolve(deleted)));
  expect(await deleteRecords([1, 2, 3, 4, 5, 6, 7].map((id) => ({ url: `/items/${id}` })))).toBe(6);
  expect(remove).toHaveBeenCalledTimes(7);
  expect(toast.success).toHaveBeenCalledWith("5 deleted.");
  expect(toast.info).toHaveBeenCalledWith(expect.stringContaining("1 switched off instead of deleted"), expect.anything());
  expect(toast.error).toHaveBeenCalledWith("1 not deleted. It is switched off already.");
});
