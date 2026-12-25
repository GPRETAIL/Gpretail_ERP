import React from "react";
import { describe, it, expect, vi } from "vitest";
import { act, render, screen, fireEvent, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { toast } from "react-toastify";
import FilterableDataTable from "@/shared/components/FilterableDataTable";

// Server-side Group By: grouping should reflect a real paginated summary from the backend
// (GroupAggregationService) instead of the client-side bulk-fetch-then-JS-group path, which is
// what silently truncated at 25k/2k rows before this existed.
describe("FilterableDataTable — Server-side Group By", () => {
  const sampleColumns = [
    { key: "id", label: "ID" },
    { key: "name", label: "Name" },
    { key: "active", label: "Active" },
  ];

  it("uses sequential controls for grouped products and blocks navigation while fetching", async () => {
    let finishSecondPage;
    const onFetchGroupSummaries = vi.fn()
      .mockResolvedValueOnce({
        data: [{ group_value: "1", label: "Yes", row_count: 20 }],
        pagination: { page: 1, total: 2, total_pages: 2, has_next: true },
      })
      .mockImplementationOnce(() => new Promise(resolve => { finishSecondPage = resolve; }));
    render(
      <MemoryRouter>
        <FilterableDataTable
          rows={[]}
          columns={sampleColumns}
          showExport={false}
          defaultGroupByColumn="active"
          onFetchGroupSummaries={onFetchGroupSummaries}
          onFetchGroupRows={vi.fn()}
          page={1}
          limit={20}
          allowPageJump={false}
          onPageChange={vi.fn()}
          onLimitChange={vi.fn()}
        />
      </MemoryRouter>
    );
    expect(await screen.findByText("Page 1 of 2")).toBeDefined();
    expect(screen.queryByText("Page 1", { exact: true })).toBeNull();
    fireEvent.click(screen.getByTitle("Next"));
    await waitFor(() => expect(onFetchGroupSummaries).toHaveBeenCalledWith(expect.objectContaining({ page: 2 })));
    expect(screen.getByTitle("Previous").disabled).toBe(true);
    expect(screen.getByTitle("Next").disabled).toBe(true);
    finishSecondPage({ data: [{ group_value: "0", label: "No", row_count: 10 }], pagination: { page: 2, total: 2, total_pages: 2, has_next: false } });
    await waitFor(() => expect(screen.getByTitle("Previous").disabled).toBe(false));
    expect(screen.getByText("Page 2 of 2")).toBeDefined();
    expect(screen.getByTitle("Next").disabled).toBe(true);
  });

  it("fetches group summaries from the server instead of grouping the rows prop client-side", async () => {
    const onFetchGroupSummaries = vi.fn().mockResolvedValue({
      success: true,
      data: [
        { group_value: "1", label: "Yes", row_count: 999000 },
        { group_value: "0", label: "No", row_count: 1000 },
      ],
      pagination: { page: 1, total: 2, total_pages: 1, has_next: false, has_previous: false },
      meta: { total_matching_rows: 1000000 },
    });

    render(
      <MemoryRouter>
        <FilterableDataTable
          rows={[{ id: 1, name: "Row A", active: true }]}
          columns={sampleColumns}
          showExport={false}
          paginationMode="server"
          defaultGroupByColumn="active"
          onFetchGroupSummaries={onFetchGroupSummaries}
          onExportRows={vi.fn()}
          page={1}
          limit={20}
          onPageChange={vi.fn()}
          onLimitChange={vi.fn()}
        />
      </MemoryRouter>
    );

    await waitFor(() => expect(onFetchGroupSummaries).toHaveBeenCalled());

    // The true 999,000-row group count shows up, not something derived from the 1-row `rows` prop.
    expect(await screen.findByText("999000 rows")).toBeDefined();
    expect(screen.getByText("1000 rows")).toBeDefined();
    // Locale-tolerant: toLocaleString()'s digit grouping varies by environment (e.g. "1,000,000" vs "10,00,000").
    expect(screen.getByText(/2 groups · [\d,]+ rows total/)).toBeDefined();
  });

  it("lazily fetches a group's rows only when it's expanded, and supports Load more", async () => {
    const onFetchGroupSummaries = vi.fn().mockResolvedValue({
      success: true,
      data: [{ group_value: "1", label: "Yes", row_count: 3 }],
      pagination: { page: 1, total: 1, total_pages: 1, has_next: false, has_previous: false },
      meta: { total_matching_rows: 3 },
    });
    const onFetchGroupRows = vi.fn().mockResolvedValueOnce({
      success: true,
      data: [{ id: 1, name: "First", active: true }],
      pagination: { has_next: true },
    }).mockResolvedValueOnce({
      success: true,
      data: [{ id: 2, name: "Second", active: true }],
      pagination: { has_next: false },
    });

    render(
      <MemoryRouter>
        <FilterableDataTable
          rows={[]}
          columns={sampleColumns}
          showExport={false}
          paginationMode="server"
          defaultGroupByColumn="active"
          onFetchGroupSummaries={onFetchGroupSummaries}
          onFetchGroupRows={onFetchGroupRows}
          onExportRows={vi.fn()}
          page={1}
          limit={20}
          onPageChange={vi.fn()}
          onLimitChange={vi.fn()}
        />
      </MemoryRouter>
    );

    await screen.findByText("3 rows");
    // Not fetched yet -- lazy on expand.
    expect(onFetchGroupRows).not.toHaveBeenCalled();

    fireEvent.click(screen.getByRole("button", { expanded: false }));
    await waitFor(() => expect(onFetchGroupRows).toHaveBeenCalledWith(
      expect.objectContaining({ groupValue: "1", page: 1 })
    ));
    expect(await screen.findByText("First")).toBeDefined();

    const loadMore = await screen.findByText("Load more…");
    fireEvent.click(loadMore);
    await waitFor(() => expect(onFetchGroupRows).toHaveBeenCalledWith(
      expect.objectContaining({ groupValue: "1", page: 2 })
    ));
    expect(await screen.findByText("Second")).toBeDefined();
    // Both pages' rows stay visible -- append, not replace.
    expect(screen.getByText("First")).toBeDefined();
  });

  it("shows no groups (not a crash, not a client-side fallback) when the server rejects the group_by column", async () => {
    const onFetchGroupSummaries = vi.fn().mockResolvedValue({ success: false, message: "Unsupported column" });
    const onExportRows = vi.fn();

    render(
      <MemoryRouter>
        <FilterableDataTable
          rows={[{ id: 1, name: "Row A", active: true }]}
          columns={sampleColumns}
          showExport={false}
          paginationMode="server"
          defaultGroupByColumn="active"
          onFetchGroupSummaries={onFetchGroupSummaries}
          onExportRows={onExportRows}
          page={1}
          limit={20}
          onPageChange={vi.fn()}
          onLimitChange={vi.fn()}
        />
      </MemoryRouter>
    );

    await waitFor(() => expect(onFetchGroupSummaries).toHaveBeenCalled());
    // No client-side fallback anymore: an unsupported group_by just shows no groups, and never
    // triggers the old bulk-export-then-JS-group path.
    expect(onExportRows).not.toHaveBeenCalled();
  });
});

describe("FilterableDataTable — Group By together with a filter or a search", () => {
  const columns = [{ key: "name", label: "Name" }, { key: "city", label: "City" }];
  const people = [
    { id: 1, name: "Anu", city: "Chennai" }, { id: 2, name: "Bala", city: "Chennai" }, { id: 3, name: "Chitra", city: "Madurai" },
    { id: 4, name: "Anand", city: "" }, { id: 5, name: "Dev", city: "Madurai" },
  ];
  // What the server counts when it does not know the filter.
  const unfiltered = {
    success: true, data: [{ group_value: "Chennai", label: "Chennai", row_count: 2 }, { group_value: "Madurai", label: "Madurai", row_count: 2 }, { group_value: null, label: "(Blank)", row_count: 1 }],
    pagination: { page: 1, total: 3, total_pages: 1, has_next: false }, meta: { total_matching_rows: 5 },
  };
  const renderTable = (props) => render(
    <FilterableDataTable rows={people.slice(0, 2)} columns={columns} showExport={false} paginationMode="server" defaultGroupByColumn="city"
      page={1} limit={20} totalRows={5} onPageChange={vi.fn()} onLimitChange={vi.fn()} {...props} />
  );
  const names = () => people.map((row) => row.name).filter((name) => screen.queryByText(name));
  const open = (label) => fireEvent.click(screen.getByText(`City: ${label}`).closest("tr").querySelector("button"));

  it("groups the rows a column filter keeps, and a group opens with the rows it counted", async () => {
    const onFetchGroupSummaries = vi.fn().mockResolvedValue(unfiltered);
    const onFetchGroupRows = vi.fn();
    renderTable({ onFetchGroupSummaries, onFetchGroupRows, onExportRows: vi.fn().mockResolvedValue(people) });
    expect(await screen.findByText(/3 groups · 5 rows total/)).toBeInTheDocument();

    fireEvent.click(screen.getByTitle("Filter Name"));
    fireEvent.change(screen.getByDisplayValue("Contain"), { target: { value: "not_contains" } });
    fireEvent.change(screen.getByPlaceholderText("Enter filter value"), { target: { value: "an" } });
    expect(await screen.findByText(/2 groups · 3 rows total/)).toBeInTheDocument();
    open("Madurai");
    expect(names()).toEqual(["Chitra", "Dev"]);
    expect(onFetchGroupRows).not.toHaveBeenCalled();

    // Without the filter the server groups the whole list again.
    fireEvent.click(screen.getByText("Clear", { exact: true }));
    expect(await screen.findByText(/3 groups · 5 rows total/)).toBeInTheDocument();
    expect(names()).toEqual([]);
  });

  it("opens a group with the rows of the current search, not of the one before", async () => {
    const replies = [];
    const onFetchGroupRows = vi.fn(() => new Promise((resolve) => { replies.push((...found) => resolve({ data: found, pagination: { has_next: false } })); }));
    renderTable({ onFetchGroupSummaries: vi.fn().mockResolvedValue(unfiltered), onFetchGroupRows, enableServerSearch: true, onServerSearch: vi.fn() });
    await screen.findByText("City: Chennai");
    open("Chennai");
    await waitFor(() => expect(replies).toHaveLength(1));

    fireEvent.change(screen.getByPlaceholderText("Search..."), { target: { value: "bala" } });
    await act(async () => replies[0](people[0], people[1]));
    await screen.findByText("City: Chennai");
    expect(names()).toEqual([]); // The group closed with the old search, and its late reply is not kept.
    open("Chennai");
    await waitFor(() => expect(replies).toHaveLength(2));
    expect(onFetchGroupRows).toHaveBeenLastCalledWith(expect.objectContaining({ groupValue: "Chennai", page: 1, search: "bala", field: "all" }));
    await act(async () => replies[1](people[1]));
    expect(names()).toEqual(["Bala"]);
  });

  it("says so when the rows for a filter cannot be loaded, and loads them on the next try", async () => {
    const failed = vi.spyOn(toast, "error").mockImplementation(() => {});
    const onExportRows = vi.fn().mockRejectedValueOnce(new Error("offline")).mockResolvedValue(people);
    const table = (loading) => (
      <FilterableDataTable rows={people.slice(0, 2)} columns={columns} showExport={false} paginationMode="server" loading={loading}
        page={1} limit={20} totalRows={5} onPageChange={vi.fn()} onLimitChange={vi.fn()} onExportRows={onExportRows} />
    );
    const { rerender } = render(table(false));
    fireEvent.click(screen.getByTitle("Filter Name"));
    fireEvent.change(screen.getByPlaceholderText("Enter filter value"), { target: { value: "de" } });
    await waitFor(() => expect(failed).toHaveBeenCalledWith(expect.stringContaining("could not be loaded"), expect.anything()));
    expect(names()).toEqual([]);

    rerender(table(true)); // Search reads the page's own list again.
    rerender(table(false));
    await waitFor(() => expect(names()).toEqual(["Dev"]));
    failed.mockRestore();
  });

  it("sorts every loaded row itself while a filter is on", async () => {
    const { container } = renderTable({ defaultGroupByColumn: null, onExportRows: vi.fn().mockResolvedValue(people), onSortChange: vi.fn(), serverSortFields: { name: "name" } });
    fireEvent.click(screen.getByTitle("Filter Name"));
    fireEvent.change(screen.getByPlaceholderText("Enter filter value"), { target: { value: "a" } });
    await waitFor(() => expect(names()).toEqual(["Anu", "Bala", "Chitra", "Anand"]));
    fireEvent.click(screen.getByTitle("Sort Name"));
    await waitFor(() => expect(Array.from(container.querySelectorAll("tbody tr")).map((row) => row.textContent)[0]).toContain("Anand"));
  });
});
