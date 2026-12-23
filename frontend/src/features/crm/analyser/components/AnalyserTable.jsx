import { useCallback } from "react";
import { useNavigate } from "react-router-dom";
import { Alert, Box, Button } from "@mui/material";
import fetchAllRows from "@/shared/api/fetchAllRows";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import useSearchGrid from "@/shared/hooks/useSearchGrid";
import { EMPTY_ARRAY } from "@/shared/utils/emptyValues";
import { messageOf } from "../utils/analyser";

/** One list of customers from the server; a row opens the customer's profile. `query` is the filter as text, e.g. "group=lost". */
export default function AnalyserTable({ url, query = "", columns, name, fileName, emptyText }) {
  const navigate = useNavigate();
  const load = useCallback(({ signal }) => fetchAllRows(url, { params: Object.fromEntries(new URLSearchParams(query)), signal }), [url, query]);
  const { data, loading, error, reload } = useAsyncQuery(load);
  const grid = useSearchGrid({ sourceRows: data || EMPTY_ARRAY, paginationMode: "client", scopeKey: query });
  const open = (row) => navigate(`/crm/customer/${row.customer_id || row.id}/profile`);
  if (error) return <Alert severity="error" action={<Button color="inherit" size="small" onClick={() => reload()}>Try again</Button>}>{messageOf(error, "Could not load this list.")}</Alert>;
  return (
    <Box sx={{ display: "flex", flexDirection: "column", minHeight: { xs: 480, md: 0 }, flex: { xs: "none", md: 1 }, height: { xs: 480, md: "auto" } }}>
      <SearchGridPanel>
        <FilterableDataTable rows={grid.rows} columns={columns} loading={loading} loadingText="Loading customers..." emptyText={emptyText} searchPlaceholder="Search customers..."
          rowKey={(row) => `${row.customer_id || row.id}-${row.event || ""}`} tablePreferenceKey={`crm.analyser.${name}`} exportFileName={fileName} paginationMode="client" page={grid.page} limit={grid.limit}
          onPageChange={grid.setPage} onLimitChange={(value) => { grid.setLimit(value); grid.setPage(1); }} onRowClick={open} onRefresh={() => reload()} refreshDisabled={loading}
          actionsLabel="Action" renderActions={(row) => <Button size="small" onClick={() => open(row)}>Profile</Button>} />
      </SearchGridPanel>
    </Box>
  );
}
