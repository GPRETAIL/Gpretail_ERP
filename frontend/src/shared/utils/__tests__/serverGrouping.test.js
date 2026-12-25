import { beforeEach, describe, expect, it, vi } from "vitest";
import api from "@/shared/api/apiClient";
import { createGroupFetchers } from "@/shared/utils/serverGrouping";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn() } }));

const columnFilters = { name: { operator: "not_contains", value: "old" }, code: { operator: "contains", value: "" } };
const typed = { field: "name", operator: "not_contains", value: "old" };
const lastParams = () => api.get.mock.calls.at(-1)[1].params;

describe("createGroupFetchers", () => {
  beforeEach(() => {
    api.get.mockReset();
    api.get.mockResolvedValue({ data: { success: true, data: [{ id: 7, row_count: 1 }], next_before_id: null } });
  });

  it("asks for the summary and for a group's rows with the same search and column filters", async () => {
    const { onFetchGroupSummaries, onFetchGroupRows } = createGroupFetchers("/items", { active: "is_active" }, undefined, { baseParams: { status: "open" } });
    const narrowing = { search: " kurta ", field: "name", columnFilters };

    await onFetchGroupSummaries({ groupByColumn: "active", page: 2, limit: 20, ...narrowing });
    expect(api.get.mock.calls.at(-1)[0]).toBe("/items/grouped");
    expect(lastParams()).toEqual({ status: "open", group_by: "active", page: 2, limit: 20, search: "kurta", field: "name", column_filters: JSON.stringify([typed]) });

    await onFetchGroupRows({ groupByColumn: "active", groupValue: "1", page: 1, limit: 50, ...narrowing });
    expect(api.get.mock.calls.at(-1)[0]).toBe("/items");
    const { column_filters: filters, ...rest } = lastParams();
    expect(rest).toEqual({ status: "open", page: 1, limit: 50, search: "kurta", field: "name" });
    expect(JSON.parse(filters)).toEqual([typed, { field: "is_active", operator: "equals", value: "1" }]);
  });

  it("reads every row for a search, without the column filters the table applies itself", async () => {
    const { onFetchAllRows } = createGroupFetchers("/items", {}, undefined, { mapRow: (row, index) => ({ ...row, serial: index + 1 }) });
    await expect(onFetchAllRows({ query: "kurta", field: "all", columnFilters })).resolves.toEqual([{ id: 7, row_count: 1, serial: 1 }]);
    expect(lastParams()).toMatchObject({ all: "true", search: "kurta" });
    expect(lastParams().column_filters).toBeUndefined();
    expect(lastParams().field).toBeUndefined();
  });

  it("numbers the rows of a group on from the page before", async () => {
    const { onFetchGroupRows } = createGroupFetchers("/items", {}, undefined, { mapRow: (row, index) => ({ ...row, serial: index + 1 }) });
    const { data } = await onFetchGroupRows({ groupByColumn: "name", groupValue: "A", page: 2, limit: 50 });
    expect(data[0].serial).toBe(51);
  });
});
