import useSearchGrid, { createSearchGridAdapter } from "@/shared/hooks/useSearchGrid";
import MasterSearchPanel from "./components/MasterSearchPanel";
import { masterSearchAreaSx } from "@/shared/theme/erpUi";
import React, { useState } from "react";
import {
  ArrowLeft,
  Eye,
  Pencil,
  PlusCircle,
  Trash2,
} from "lucide-react";
import { useNavigate } from "react-router-dom";
import { toast } from "react-toastify";
import { Box, Stack, Typography, Button } from "@mui/material";
import { deleteManyQuestion, deleteQuestion, deleteRecords } from "@/shared/utils/deleteRecords";
import fetchAllRows from "@/shared/api/fetchAllRows";
import UploadImportButton from "@/shared/components/UploadImportButton";
import ConfirmDialog from "@/shared/components/ConfirmDialog";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import ExportBottomSheet from "@/shared/components/ExportBottomSheet";
import PageHeader from "@/shared/components/PageHeader";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import useStoreNameMap from "@/shared/hooks/useStoreNameMap";
import { createGroupFetchers } from "@/shared/utils/serverGrouping";

// Matches config('pagination.resources.taxes.groupable_columns') on the backend.
const { onFetchGroupSummaries: fetchTaxGroupSummaries, onFetchGroupRows: fetchTaxGroupRows, onFetchAllRows: fetchEveryTax } =
  createGroupFetchers("/taxes", { taxType: "type" }, undefined, { mapRow: (row) => mapTaxRows([row])[0] });

const TAX_IMPORT_CONFIG = {
  aliases: {
    taxcode: "tax_code", code: "tax_code",
    name: "name",
    taxtype: "tax_type", taxcharges: "tax_type", type: "tax_type",
    taxpercentage: "tax_percentage", percentage: "tax_percentage", rate: "tax_percentage",
    issalestax: "is_sales_tax", salestax: "is_sales_tax",
    ispurchasetax: "is_purchase_tax", purchasetax: "is_purchase_tax",
    salespriceincludestax: "sales_price_includes_tax", purchasecostincludestax: "purchase_cost_includes_tax",
    isdisabled: "is_disabled",
  },
  required: ["name"],
  boolFields: ["is_sales_tax", "is_purchase_tax", "sales_price_includes_tax", "purchase_cost_includes_tax", "is_disabled"],
  sampleFileName: "tax_sample.xlsx",
  sampleHeaders: [
    "tax_code", "name", "tax_type", "tax_percentage",
    "is_sales_tax", "is_purchase_tax", "sales_price_includes_tax", "purchase_cost_includes_tax", "is_disabled",
  ],
};

const taxEditPath = (tax) =>
  `/masters/tax/edit/${tax.id}${tax.company_id != null ? `?company_id=${tax.company_id}` : ""}`;
const taxViewPath = (tax) =>
  `/masters/tax/${tax.id}${tax.company_id != null ? `?company_id=${tax.company_id}` : ""}`;

const mapTaxRows = (items = []) =>
  items.map((t) => ({
    id: t.id,
    taxCode: t.tax_code ?? t.taxCode ?? "",
    name: t.name ?? "",
    taxPercent: t.tax_percentage ?? t.taxPercentage ?? "",
    split: `${t.cgst ?? "--"} / ${t.sgst ?? "--"} / ${t.igst ?? "--"}`,
    taxType: t.tax_type ?? t.taxType ?? "",
    isPurchaseTax: t.is_purchase_tax ?? t.isPurchaseTax ?? false,
    isSalesTax: t.is_sales_tax ?? t.isSalesTax ?? false,
    salesPriceIncludesTax: Boolean(t.sales_price_includes_tax),
    purchaseCostIncludesTax: Boolean(t.purchase_cost_includes_tax),
    isDisabled: t.is_disabled ?? t.isDisabled ?? false,
    created_by: t.created_by ?? t.createdBy ?? "",
    company_id: t.company_id ?? t.companyId ?? null,
  }));

