import { useCallback, useMemo, useState } from "react";
import { useSelector } from "react-redux";
import { useNavigate } from "react-router-dom";
import { Alert, Box, Button, Chip, TextField } from "@mui/material";
import api from "@/shared/api/apiClient";
import fetchAllRows from "@/shared/api/fetchAllRows";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import InfoHint from "@/shared/components/InfoHint";
import PageHeader from "@/shared/components/PageHeader";
import SearchableSelect from "@/shared/components/SearchableSelect";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import useSearchGrid, { activeColumnFilters, createSearchGridAdapter } from "@/shared/hooks/useSearchGrid";
import { muiFieldSx } from "@/shared/theme/formControlSizes";
import { createGroupFetchers } from "@/shared/utils/serverGrouping";
import ChangeLogEntry from "./components/ChangeLogEntry";
import { ACTION_COLORS, money, summary, when } from "./utils/entries";

const NO_FILTER = { from: "", to: "", user_id: "", subject: "", action: "" };

const Help = () => (
  <InfoHint label="About the Change Log">
    <p>Who deleted, cancelled or changed something in this store, and when. It starts on the day this page was added.</p>
    <p><b>Bills, purchases, stock transfers, orders and manual vouchers</b> are kept as a full copy with their items when they are deleted, cancelled or edited. Open the entry to read it.</p>
    <p><b>Prices, taxes, credit limits, bank details, logins and rights</b> show the old and the new value. For a password only the fact that it changed is kept.</p>
    <p>Nobody can change or delete an entry in Vynerix, not even an administrator.</p>
  </InfoHint>
);

const COLUMNS = [
  { key: "at", label: "When", valueGetter: (row) => row.at, render: (value) => when(value), searchValue: (row) => when(row.at) },
  { key: "user_name", label: "Who", valueGetter: (row) => row.user_name || "The app itself" },
  { key: "action", label: "Did what", valueGetter: (row) => row.action_name, render: (value, row) => <Chip size="small" variant="outlined" color={ACTION_COLORS[row.action] || "default"} label={value} /> },
  { key: "subject", label: "To what", valueGetter: (row) => row.subject_name },
  { key: "label", label: "Number or name", valueGetter: (row) => row.label || "-" },
  { key: "changes", label: "Change", valueGetter: (row) => summary(row.changes, row.exported ? Infinity : 2), searchValue: (row) => summary(row.changes, Infinity) },
  { key: "amount", label: "Amount", valueGetter: (row) => row.amount ?? "", render: (value) => <Box sx={{ textAlign: "right" }}>{value === "" ? "" : money(value)}</Box> },
  { key: "store", label: "Store", valueGetter: (row) => row.store_name || "" },
  { key: "source", label: "Done from", valueGetter: (row) => row.source_name },
  { key: "ip_address", label: "IP address", valueGetter: (row) => row.ip_address || "" },
];

