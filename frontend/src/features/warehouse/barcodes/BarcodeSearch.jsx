import PageHeader from "@/shared/components/PageHeader";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import { masterSearchAreaSx } from "@/shared/theme/erpUi";
import useSearchGrid, { createSearchGridAdapter } from "@/shared/hooks/useSearchGrid";
import { useCallback, useEffect, useMemo, useState } from "react";
import { Printer } from "lucide-react";
import { useSelector } from "react-redux";
import { useNavigate, useSearchParams } from "react-router-dom";
import api from "@/shared/api/apiClient";
import fetchAllRows from "@/shared/api/fetchAllRows";
import AsyncSearchSelect from "@/shared/components/AsyncSearchSelect";
import Toast from "@/shared/components/Toast";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import { usePrintContext } from "@/features/printing/context/PrintContext";
import {
  DEFAULT_WAREHOUSE_BARCODE_CUSTOMIZATION,
  fetchWarehouseBarcodeCustomization,
} from "./utils/barcodeCustomisation";
import { buildLabelQrSources, buildStickerLabels, printWarehouseBarcodeLabels } from "./BarcodeGeneration";
import PrintAsSelect from "./components/PrintAsSelect";
import StickerPrintDialog from "./components/StickerPrintDialog";
import { Box, Button, IconButton, Link, Stack } from "@mui/material";
import { createGroupFetchers } from "@/shared/utils/serverGrouping";

const formatDate = (value) => {
  if (!value) return "-";
  return new Date(value).toLocaleDateString("en-IN", {
    day: "2-digit",
    month: "2-digit",
    year: "numeric",
  });
};

const formatMoney = (value) => Number(value || 0).toFixed(2);

// The purchase a label came from: a direct purchase, or the inventory entry of an LR.
const purchaseOf = (row) => {
  const direct = row.direct_purchase;
  if (row.direct_purchase_id && direct) {
    return { source: "direct_purchase_id", id: row.direct_purchase_id, invoiceNo: direct.invoice_no, supplier: direct.supplier_name, date: direct.purchase_date };
  }
  const entry = row.inventory_entry;
  if (row.inventory_entry_id && entry) {
    return { source: "inventory_entry_id", id: row.inventory_entry_id, invoiceNo: entry.invoice?.invoice_no || entry.entry_no, supplier: entry.supplier?.name,
      date: entry.invoice?.invoice_date || entry.entry_date };
  }
  return null;
};

const SOURCES = ["direct_purchase_id", "inventory_entry_id", "transport_entry_id", "stock_outward_id"];

const invoiceOption = (row) => ({
  id: `${row.source}:${row.source_id}`,
  invoiceNo: row.invoice_no,
  label: [row.invoice_no, row.supplier_name, row.date ? formatDate(row.date) : "", `${row.labels} sticker${row.labels === 1 ? "" : "s"}`].filter(Boolean).join(" | "),
});

const fetchInvoices = (search) => api.get("/barcodes/invoices", { params: search ? { search } : {} })
  .then((res) => (res.data?.data || []).filter((row) => row.source).map(invoiceOption));

// Each barcode row is one physical sticker, so a reprint renders exactly the stored number/price.
const labelsForRows = (rows, customization, printAs) => rows.flatMap((row) => buildStickerLabels({
  item: { sourceItemId: `reprint-${row.id}`, productName: row.product?.name || row.product_name || "" },
  barcodeRows: [row],
  customization,
  printAs,
}));