const Tax = () => {
  const navigate = useNavigate();

  const handleNew = () => {
    navigate(`/masters/tax/new`);
  };
  const [selectedRows, setSelectedRows] = useState([]);
  const [confirmDlg, setConfirmDlg] = useState({ open: false, id: null, name: "", company_id: null });
  const [bulkConfirm, setBulkConfirm] = useState({ open: false, keys: [] });
  const storeMap = useStoreNameMap();


  const grid = useSearchGrid({
    adapter: createSearchGridAdapter("/taxes", r => mapTaxRows([r])[0]),
    enabled: true,
    onError: (err) => toast.error(err.response?.data?.message || "Failed to load tax records"),
  });
  const { rows: taxData, loading: loading, page, setPage, limit, setLimit, pagination, rawPagination } = grid;
  const fetchTaxData = grid.refresh;
  const handleTaxNextCursor = grid.navigateCursor;
  const handleTaxPreviousCursor = grid.navigateCursor;
  const handleServerSearch = grid.onServerSearch;


  const columns = [
    { key: "taxCode", label: "Code" },
    { key: "name", label: "Name" },
    { key: "taxPercent", label: "Tax %" },
    { key: "split", label: "Split" },
    { key: "taxType", label: "Tax Type" },
    {
      key: "isPurchaseTax",
      label: "Is Purchase Tax",
      render: (value) => (value ? "Yes" : "No"),
      searchValue: (row) => (row.isPurchaseTax ? "yes" : "no"),
    },
    {
      key: "isSalesTax",
      label: "Is Sales Tax",
      render: (value) => (value ? "Yes" : "No"),
      searchValue: (row) => (row.isSalesTax ? "yes" : "no"),
    },
    {
      key: "salesPriceIncludesTax",
      label: "Sales Price Has Tax",
      render: (value) => (value ? "Yes" : "No"),
      searchValue: (row) => (row.salesPriceIncludesTax ? "yes" : "no"),
    },
    {
      key: "purchaseCostIncludesTax",
      label: "Purchase Cost Has Tax",
      render: (value) => (value ? "Yes" : "No"),
      searchValue: (row) => (row.purchaseCostIncludesTax ? "yes" : "no"),
    },
    {
      key: "isDisabled",
      label: "Is Disabled",
      render: (value) => (value ? "Yes" : "No"),
      searchValue: (row) => (row.isDisabled ? "yes" : "no"),
    },
    {
      key: "created_by",
      label: "Created By",
      render: (value) => value || "—",
      searchValue: (row) => row.created_by || "",
    },
    {
      key: "company_id",
      label: "Store/Warehouse",
      render: (value) => storeMap[String(value)] ?? "—",
      searchValue: (row) => storeMap[String(row.company_id)] ?? "",
    },
  ];

  const handleDeleteConfirmed = async () => {
    const { id, company_id } = confirmDlg;
    setConfirmDlg({ open: false, id: null, name: "", company_id: null });
    if (await deleteRecords([{ url: `/taxes/${id}`, config: { params: company_id != null ? { company_id } : undefined } }])) fetchTaxData();
  };

  const handleBulkDelete = (keys) => {
    setBulkConfirm({ open: true, keys });
  };

  const handleBulkDeleteConfirmed = async () => {
    const { keys } = bulkConfirm;
    setBulkConfirm({ open: false, keys: [] });
    await deleteRecords(taxData.filter((row) => keys.includes(row.id))
      .map((row) => ({ url: `/taxes/${row.id}`, config: { params: row.company_id != null ? { company_id: row.company_id } : undefined } })));
    setSelectedRows([]);
    fetchTaxData();
  };

  return (
    <Box sx={{ height: "100%", display: "flex", flexDirection: "column", bgcolor: "background.default", color: "text.primary" }}>
      <ConfirmDialog
        open={confirmDlg.open}
        message={deleteQuestion(confirmDlg.name)}
        onConfirm={handleDeleteConfirmed}
        onCancel={() => setConfirmDlg({ open: false, id: null, name: "", company_id: null })}
      />
      <ConfirmDialog
        open={bulkConfirm.open}
        message={deleteManyQuestion(bulkConfirm.keys.length)}
        onConfirm={handleBulkDeleteConfirmed}
        onCancel={() => setBulkConfirm({ open: false, keys: [] })}
      />

      <PageHeader
        title={
          <Breadcrumbs
            items={[
              { label: "Master", onClick: () => navigate("/masters") },
              { label: "Tax" },
            ]}
          />
        }
        onBack={() => navigate(-1)}
        actions={
          <Stack direction="row" spacing={1.5} sx={{ alignItems: "center" }}>
            <Button
              onClick={handleNew}
              className="topbar-action-btn topbar-action-new"
              startIcon={<PlusCircle size={12} />}
              size="small"
            >
              New
            </Button>
            <Typography sx={{ color: "text.secondary" }}>|</Typography>
            <UploadImportButton
              endpoint="/taxes/bulk"
              fieldConfig={TAX_IMPORT_CONFIG}
              onDone={() => {
                if (page === 1) fetchTaxData();
                else setPage(1);
              }}
            />
            <Typography sx={{ color: "text.secondary" }}>|</Typography>
            <ExportBottomSheet
              columns={columns}
              rows={taxData}
              selectedRowKeys={selectedRows}
              onExportRows={async () => {
                const all = await fetchAllRows("/taxes");
                return mapTaxRows(all);
              }}
              fileName="taxes"
              buttonClassName="topbar-action-btn topbar-action-export"
            />
          </Stack>
        }
      />

      <Box sx={masterSearchAreaSx}>
        <MasterSearchPanel>
          <Typography component="h2" sx={{ fontSize: 18, fontWeight: 700, mb: 1.5 }}>
            Tax Search
          </Typography>
          <FilterableDataTable
            rows={taxData}
            columns={columns}
            loading={loading}
            searchPlaceholder="Search in tax fields..."
            searchButtonClassName="glass-btn glass-btn-primary"
            showExport={false}
            enableColumnResize
            tablePreferenceKey="masters.taxes.list"
            onRefresh={() => fetchTaxData()}
            refreshDisabled={loading}
            enableServerSearch
            onServerSearch={handleServerSearch}
                onSortChange={grid.onSortChange}
                serverSortFields={{ name: "name", taxCode: "code" }}
            page={page}
            limit={limit}
            totalPages={pagination.totalPages}
            totalRows={pagination.total}
            pagination={rawPagination}
            enableVirtualization
            onPageChange={setPage}
            onNextCursor={handleTaxNextCursor}
            onPreviousCursor={handleTaxPreviousCursor}
            onFetchGroupSummaries={fetchTaxGroupSummaries}
            onFetchGroupRows={fetchTaxGroupRows}
            onExportRows={fetchEveryTax}
            onLimitChange={(value) => {
              setLimit(value);
              setPage(1);
            }}
            enableSelection
            enableKeyboardNav
            selectedRows={selectedRows}
            onSelectionChange={setSelectedRows}
            onBulkDelete={handleBulkDelete}
            onRowClick={(tax) => navigate(taxEditPath(tax))}
            fillHeight
            renderActions={(tax, { selectedCount } = {}) => (
              <Stack direction="row" spacing={1} sx={{ alignItems: "center" }}>
                <button
                  onClick={() => navigate(taxViewPath(tax))}
                  className="glass-btn glass-btn-primary"
                  title="View"
                >
                  <Eye size={16} />
                </button>
                <button
                  onClick={() => navigate(taxEditPath(tax))}
                  title="Modify"
                  disabled={selectedCount > 1}
                  className="glass-btn glass-btn-primary"
                >
                  <Pencil size={16} />
                </button>
                <button
                  onClick={() => setConfirmDlg({ open: true, id: tax.id, name: tax.name, company_id: tax.company_id })}
                  className="glass-btn glass-btn-danger"
                  title="Delete"
                >
                  <Trash2 size={16} />
                </button>
              </Stack>
            )}
          />
        </MasterSearchPanel>
      </Box>
    </Box>
  );
};

export default Tax;