/** Settings > Change Log: every delete, cancel and important change, with a copy of the document. Read only. */
export default function ChangeLog() {
  const navigate = useNavigate();
  const storeId = useSelector((state) => state.auth.user?.store_id);
  const [filter, setFilter] = useState(NO_FILTER);
  const [opened, setOpened] = useState(null);
  const loadOptions = useCallback(async ({ signal }) => (await api.get("/change-log/options", { signal })).data.data, []);
  const { data: options } = useAsyncQuery(loadOptions);
  const given = useMemo(() => Object.fromEntries(Object.entries(filter).filter(([, value]) => value !== "")), [filter]);
  const grid = useSearchGrid({ adapter: createSearchGridAdapter("/change-log", undefined, given), scopeKey: JSON.stringify([storeId, given]) });
  // Group By: the names match config('pagination.resources.audit_logs.groupable_columns').
  const groups = useMemo(() => createGroupFetchers("/change-log", {}, undefined, { inline: true, baseParams: given }), [given]);
  const set = (event) => setFilter((current) => ({ ...current, [event.target.name]: event.target.value ?? "" }));
  const choices = (every, list = []) => [{ value: "", label: every }, ...list.map(({ value, label }) => ({ value: String(value), label }))];
  // The whole list, narrowed as on the page, with every change written out.
  const everything = async ({ query, field, columnFilters }) => {
    const filters = activeColumnFilters(columnFilters);
    const rows = await fetchAllRows("/change-log", { params: { ...given, search: query || undefined, field: field === "all" ? undefined : field, column_filters: filters.length ? JSON.stringify(filters) : undefined } });
    return rows.map((row) => ({ ...row, exported: true }));
  };

  return (
    <Box sx={{ p: 1, display: "flex", flexDirection: "column", gap: 1, height: "100%", minHeight: 0, overflowY: { xs: "auto", md: "visible" } }}>
      <PageHeader onBack={() => navigate(-1)} title={<><Breadcrumbs items={[{ label: "Settings", onClick: () => navigate("/settings") }, { label: "Change Log" }]} /><Help /></>} />
      <Box role="group" aria-label="Show only" sx={{ flexShrink: 0, display: "grid", gap: 1, alignItems: "end", gridTemplateColumns: { xs: "1fr 1fr", md: "150px 150px repeat(3, minmax(0, 220px)) auto" } }}>
        <TextField type="date" size="small" sx={muiFieldSx} label="From" name="from" value={filter.from} onChange={set} slotProps={{ inputLabel: { shrink: true }, htmlInput: { max: filter.to || undefined } }} />
        <TextField type="date" size="small" sx={muiFieldSx} label="To" name="to" value={filter.to} onChange={set} slotProps={{ inputLabel: { shrink: true }, htmlInput: { min: filter.from || undefined } }} />
        <SearchableSelect name="user_id" showEmptyOption={false} options={choices("Everyone", options?.users)} value={filter.user_id} onChange={set} />
        <SearchableSelect name="subject" showEmptyOption={false} options={choices("Every record", options?.subjects)} value={filter.subject} onChange={set} />
        <SearchableSelect name="action" showEmptyOption={false} options={choices("Every action", options?.actions)} value={filter.action} onChange={set} />
        {Object.keys(given).length > 0 && <Button size="small" onClick={() => setFilter(NO_FILTER)} sx={{ justifySelf: "start" }}>Clear</Button>}
      </Box>
      {grid.error && <Alert severity="error" action={<Button color="inherit" size="small" onClick={grid.refresh}>Try again</Button>}>{grid.error.response?.data?.message || "Could not load the change log."}</Alert>}
      <Box sx={{ display: "flex", flexDirection: "column", minHeight: { xs: 480, md: 0 }, flex: { xs: "none", md: 1 }, height: { xs: 480, md: "auto" } }}>
        <SearchGridPanel>
          <FilterableDataTable rows={grid.rows} columns={COLUMNS} loading={grid.loading} emptyText={Object.keys(given).length ? "Nothing matches these choices." : "Nothing was deleted, cancelled or changed yet."}
            searchPlaceholder="Search a bill number, name or user..." tablePreferenceKey="settings.change-log" exportFileName="change_log" onExportRows={everything} enableServerSearch onServerSearch={grid.onServerSearch}
            pagination={grid.rawPagination} page={grid.page} limit={grid.limit} totalPages={grid.pagination.totalPages} totalRows={grid.pagination.total} onPageChange={grid.setPage} onLimitChange={grid.setLimit}
            onNextCursor={grid.navigateCursor} onPreviousCursor={grid.navigateCursor} {...groups} onRefresh={grid.refresh} refreshDisabled={grid.loading} onRowClick={setOpened}
            actionsLabel="Action" renderActions={(row) => <Button size="small" onClick={() => setOpened(row)} aria-label={`Open ${row.subject_name} ${row.label}`}>Open</Button>} />
        </SearchGridPanel>
      </Box>
      {opened && <ChangeLogEntry entry={opened} onClose={() => setOpened(null)} />}
    </Box>
  );
}