const BarcodeSearch = () => {
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();
  const authUser = useSelector((state) => state.auth.user);
  const { printHtml: queuePrintHtml } = usePrintContext();
  const [toast, setToast] = useState({ open: false, type: "info", message: "" });
  const [selectedRows, setSelectedRows] = useState([]);
  const [selectedRowData, setSelectedRowData] = useState([]);
  const [printing, setPrinting] = useState(false);
  const [printAs, setPrintAs] = useState("");
  const [labelCustomization, setLabelCustomization] = useState(DEFAULT_WAREHOUSE_BARCODE_CUSTOMIZATION);
  const showToast = (type, message) => setToast({ open: true, type, message });

  // One invoice, LR or transfer: picked here, or opened from the Warehouse Dashboard for a completed entry.
  const source = SOURCES.find((name) => searchParams.get(name)) || "";
  const sourceId = source ? searchParams.get(source) : "";
  const transportEntryId = source === "transport_entry_id" ? sourceId : "";
  const entryLabel = searchParams.get("label") || sourceId;
  const sourceFilter = useMemo(() => (source ? { [source]: sourceId } : {}), [source, sourceId]);

  const [invoices, setInvoices] = useState([]);
  const [toPrint, setToPrint] = useState(null); // What the print screen shows: { labels, title, jobName, note }
  const [gathering, setGathering] = useState(false);
  useEffect(() => {
    let cancelled = false;
    fetchInvoices().then((rows) => { if (!cancelled) setInvoices(rows); }).catch(() => {});
    return () => { cancelled = true; };
  }, []);
  // What a search found is kept too, so the box can name the invoice that was picked from it.
  const searchInvoices = useCallback(async (search) => {
    const found = await fetchInvoices(search);
    setInvoices((prev) => [...prev, ...found.filter((row) => !prev.some((known) => known.id === row.id))]);
    return found;
  }, []);
  const sourceKey = source ? `${source}:${sourceId}` : "";
  const invoiceOptions = useMemo(() => (!sourceKey || invoices.some((row) => row.id === sourceKey) ? invoices
    : [{ id: sourceKey, invoiceNo: entryLabel, label: `${source === "stock_outward_id" ? "Transfer" : "Entry"}: ${entryLabel}` }, ...invoices]),
  [invoices, sourceKey, source, entryLabel]);

  useEffect(() => {
    let cancelled = false;
    // No "default" placeholder: a non-numeric company_id is rejected by store-context resolution
    // and pops the store chooser. Without an id the API uses the resolved store.
    fetchWarehouseBarcodeCustomization(api, authUser?.company_id || undefined).then((config) => {
      if (!cancelled) setLabelCustomization(config);
    });
    return () => {
      cancelled = true;
    };
  }, [authUser?.company_id]);

  // Picked rows belong to the list they were picked from.
  const showSource = useCallback((name, id, label) => {
    setSelectedRows([]);
    setSelectedRowData([]);
    setSearchParams(name && id ? { [name]: String(id), ...(label ? { label } : {}) } : {});
  }, [setSearchParams]);

  const columns = useMemo(
    () => [
      {
        key: "barcode",
        label: "Barcode No",
        valueGetter: (row) => row.barcode || "-",
      },
      {
        key: "product",
        label: "Product",
        valueGetter: (row) => row.product?.name || row.product_name || "-",
      },
      {
        key: "size",
        label: "Size",
        valueGetter: (row) => row.size || "-",
      },
      {
        key: "design_no",
        label: "Design",
        valueGetter: (row) => row.design_no || "-",
      },
      {
        key: "batch_no",
        label: "Batch No",
        valueGetter: (row) => row.batch_no || "-",
      },
      {
        key: "mrp",
        label: "MRP",
        valueGetter: (row) => Number(row.mrp || 0),
        render: (value) => <div style={{ textAlign: "right" }}>{formatMoney(value)}</div>,
      },
      {
        key: "final_price",
        label: "Final Price",
        valueGetter: (row) => Number(row.final_price || 0),
        render: (value) => <div style={{ textAlign: "right" }}>{formatMoney(value)}</div>,
      },
      {
        key: "supplier",
        label: "Supplier",
        valueGetter: (row) => purchaseOf(row)?.supplier || "-",
      },
      {
        key: "invoice_no",
        label: "Invoice No",
        valueGetter: (row) => purchaseOf(row)?.invoiceNo || "-",
        render: (value, row) => {
          const purchase = purchaseOf(row);
          if (!purchase?.invoiceNo) return value;
          return (
            <Link component="button" type="button" underline="hover" title="Show all stickers of this invoice" sx={{ font: "inherit" }}
              onClick={() => showSource(purchase.source, purchase.id, purchase.invoiceNo)}>
              {value}
            </Link>
          );
        },
      },
      {
        key: "purchase_date",
        label: "Purchase Date",
        valueGetter: (row) => purchaseOf(row)?.date || "",
        render: (value) => formatDate(value),
        searchValue: (row) => formatDate(purchaseOf(row)?.date),
      },
      {
        key: "created_at",
        label: "Generated",
        valueGetter: (row) => row.created_at || "",
        render: (value) => formatDate(value),
        searchValue: (row) => formatDate(row.created_at),
      },
    ],
    [showSource]
  );

  const grid = useSearchGrid({
    adapter: createSearchGridAdapter("/barcodes", undefined, sourceFilter),
    scopeKey: JSON.stringify(sourceFilter),
    onError: err => setToast({ open: true, type: "error", message: err.response?.data?.message || "Failed to load records" }),
  });
  const { rows: results, loading, page, setPage, limit, setLimit, pagination } = grid;
  const fetchBarcodes = grid.refresh;
  const handleServerSearch = grid.onServerSearch;

  // Selection is kept by id across pages; printing needs the row data, so keep the selected rows
  // as they are picked (a row on another page is no longer in results).
  const handleSelectionChange = (ids) => {
    setSelectedRows(ids);
    setSelectedRowData((prev) => {
      const byId = Object.fromEntries([...prev, ...results].map((row) => [row.id, row]));
      return ids.map((id) => byId[id]).filter(Boolean);
    });
  };
  const clearSelection = () => handleSelectionChange([]);

  const openPrintScreen = (rows, title, jobName, note = "") => {
    const labels = labelsForRows(rows, labelCustomization);
    if (labels.length === 0) showToast("error", "The selected rows have no barcode numbers to print.");
    else setToPrint({ labels, title, jobName, note });
  };

  // "Direct" in Customisation prints at once; otherwise the print screen opens first.
  const printRows = async (rows) => {
    if (rows.length === 0 || printing) return;
    const jobName = rows.length === 1 ? `Reprint ${rows[0].barcode}` : `Reprint ${rows.length} barcodes`;
    if (labelCustomization.printMode === "browser") {
      openPrintScreen(rows, rows.length === 1 ? rows[0].barcode : `${rows.length} selected stickers`, jobName);
      return;
    }
    setPrinting(true);
    try {
      const labels = labelsForRows(rows, labelCustomization, printAs);
      if (labels.length === 0) {
        showToast("error", "The selected rows have no barcode numbers to print.");
        return;
      }
      const result = await printWarehouseBarcodeLabels({
        labels,
        qrSources: await buildLabelQrSources(labels),
        customization: labelCustomization,
        storeName: String(authUser?.company_name || "").trim() || "Store",
        queuePrintHtml,
        jobName,
      });
      if (result.message) showToast(result.ok ? "success" : "error", result.message);
      if (result.ok) clearSelection();
    } catch (err) {
      showToast("error", err?.message || "Failed to print barcode stickers.");
    } finally {
      setPrinting(false);
    }
  };

  const chooseInvoice = (key) => {
    const [name, id] = key.split(":");
    showSource(name, id, invoiceOptions.find((row) => row.id === key)?.invoiceNo);
  };

  // Every sticker of the invoice, not only the page on screen, in the order they were made.
  const askToPrintInvoice = async () => {
    setGathering(true);
    try {
      const all = await fetchAllRows("/barcodes", { params: sourceFilter });
      const rows = all.filter((row) => row.is_active !== false).sort((a, b) => a.id - b.id);
      if (rows.length === 0) showToast("warning", all.length ? "Every piece of this invoice was sold or sent back." : "No barcodes were generated for this invoice.");
      else {
        const gone = all.length - rows.length;
        openPrintScreen(rows, `Whole invoice ${entryLabel}`, `Invoice ${entryLabel}`, gone ? `Sold or sent back pieces are left out: ${gone}.` : "");
      }
    } catch (err) {
      showToast("error", err?.response?.data?.message || "The stickers could not be read. Try again.");
    } finally {
      setGathering(false);
    }
  };

  return (
    <Box sx={{ height: "100%", display: "flex", flexDirection: "column", bgcolor: "background.default", color: "text.primary" }} className="master-responsive">
      <PageHeader
        onBack={() => navigate("/warehouse")}
        backLabel="Back"
        title={<>
          <Breadcrumbs
            items={[
              { label: "Warehouse", onClick: () => navigate("/warehouse") },
              { label: "Barcode Search & Reprint" },
            ]}
          />
        </>}
        actions={(
          <Stack direction="row" useFlexGap spacing={1} sx={{ alignItems: "center", flexWrap: "wrap" }}>
            <Box sx={{ width: { xs: "100%", sm: 260 } }}>
              <AsyncSearchSelect name="invoice" value={sourceKey} options={invoiceOptions} onAsyncSearch={searchInvoices}
                onChange={(event) => chooseInvoice(event.target.value)} placeholder="Choose an invoice..." searchPlaceholder="Invoice no or supplier..." />
            </Box>
            <Button variant="contained" size="small" startIcon={<Printer size={15} />} onClick={askToPrintInvoice} disabled={!source || gathering || printing}>
              {gathering ? "Reading..." : "Print whole invoice"}
            </Button>
            <PrintAsSelect value={printAs} onChange={setPrintAs} />
            <Button
              variant="contained"
              size="small"
              startIcon={<Printer size={15} />}
              disabled={selectedRowData.length === 0 || printing}
              onClick={() => printRows(selectedRowData)}
            >
              {printing ? "Printing..." : `Print selected${selectedRowData.length ? ` (${selectedRowData.length})` : ""}`}
            </Button>
          </Stack>
        )}
      />

      <Box sx={masterSearchAreaSx}>
        <SearchGridPanel>
          <FilterableDataTable
            rows={results}
            columns={columns}
            loading={loading}
            loadingText="Loading barcodes..."
            emptyText={transportEntryId
              ? "No barcodes were found for this LR entry. Clear the invoice box and search by barcode or product."
              : source ? "No barcodes were generated for this entry." : "No barcodes found."}
            searchPlaceholder="Search by barcode, batch no, or product..."
            showExport={false}
            enableColumnResize
            tablePreferenceKey="warehouse.barcode_search.list"
            onRefresh={fetchBarcodes}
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
            paginationMode="server"
            {...createGroupFetchers("/barcodes", { product: "product_name" }, undefined, { inline: true, baseParams: sourceFilter })}
            fillHeight
            enableSelection
            selectedRows={selectedRows}
            onSelectionChange={handleSelectionChange}
            getRowSelectionLabel={(row) => `Select barcode ${row.barcode}`}
            renderActions={(row) => (
              <Box sx={{ display: "flex", alignItems: "center", justifyContent: "center" }}>
                <IconButton
                  type="button"
                  onClick={() => printRows([row])}
                  title={`Reprint ${row.barcode}`}
                  aria-label={`Reprint ${row.barcode}`}
                  disabled={printing}
                  className="glass-btn glass-btn-primary"
                  sx={{ borderRadius: "3.5px", p: 0.75 }}
                >
                  <Printer size={14} />
                </IconButton>
              </Box>
            )}
          />
        </SearchGridPanel>
      </Box>

      {toPrint && (
        <StickerPrintDialog {...toPrint} customization={labelCustomization} storeName={String(authUser?.company_name || "").trim() || "Store"} printAs={printAs}
          onClose={() => setToPrint(null)}
          onPrinted={(message) => {
            setToPrint(null);
            clearSelection();
            if (message) showToast("success", message);
          }} />
      )}

      <Toast
        open={toast.open}
        type={toast.type}
        message={toast.message}
        onClose={() => setToast((prev) => ({ ...prev, open: false }))}
      />
    </Box>
  );
};

export default BarcodeSearch;
