import PageHeader from "@/shared/components/PageHeader";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import { masterSearchAreaSx } from "@/shared/theme/erpUi";
import useSearchGrid, { createSearchGridAdapter } from "@/shared/hooks/useSearchGrid";
import { useMemo, useState } from "react";
import { Eye } from "lucide-react";
import { useNavigate } from "react-router-dom";
import api from "@/shared/api/apiClient";
import Toast from "@/shared/components/Toast";
import ConfirmDialog from "@/shared/components/ConfirmDialog";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import { createGroupFetchers } from "@/shared/utils/serverGrouping";
import { usePrintContext } from "@/features/printing/context/PrintContext";
import { Box, Stack, IconButton, Button } from "@mui/material";
import PurchaseReturnView from "./components/PurchaseReturnView";
import { printPurchaseReturn, returnDay, returnQty } from "./utils/purchaseReturn";

// Matches config('pagination.resources.purchase_returns.groupable_columns') on the backend.
const { onFetchGroupSummaries: fetchPurchaseReturnGroupSummaries, onFetchGroupRows: fetchPurchaseReturnGroupRows, onFetchAllRows: fetchEveryPurchaseReturn } =
  createGroupFetchers("/purchase-returns", { supplier: "supplier_id" });

const toNumber = (val) => {
  const n = parseFloat(val);
  return Number.isFinite(n) ? n : 0;
};

const PurchaseReturnSearch = () => {
  const navigate = useNavigate();
  const { printHtml } = usePrintContext();

  const [toast, setToast] = useState({ open: false, type: "info", message: "" });
  const [selectedRows, setSelectedRows] = useState([]);
  const [opened, setOpened] = useState(null);
  const [bulkConfirm, setBulkConfirm] = useState({ open: false, keys: [] });

  const columns = useMemo(
    () => [
      {
        key: "return_no",
        label: "Return No",
        valueGetter: (row) => row.return_no || "-",
      },
      {
        key: "return_date",
        label: "Date",
        valueGetter: (row) => row.return_date || "",
        render: (value) => returnDay(value),
        searchValue: (row) => returnDay(row.return_date),
      },
      {
        key: "supplier",
        label: "Supplier",
        valueGetter: (row) => row.supplier?.name || "-",
      },
      {
        key: "company",
        label: "Company",
        valueGetter: (row) => row.store?.name || "-",
      },
      {
        key: "transport",
        label: "Transport",
        valueGetter: (row) => row.transport?.name || "-",
      },
      {
        key: "total_qty",
        label: "Qty",
        valueGetter: returnQty,
        render: (value) => <Box sx={{ textAlign: "right" }}>{Number(value || 0)}</Box>,
      },
      {
        key: "total_amount",
        label: "Amount",
        valueGetter: (row) => toNumber(row.total_amount),
        render: (value) => <Box sx={{ textAlign: "right" }}>{toNumber(value).toFixed(2)}</Box>,
      },
    ],
    []
  );

  const grid = useSearchGrid({
    adapter: createSearchGridAdapter("/purchase-returns"),
    onError: err => setToast({ open: true, type: "error", message: err.response?.data?.message || "Failed to load records" }),
  });
  const { rows: results, loading, page, setPage, limit, setLimit, pagination } = grid;
  const handleSearch = grid.refresh;
  const handleServerSearch = grid.onServerSearch;

  const handleBulkDelete = (keys) => {
    setBulkConfirm({ open: true, keys });
  };

  const handleBulkDeleteConfirmed = async () => {
    const { keys } = bulkConfirm;
    setBulkConfirm({ open: false, keys: [] });
    try {
      await Promise.all(keys.map((id) => api.delete(`/purchase-returns/${id}`)));
      setToast({ open: true, type: "success", message: `${keys.length} record(s) deleted` });
      setSelectedRows([]);
      handleSearch();
    } catch {
      setToast({ open: true, type: "error", message: "Failed to delete some records" });
    }
  };

  const handlePrint = (entry) => printPurchaseReturn(printHtml, entry);

  return (
    <Box sx={{ height: "100%", bgcolor: "background.default", color: "text.primary", display: "flex", flexDirection: "column" }} className="master-responsive">
      <ConfirmDialog
        open={bulkConfirm.open}
        message={`Are you sure you want to delete ${bulkConfirm.keys.length} selected record(s)? This action cannot be undone.`}
        onConfirm={handleBulkDeleteConfirmed}
        onCancel={() => setBulkConfirm({ open: false, keys: [] })}
      />
      <PageHeader
        onBack={() => navigate("/warehouse/purchase-return")}
        backLabel="Back"
        title={<>
          <Breadcrumbs
            items={[
              { label: "Warehouse", onClick: () => navigate("/warehouse") },
              { label: "Purchase Return Search" },
            ]}
          />
        </>}
      />

      <Box sx={masterSearchAreaSx}>
        <SearchGridPanel>
          <FilterableDataTable
            rows={results}
            columns={columns}
            loading={loading}
            loadingText="Searching purchase returns..."
            emptyText="No purchase return records found."
            searchPlaceholder="Search in purchase return fields..."
            onExportRows={fetchEveryPurchaseReturn}
            exportFileName="purchase_return_search"
            tablePreferenceKey="warehouse.purchase_return_search.list"
            onRefresh={handleSearch}
            refreshDisabled={loading}
            enableServerSearch
            onServerSearch={handleServerSearch}
            pagination={grid.rawPagination}
            onNextCursor={grid.navigateCursor}
            onPreviousCursor={grid.navigateCursor}
            page={page}
            limit={limit}
            totalPages={pagination.totalPages}
            totalRows={pagination.total}
            onPageChange={setPage}
            onLimitChange={(value) => {
              setLimit(value);
              setPage(1);
            }}
            onFetchGroupSummaries={fetchPurchaseReturnGroupSummaries}
            onFetchGroupRows={fetchPurchaseReturnGroupRows}
            enableVirtualization
            paginationMode="server"
            fillHeight
            onRowClick={setOpened}
            enableKeyboardNav
            enableSelection
            selectedRows={selectedRows}
            onSelectionChange={setSelectedRows}
            onBulkDelete={handleBulkDelete}
            renderActions={(entry, { selectedCount } = {}) => (
              <Stack direction="row" spacing={1} sx={{ alignItems: "center", justifyContent: "center" }}>
                <IconButton
                  type="button"
                  onClick={() => setOpened(entry)}
                  title="Open"
                  disabled={selectedCount > 1}
                  className="glass-btn glass-btn-primary"
                  sx={{ borderRadius: "3.5px", p: 0.75 }}
                >
                  <Eye size={14} />
                </IconButton>
                <Button
                  type="button"
                  variant="text"
                  onClick={() => handlePrint(entry)}
                  sx={{ minWidth: "auto", p: 0, fontSize: 12.25, "&:hover": { textDecoration: "underline" } }}
                >
                  Print
                </Button>
              </Stack>
            )}
          />
        </SearchGridPanel>
      </Box>

      {opened && <PurchaseReturnView row={opened} onClose={() => setOpened(null)} onPrint={handlePrint} />}

      <Toast
        open={toast.open}
        type={toast.type}
        message={toast.message}
        onClose={() => setToast((prev) => ({ ...prev, open: false }))}
      />
    </Box>
  );
};

export default PurchaseReturnSearch;
