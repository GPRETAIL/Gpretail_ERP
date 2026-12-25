import { useMemo, useState } from "react";
import { useNavigate } from "react-router-dom";
import { Box } from "@mui/material";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import PageHeader from "@/shared/components/PageHeader";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import Toast from "@/shared/components/Toast";
import useSearchGrid, { createSearchGridAdapter } from "@/shared/hooks/useSearchGrid";
import { masterSearchAreaSx } from "@/shared/theme/erpUi";
import { createGroupFetchers } from "@/shared/utils/serverGrouping";

const { onFetchAllRows: fetchEveryIssue } = createGroupFetchers("/transport-entries/issues", {});

const showDay = (value) => (value ? value.split("-").reverse().join("/") : "-");
const text = (key, label) => ({ key, label, valueGetter: (row) => row[key] ?? "-" });

/** The transport issues saved from Transport Issue. A row opens its issue. */
export default function TransportIssueSearch() {
  const navigate = useNavigate();
  const [toast, setToast] = useState({ open: false, type: "info", message: "" });
  const columns = useMemo(() => [
    text("issue_no", "Issue No"),
    { key: "issue_date", label: "Issue Date", valueGetter: (row) => row.issue_date || "", render: showDay, searchValue: (row) => showDay(row.issue_date) },
    text("booking_office", "Booking Office"),
    text("supplier", "Supplier"),
    text("lr_no", "LR No"),
    text("bundles", "Bundles"),
    text("from_city", "From City"),
    text("receiving_city", "Recv City"),
    text("collected_by", "Collected By"),
    { key: "status", label: "Status", valueGetter: (row) => (row.status === "closed" ? "Received" : "Not received yet") },
    text("receipt_no", "Receipt No"),
  ], []);
  const grid = useSearchGrid({
    adapter: createSearchGridAdapter("/transport-entries/issues"),
    onError: (err) => setToast({ open: true, type: "error", message: err.response?.data?.message || "Could not load the issues. Refresh the page." }),
  });

  return (
    <Box sx={{ height: "100%", display: "flex", flexDirection: "column", bgcolor: "background.default", color: "text.primary" }} className="master-responsive">
      <PageHeader
        onBack={() => navigate(-1)}
        backLabel="Back"
        title={<Breadcrumbs items={[{ label: "Warehouse", onClick: () => navigate("/warehouse") }, { label: "Transport Issue Search" }]} />}
      />
      <Box sx={masterSearchAreaSx}>
        <SearchGridPanel>
          <FilterableDataTable
            rows={grid.rows}
            columns={columns}
            loading={grid.loading}
            loadingText="Loading transport issues..."
            emptyText="No transport issues found."
            searchPlaceholder="Search in transport issues..."
            tablePreferenceKey="warehouse.transport_issue_search.list"
            onRefresh={grid.refresh}
            refreshDisabled={grid.loading}
            enableServerSearch
            onServerSearch={grid.onServerSearch}
            pagination={grid.rawPagination}
            onNextCursor={grid.navigateCursor}
            onPreviousCursor={grid.navigateCursor}
            page={grid.page}
            limit={grid.limit}
            totalPages={grid.pagination.totalPages}
            totalRows={grid.pagination.total}
            onPageChange={grid.setPage}
            onLimitChange={grid.setLimit}
            onExportRows={fetchEveryIssue}
            exportFileName="transport_issue_search"
            enableVirtualization
            enableKeyboardNav
            paginationMode="server"
            fillHeight
            onRowClick={(row) => navigate(`/warehouse/transport-issue?transport_entry_id=${row.transport_entry_id}`)}
          />
        </SearchGridPanel>
      </Box>
      <Toast open={toast.open} type={toast.type} message={toast.message} onClose={() => setToast((prev) => ({ ...prev, open: false }))} />
    </Box>
  );
}
