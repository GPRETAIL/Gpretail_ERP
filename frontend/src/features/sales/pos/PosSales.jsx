import { TYPE } from "@/shared/theme/typeScale";
import BillingDateBanner from "@/features/sales/pos/components/BillingDateBanner";
import useBillingGate from "@/features/sales/pos/hooks/useBillingGate";
import CashNotOpenedDialog from "@/features/sales/pos/components/CashNotOpenedDialog";
import CashNotOpenedBanner from "@/features/sales/pos/components/CashNotOpenedBanner";
import LoyaltyRedeemPanel from "@/features/sales/pos/components/LoyaltyRedeemPanel";
import GiftCreditPanel from "@/features/sales/pos/components/GiftCreditPanel";
import HeldBillsDialog from "@/features/sales/pos/components/HeldBillsDialog";
import BillingShortcutsHelp from "@/features/sales/pos/components/BillingShortcutsHelp";
import { addHeldBill, heldBillLabel, heldBillsKey, loadHeldBills, makeHeldBill, removeHeldBill, saveHeldBills } from "@/features/sales/pos/utils/heldBills";
import { loyaltyRedeemPayload } from "@/features/sales/pos/utils/loyaltyRedeem";
import { lastScannedLineId, parseQuantityShortcut } from "@/features/sales/pos/utils/quantityShortcut";
import { giftCreditPayload, giftCreditTotal } from "@/features/sales/pos/utils/giftCredit";
import LiveDateTime from "@/shared/components/LiveDateTime";
import useBillingDate from "@/features/sales/pos/hooks/useBillingDate";
import ApprovalDialog from "@/features/sales/approvals/components/ApprovalDialog";
import useStockRules, { noStockRowSx, shortQtyByStock } from "@/shared/hooks/useStockRules";
import NoStockChip from "@/shared/components/NoStockChip";
import { approvalRequirementFrom, isApprovalRequired, withApprovalTokens } from "@/features/sales/approvals/utils/approvals";
import { runPosCheckout } from "./utils/posCheckout";
import { prepareCheckoutAttempt } from "./utils/posCheckoutAttempt";
import { mapPosStockRow, posStockOptions, mergePosStockRows } from "./utils/posStockCatalog";
import usePosOffline from "./offline/usePosOffline";
import PosOfflineStatus from "./offline/PosOfflineStatus";
import {
  buildOfflineSale, discardOfflineBill, getOfflinePack, isNetworkFailure, lookupOfflineItem, mintOfflineNumber,
  offlineBlockReason, queueOfflineBill, reduceOfflineStock, retryOfflineBill, searchOfflineItems,
} from "./offline/posOffline";
import AsyncSearchSelect from "@/shared/components/AsyncSearchSelect";
import PageHeader from "@/shared/components/PageHeader";
import useCounterAssignmentPrompt from "./hooks/useCounterAssignmentPrompt";
import useStoreDisplayName from "@/shared/hooks/useStoreDisplayName";
import { masterSearchAreaSx } from "@/shared/theme/erpUi";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import useSearchGrid, { createSearchGridAdapter } from "@/shared/hooks/useSearchGrid";
import React, { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Clock3, FileText, Gift, Pause, Pencil, PlusCircle, Printer, Save, Search, Trash2, UserRound } from "lucide-react";
import { toast } from "react-toastify";
import useBillReprint from "@/features/sales/bill-reprint/hooks/useBillReprint";
import { reprintErrorMessage, reprintLastBill } from "@/features/sales/bill-reprint/utils/reprintRules";
import { useNavigate } from "react-router-dom";
import { useSelector } from "react-redux";
import api from "@/shared/api/apiClient";
import fetchAllRows from "@/shared/api/fetchAllRows";
import { fetchReceiptCompanyInfo, requireReceiptStoreName, getReceiptCompanyId } from "@/features/printing/utils/receiptCompanyInfo";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import { createGroupFetchers } from "@/shared/utils/serverGrouping";
import UploadImportButton from "@/shared/components/UploadImportButton";
import CounterAssignmentDialog from "./components/CounterAssignmentDialog";
import { DiscountDialog, PaymentDialog, QuickCustomerDialog, SalesManDialog } from "./components/PosSalesDialogs";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import { usePrintContext } from "@/features/printing/context/PrintContext";
import { usePosFocusMode, useReportUnsavedBill } from "@/shared/layout/posFocus";
import { Box, Stack, Typography, TextField, MenuItem, IconButton, Button, Checkbox, alpha } from "@mui/material";
import { downloadHtmlAsPdf } from "@/features/printing/utils/htmlToPdf";
import { buildPosSaleReceiptHtml } from "@/features/printing/utils/posReceiptHtml";

import { openNativeSelect } from "@/shared/utils/enterToNextField";
import {
  canDeleteLatestPosDocument,
  formatLatestPosDocumentNumber,
  getLatestPosDocumentDeletePath,
  loadLatestPosDocument,
} from "./utils/posLatestDocument";
import { repriceLines, specialPrice, useCustomerPrices } from "./utils/customerPrices";
import { assignSalesperson, cachedSalespeople, cacheSalespeople, findSalesperson, linesWithoutSalesperson } from "./utils/posSalesperson";
import {
  buildSalesReceiptGeneralLayout as _buildSalesReceiptGeneralLayout,
  buildSalesReceiptTaxRows as _buildSalesReceiptTaxRows,
  buildPaymentQrMarkup,
  buildReceiptCodeMarkupAsync,
  buildReceiptCodeMarkupSync as _buildReceiptCodeMarkupSync,
  DEFAULT_SALES_RECEIPT_MESSAGE,
  buildReceiptFormatCss as _buildReceiptFormatCss,
  getVisibleSalesReceiptProductColumns as _getVisibleSalesReceiptProductColumns,
  getVisibleSalesReceiptTaxColumns as _getVisibleSalesReceiptTaxColumns,
  getSalesReceiptFontCss as _getSalesReceiptFontCss,
  getSalesReceiptRateWithTax as _getSalesReceiptRateWithTax,
  getPosBillBarcodeValue,
  getSalesReceiptPaperSize,
  getSalesReceiptWidthCss as _getSalesReceiptWidthCss,
  loadSalesReceiptCustomization,
  giftCreditRedeemOn,
  fetchSalesReceiptCustomization,
  RECEIPT_QR_CODE_DISPLAY_PX,
  shouldShowSalesReceiptDiscountColumn as _shouldShowSalesReceiptDiscountColumn,
  wrapSalesReceiptText as _wrapSalesReceiptText,
} from "@/features/sales/customisation/utils/salesReceiptCustomisation";

// Matches config('pagination.resources.pos_sales.groupable_columns') on the backend.

// Matches config('pagination.resources.pos_sales.groupable_columns') on the backend.
const { onFetchGroupSummaries: fetchPosSaleGroupSummaries, onFetchGroupRows: fetchPosSaleGroupRows } =
  createGroupFetchers("/pos-sales", { customer_name: "customer_id", user_name: "user_id" });

import {
  POS_SALE_IMPORT_CONFIG,
  isFullMobileNumber,
  mapCustomerRow,
  shouldAutoLookupCustomer,
  normalize,
  toNum,
  round2,
  clampReceiptCopies,
  browserPrintHtml,
  computePaymentTotalsFromForm,
  formatMoney,
  formatSaleBillNo,
  formatReturnNo,
  WALKING_CUSTOMER_NAME,
  RECEIPT_LOGO_TEXT,
  getSaleReceiptPaymentMethod,
  getAppliedReturnItemTotal,
  POS_TABLE_COLS,
  POS_TABLE_MIN_WIDTH,
  posSalesColCellSx,
  sellableStockRows,
  posSalesFilterInputSx,
  POS_ADDNL_TYPE_GROUPS,
  POS_ADDNL_TYPE_LABELS,
  POS_ADDNL_DISCOUNT_TYPES,
  createDefaultLineFilters,
  blankCustomer,
  blankPaymentForm,
  createBlankPosAddnlLine,
  blankQuickCustomer,
  formatEditableDecimal,
  quickCustomerFieldOrder,
  lineAmounts,
} from "./utils/posSalesUtils";
import {
  TextInput,
  SelectInput,
} from "./components/PosSalesFormFields";

// The empty-cart message grows with the screen, from the company's body text size on a phone to about 6px larger on a big monitor.
const EMPTY_CART_FONT = { xs: TYPE.body, md: `calc(${TYPE.body} + 2px)`, lg: `calc(${TYPE.body} + 4px)`, xl: `calc(${TYPE.body} + 6px)` };

const PosSales = () => {
  const navigate = useNavigate();
  // The date bills go on (after cash closing, or set by hand), shown in the date panel.
  const { state: billingDate } = useBillingDate();
  const authUser = useSelector((state) => state.auth.user);
  const { connected: _printerConnected, printHtml: queuePrintHtml } = usePrintContext();
  const barcodeInputRef = useRef(null);
  const quickCustomerFieldRefs = useRef({});
  const resolvedExportCompanyName = useStoreDisplayName(authUser);

  // Pops automatically once per login if this user has no counter assigned yet -- previously they'd
  // only discover this was required when a sale failed to save.
  const [counterAssignmentOpen, setCounterAssignmentOpen] = useCounterAssignmentPrompt(authUser);
  // A bill needs the counter and (Sales Customisation) its cash opened: popups on load and on a refused save.
  const billingGate = useBillingGate({ onCounterRequired: () => setCounterAssignmentOpen(true) });
  // Over-limit discount: holds the server's APPROVAL_REQUIRED details plus how to retry the save.
  const [approvalRequirement, setApprovalRequirement] = useState(null);
  // Keeps billing paid sales when the server can't be reached (see posOffline.js).
  const posOffline = usePosOffline({ userId: authUser?.id, storeId: sessionStorage.getItem("activeStoreId") || authUser?.store_id });


  const [billNo, setBillNo] = useState(1);
  const [existingCustomerId, setExistingCustomerId] = useState("");
  const [newCustomer, setNewCustomer] = useState({ ...blankCustomer });
  const [customers, setCustomers] = useState([]);
  const [customerConfigOptions, setCustomerConfigOptions] = useState({
    cities: [],
    states: [],
    customerCategories: [],
    areas: [],
  });
  const [quickCustomerDialogOpen, setQuickCustomerDialogOpen] = useState(false);
  const [quickCustomer, setQuickCustomer] = useState({ ...blankQuickCustomer });
  const [quickCustomerSearchResults, setQuickCustomerSearchResults] = useState([]);
  const [quickCustomerSelectedId, setQuickCustomerSelectedId] = useState("");
  const [quickCustomerSaving, setQuickCustomerSaving] = useState(false);
  const [discountDialogOpen, setDiscountDialogOpen] = useState(false);
  const [discountPercentInput, setDiscountPercentInput] = useState("");
  const [discountValueInput, setDiscountValueInput] = useState("");
  const [discountSelectedLineIds, setDiscountSelectedLineIds] = useState([]);
  const [discountRowDrafts, setDiscountRowDrafts] = useState({});
  const [creditEnabled, setCreditEnabled] = useState(false);
  const [creditRemarks, setCreditRemarks] = useState("");
  const [igstEnabled, setIgstEnabled] = useState(false);
  const [addnlEnabled, setAddnlEnabled] = useState(false);
  const [placeOfSupplyStateId, setPlaceOfSupplyStateId] = useState("");
  const [posAddnlLines, setPosAddnlLines] = useState([]);
  const [stockRows, setStockRows] = useState([]);
  // Warehouse Customisation's "sell without stock": when on, a line may exceed the stock on hand.
  const { allowSaleWithoutStock } = useStockRules();
  const [productOptions, setProductOptions] = useState([]);
  const [addBarcode, setAddBarcode] = useState("");
  const [addProductKey, setAddProductKey] = useState("");
  const [addQty, setAddQty] = useState("1");
  const [cart, setCart] = useState([]);
  const posFocus = usePosFocusMode();
  useReportUnsavedBill(cart);
  const [appliedReturn, setAppliedReturn] = useState(null);
  const [applyingReturn, setApplyingReturn] = useState(false);

  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [pendingScans, setPendingScans] = useState(0);
  const [showSearchPage, setShowSearchPage] = useState(false);
  const searchGrid = useSearchGrid({
    adapter: createSearchGridAdapter("/pos-sales"), enabled: showSearchPage,
    onError: err => toast.error(err.response?.data?.message || "Failed to load records"),
  });
  const loadSearchGrid = searchGrid.load;
  const { rows: searchResults, loading: searching, page: searchPage, setPage: setSearchPage, limit: searchLimit, setLimit: setSearchLimit, pagination: searchPagination } = searchGrid;
  const [searchFilters, setSearchFilters] = useState({
    search: "",
    billNo: "",
    customerName: "",
    product: "",
    barcode: "",
  });
  const [lineFilterDraft, setLineFilterDraft] = useState(createDefaultLineFilters);
  const [lineFilters, setLineFilters] = useState(createDefaultLineFilters);
  const [editingLineId, setEditingLineId] = useState(null);
  const [salesManDialog, setSalesManDialog] = useState({ open: false, lineId: null, value: "" });
  const [paymentDialogOpen, setPaymentDialogOpen] = useState(false);
  const [paymentForm, setPaymentForm] = useState({ ...blankPaymentForm });
  const [posCheckoutPrefs, setPosCheckoutPrefs] = useState({
    saleSaveAs: "paid_settled",
    paymentDialogVisible: true,
    receiptPrintCopies: 1,
    salespersonScan: false,
  });
  // Salesperson field (Sales Customisation): after each product, the salesperson's employee sticker is scanned.
  const [salespeople, setSalespeople] = useState([]);
  const [salespersonValue, setSalespersonValue] = useState("");
  const [awaitingSalespersonId, setAwaitingSalespersonId] = useState(null);
  const awaitingSalespersonRef = useRef(null);
  const pendingSalespersonRef = useRef(null);
  const lastLineIdRef = useRef(null); // the line scanned last: what the "*10" shortcut changes
  const salespersonInputRef = useRef(null);
  const [latestPosDocument, setLatestPosDocument] = useState(null);
  const [deletingLatestDocument, setDeletingLatestDocument] = useState(false);
  const [downloadingPosPdf, setDownloadingPosPdf] = useState(false);
  const [cardTypes, setCardTypes] = useState([]);
  const [upiProviders, setUpiProviders] = useState([]);
  const cardTypeSelectRef = useRef(null);
  const upiProviderSelectRef = useRef(null);
  const skipCardTypeSaveOnNextEnterRef = useRef(false);
  const skipUpiProviderSaveOnNextEnterRef = useRef(false);
  const searchFiltersRef = useRef(searchFilters);

  const resolvePosSearchFilters = useCallback((overrideFilters = null) => {
    const baseFilters = searchFiltersRef.current;
    if (!overrideFilters || typeof overrideFilters !== "object") return baseFilters;

    const hasKnownKeys = ["search", "billNo", "customerName", "product", "barcode"].some((key) =>
      Object.prototype.hasOwnProperty.call(overrideFilters, key)
    );

    if (!hasKnownKeys) return baseFilters;

    return {
      ...baseFilters,
      ...overrideFilters,
    };
  }, []);

  const posSearchColumns = useMemo(
    () => [
      {
        key: "bill_no",
        label: "Bill No",
        valueGetter: (row) => row.bill_no || row.id || "-",
      },
      {
        key: "sale_at",
        label: "Date",
        valueGetter: (row) => row.sale_date || "",
        render: (value) => (value ? new Date(value).toLocaleString() : "-"),
        searchValue: (row) => (row.sale_date ? new Date(row.sale_date).toLocaleString() : ""),
      },
      {
        key: "customer_name",
        label: "Customer",
        valueGetter: (row) => row.customer?.name || row.customer_name || "Walk-in Customer", // No customer picked: a walk-in.
      },
      {
        key: "user_name",
        label: "User",
        valueGetter: (row) => row.user?.name || "-",
      },
      {
        key: "counter_name",
        label: "Counter",
        valueGetter: (row) => row.counter_name || "-",
      },
      {
        key: "barcodes",
        label: "Barcode",
        valueGetter: (row) =>
          (row.items || [])
            .map((item) => item.barcode?.barcode || item.product?.barcode || "-")
            .join(", "),
        render: (_, row) => {
          const items = row.items || [];
          const barcodeText = items
            .slice(0, 2)
            .map((item) => item.barcode?.barcode || item.product?.barcode || "-")
            .join(", ");
          const extra = items.length > 2 ? ` +${items.length - 2} more` : "";
          return `${barcodeText || "-"}${extra}`;
        },
      },
      {
        key: "products",
        label: "Products",
        valueGetter: (row) =>
          (row.items || [])
            .map((item) => item.product?.name || item.barcode?.product_name || "-")
            .join(", "),
        render: (_, row) => {
          const items = row.items || [];
          const productText = items
            .slice(0, 2)
            .map((item) => item.product?.name || item.barcode?.product_name || "-")
            .join(", ");
          const extra = items.length > 2 ? ` +${items.length - 2} more` : "";
          return `${productText || "-"}${extra}`;
        },
      },
      {
        key: "total_qty",
        label: "Total Qty",
        valueGetter: (row) => toNum(row.total_qty || 0),
        render: (value) => <Box sx={{ textAlign: "center" }}>{toNum(value || 0)}</Box>,
      },
      {
        key: "amount",
        label: "Amount",
        valueGetter: (row) => toNum(row.amount || 0),
        render: (value) => <Box sx={{ textAlign: "right" }}>{formatMoney(value || 0)}</Box>,
      },
    ],
    []
  );




  const resolveExportCompanyTitle = useCallback((sourceRows = []) => {
    const uniqueNames = Array.from(
      new Set(
        (Array.isArray(sourceRows) ? sourceRows : [])
          .map((row) =>
            String(
              row?.company_name
              || row?.company?.name
              || row?.company
              || row?.store_name
              || ""
            ).trim()
          )
          .filter((value) => value && value !== "-")
      )
    );
    if (uniqueNames.length === 1) return uniqueNames[0];
    if (resolvedExportCompanyName) return resolvedExportCompanyName;
    if (uniqueNames.length > 0) return uniqueNames[0];
    return authUser?.company_id ? `Company ${authUser.company_id}` : "Company";
  }, [authUser, resolvedExportCompanyName]);

  useEffect(() => {
    void fetchReceiptCompanyInfo(getReceiptCompanyId(null, authUser));
  }, [authUser]);

  const loadNextBillNo = useCallback(async () => {
    try {
      const res = await api.get("/pos-sales/next-bill-no");
      setBillNo(res.data?.data?.billNo || res.data?.data?.bill_no || "");
    } catch {
      setBillNo(1);
    }
  }, []);

  const loadMasterData = useCallback(async () => {
    try {
      const cfg = (type) =>
        api
          .get(`/configurations/${type}`)
          .then((res) =>
            (res.data?.data || []).map((row) => ({
              value: String(row.id),
              label: row.name,
            }))
          )
          .catch(() => []);

      const [customersRes, stockProductsRes, cities, states, customerCategories, areas] =
        await Promise.all([
          // Was {all:true} (capped 2000, unconditional on every page load). Customer now has real
          // async search (handleAsyncCustomerSearch below) covering the ~1,000,000-row real table,
          // so this only needs to seed a small initial/instant-match cache.
          api.get("/customers", { params: { limit: 300 } }).catch(() => ({ data: { data: [] } })),
          api.get("/pos-sales/stock-products").catch(() => ({ data: { data: [] } })),

          cfg("city"),
          cfg("state"),
          cfg("customer_category"),
          cfg("sale_area"),
        ]);

      const customerRows = customersRes.data?.data || [];
      const areaMap = new Map(areas.map((row) => [String(row.value), row.label]));
      setCustomers(customerRows.map((row) => mapCustomerRow(row, areaMap)));
      setCustomerConfigOptions({ cities, states, customerCategories, areas });

      const stock = (stockProductsRes.data?.data || []).map(mapPosStockRow);
      setStockRows(stock);
      setProductOptions(posStockOptions(stock));
    } catch {
      toast.error("Failed to load POS sales data");
    }
  }, []);

  const { scope: offlineScope, markOffline } = posOffline;
  // Offline with a downloaded catalog: look items up on the till instead of waiting on the server.
  const isOffline = posOffline.offline && Boolean(posOffline.pack?.catalogAt);
  const searchStockProducts = useCallback(async search => {
    let found;
    try {
      if (isOffline) throw Object.assign(new Error("offline"), { offlineMode: true });
      found = (await api.get("/pos-sales/stock-products", { params: { search } })).data?.data || [];
    } catch (error) {
      if (!offlineScope || !(error.offlineMode || isNetworkFailure(error))) throw error;
      markOffline();
      found = await searchOfflineItems(offlineScope, search);
    }
    // The offline catalog keeps items whose stock has since run out; offer them only when the store sells without stock.
    const rows = sellableStockRows(found.map(mapPosStockRow), allowSaleWithoutStock);
    setStockRows(previous => mergePosStockRows(previous, rows));
    setProductOptions(previous => Array.from(new Map([...previous, ...posStockOptions(rows)].map(row => [row.value, row])).values()));
    return posStockOptions(rows);
  }, [isOffline, offlineScope, markOffline, allowSaleWithoutStock]);

  const loadPaymentOptions = useCallback(async () => {
    try {
      const mapRows = (rows) =>
        (rows || []).map((row) => ({
          value: String(row.id),
          label: String(row.name || "").trim(),
        }));

      const [cardRes, upiRes] = await Promise.all([
        api.get("/configurations/card_types").catch(() => ({ data: { data: [] } })),
        api.get("/configurations/upi_provider").catch(() => ({ data: { data: [] } })),
      ]);

      setCardTypes(mapRows(cardRes.data?.data));
      setUpiProviders(mapRows(upiRes.data?.data));
    } catch {
      toast.error("Failed to load card/UPI configuration");
    }
  }, []);

  const refreshLatestPosDocument = useCallback(async () => {
    try {
      const latest = await loadLatestPosDocument();
      setLatestPosDocument(latest || null);
    } catch {
      setLatestPosDocument(null);
    }
  }, []);

  useEffect(() => {
    let mounted = true;
    (async () => {
      setLoading(true);
      await Promise.all([loadMasterData(), loadNextBillNo(), loadPaymentOptions(), refreshLatestPosDocument()]);
      if (mounted) setLoading(false);
    })();
    return () => {
      mounted = false;
    };
  }, [loadMasterData, loadNextBillNo, loadPaymentOptions, refreshLatestPosDocument]);

  useEffect(() => {
    const cid = authUser?.company_id;
    if (!cid) return undefined;

    let cancelled = false;
    fetchSalesReceiptCustomization(api, cid, { fallbackToLocal: false })
      .then((customization) => {
        if (cancelled) return;
        setPosCheckoutPrefs({
          saleSaveAs: customization.saleSaveAs || "paid_settled",
          paymentDialogVisible: customization.posPaymentDialogVisible !== false,
          receiptPrintCopies: clampReceiptCopies(customization.posReceiptPrintCopies),
          salespersonScan: customization.posSalespersonScan === true,
        });
      })
      .catch(() => {});

    return () => {
      cancelled = true;
    };
  }, [authUser?.company_id]);

  const selectedCustomer = useMemo(
    () => customers.find((row) => row.value === existingCustomerId) || null,
    [customers, existingCustomerId]
  );
  // The picked customer's special prices go on the bill, and come off again when the customer is cleared.
  const customerPrices = useCustomerPrices(existingCustomerId);
  // Re-priced while rendering when the prices change (React's way to adjust state to a new input).
  const [pricedWith, setPricedWith] = useState(customerPrices);
  if (pricedWith !== customerPrices) {
    setPricedWith(customerPrices);
    setCart((prev) => repriceLines(prev, customerPrices));
  }
  const selectedQuickCustomerSearchRow = useMemo(
    () => quickCustomerSearchResults.find((row) => row.value === quickCustomerSelectedId) || null,
    [quickCustomerSearchResults, quickCustomerSelectedId]
  );

  useEffect(() => {
    if (!quickCustomerDialogOpen) return;
    const timer = setTimeout(() => {
      quickCustomerFieldRefs.current.mobileNo?.focus();
    }, 0);
    return () => clearTimeout(timer);
  }, [quickCustomerDialogOpen]);

  const applyCustomerPanelRow = useCallback((row) => {
    if (!row) return;
    setExistingCustomerId(String(row.value));
    setNewCustomer((prev) => ({
      ...prev,
      mobileNo: row.mobileNo || "",
      name: row.name || "",
      dateOfBirth: row.dateOfBirth || "",
      billingName: row.billingName || "",
      cardNo: row.cardNo || "",
      gstId: row.gstId || row.gstNo || "",
      address: row.address || "",
      cityId: row.cityId || "",
      stateId: row.stateId || "",
      customerCategoryId: row.customerCategoryId || "",
      emailId: row.emailId || "",
      areaId: row.areaId || "",
      sectionReligion: row.sectionReligion || "",
      active: true,
    }));
  }, []);

  // customers is only ever seeded with a small batch (see loadMasterData above) -- this hits
  // /customers' own ?search= endpoint for anything beyond that, and merges any new matches into
  // the cache so a customer found once stays instantly findable for the rest of the session.
  const handleAsyncCustomerSearch = useCallback(async (query) => {
    const trimmed = String(query || "").trim();
    if (!trimmed) return [];
    try {
      const res = await api.get("/customers", { params: { search: trimmed, limit: 20 } });
      const rows = res.data?.data || [];
      const areaMap = new Map(customerConfigOptions.areas.map((row) => [String(row.value), row.label]));
      const mapped = rows.map((row) => mapCustomerRow(row, areaMap));
      if (mapped.length) {
        setCustomers((prev) => {
          const existingIds = new Set(prev.map((c) => c.id));
          const newOnes = mapped.filter((c) => !existingIds.has(c.id));
          return newOnes.length ? [...prev, ...newOnes] : prev;
        });
      }
      return mapped;
    } catch {
      return [];
    }
  }, [customerConfigOptions.areas]);

  const usedQtyByBarcode = useMemo(() => {
    const map = new Map();
    cart.forEach((line) => {
      map.set(line.stockId, (map.get(line.stockId) || 0) + toNum(line.qty, 0));
    });
    return map;
  }, [cart]);

  const selectedStockHint = useMemo(() => {
    const byBarcode = normalize(addBarcode);
    if (byBarcode) {
      if (byBarcode.startsWith("rr/")) {
        return "Press Enter to apply this POS return note as negative amount";
      }
      const row = stockRows.find((s) => normalize(s.barcode) === byBarcode);
      if (!row) return "Barcode not found in current stock";
      const remaining = row.qty - (usedQtyByBarcode.get(row.id) || 0);
      return `Available stock for ${row.barcode}: ${Math.max(remaining, 0)} pcs`;
    }

    const byProduct = normalize(addProductKey);
    if (byProduct) {
      const total = stockRows
        .filter((s) => s.id === byProduct)
        .reduce((sum, s) => sum + Math.max(0, s.qty - (usedQtyByBarcode.get(s.id) || 0)), 0);
      return `Available stock for selected product: ${total} pcs`;
    }

    return "";
  }, [addBarcode, addProductKey, stockRows, usedQtyByBarcode]);

  // Lines selling more than is in stock (possible only with "sell without stock" on); highlighted in the cart.
  const shortByStock = useMemo(
    () => shortQtyByStock(cart, (stockId) => stockRows.find((row) => row.id === stockId)?.qty),
    [cart, stockRows]
  );

  const cartWithTotals = useMemo(
    () =>
      cart.map((line) => {
        const qty = Math.max(0, toNum(line.qty, 0));
        const price = Math.max(0, toNum(line.price, 0));
        const tax = Math.max(0, toNum(line.tax, 0));
        // Discount first, then tax on what is left, each rounded to the paisa: the same sum the server saves.
        const { gross: subtotal, discount, taxAmount, total } = lineAmounts({ qty, price, discount: line.discount, tax });
        const lineAmount = subtotal; // The price before discount and tax: what the discount pop-up works on.
        const gross = Math.max(0, toNum(line.cost, 0)) * qty;
        return { ...line, subtotal, taxAmount, lineAmount, total, gross, discount };
      }),
    [cart]
  );
  const appliedReturnDisplayLines = useMemo(() => {
    const returnItems = appliedReturn?.items || [];
    const returnLabel =
      appliedReturn?.displayReturnNo
      || (appliedReturn?.returnNo ? formatReturnNo(appliedReturn.returnNo) : "Applied Return");

    return returnItems.map((item, index) => {
      const qty = Math.max(0, toNum(item?.qty, 0));
      const price = Math.max(0, toNum(item?.price ?? item?.rate, 0));
      const tax = Math.max(0, toNum(item?.tax ?? item?.taxPerc, 0));
      const discount = Math.max(0, toNum(item?.discount, 0));
      const total = getAppliedReturnItemTotal(item);

      return {
        lineId: `applied-return-${appliedReturn?.id || "draft"}-${index}`,
        stockId: `applied-return-${appliedReturn?.id || "draft"}-${index}`,
        barcode: item?.barcode || item?.barcodeRef?.barcode || "",
        productName: item?.product_name || item?.productName || item?.barcode || "-",
        qty: -qty,
        price,
        tax,
        taxName: item?.tax_name || item?.taxName || "",
        taxType: item?.tax_type || item?.taxType || "",
        cost: -total,
        discount,
        discountSource: null,
        salesManId: "",
        salesManName: returnLabel,
        sellingMode: "Piece",
        subtotal: round2(-(qty * price)),
        taxAmount: round2(-((qty * price * tax) / 100)),
        lineAmount: round2(-(qty * price)),
        total: -total,
        gross: -total,
        isReturnDisplayLine: true,
      };
    });
  }, [appliedReturn]);
  const displayCartLines = useMemo(
    () => [...appliedReturnDisplayLines, ...cartWithTotals],
    [appliedReturnDisplayLines, cartWithTotals]
  );
  // Quantity on the bill and how many lines it has, shown beside the + button and in the summary.
  const cartQtyTotal = displayCartLines.reduce((sum, line) => sum + toNum(line.qty, 0), 0);
  const cartQtyLabel = Number.isInteger(cartQtyTotal) ? String(cartQtyTotal) : cartQtyTotal.toFixed(2);

  // While an item waits for its salesperson, the cursor goes to the Salesperson field instead.
  const focusBarcodeInput = useCallback(() => {
    setTimeout(() => (awaitingSalespersonRef.current && salespersonInputRef.current ? salespersonInputRef.current : barcodeInputRef.current)?.focus(), 0);
  }, []);
  const setAwaitingSalesperson = useCallback((lineId) => {
    awaitingSalespersonRef.current = lineId;
    setAwaitingSalespersonId(lineId);
  }, []);

  // The store's salespeople, loaded once (and kept for offline billing) when the Salesperson field is on.
  useEffect(() => {
    if (!posCheckoutPrefs.salespersonScan) return undefined;
    let alive = true;
    const storeKey = authUser?.store_id;
    api.get("/pos-sales/salespeople")
      .then((res) => {
        if (!alive) return;
        const people = res.data?.data || [];
        setSalespeople(people);
        cacheSalespeople(storeKey, people);
      })
      .catch(() => alive && setSalespeople(cachedSalespeople(storeKey)));
    return () => { alive = false; };
  }, [posCheckoutPrefs.salespersonScan, authUser?.store_id]);
  const discountDialogSelectedSet = useMemo(
    () => new Set(discountSelectedLineIds),
    [discountSelectedLineIds]
  );
  const discountDialogRows = useMemo(
    () =>
      cartWithTotals.map((line) => {
        const lineAmount = round2(toNum(line.lineAmount, 0));
        const appliedPercent = lineAmount > 0 ? round2((toNum(line.discount, 0) / lineAmount) * 100) : 0;
        const draft = discountRowDrafts[line.lineId] || {};
        const previewPercent = Math.min(100, Math.max(0, toNum(draft.percentInput, appliedPercent)));
        const previewDiscountValue = Math.min(
          lineAmount,
          Math.max(0, toNum(draft.valueInput, toNum(line.discount, 0)))
        );
        const previewNetAmount = round2(Math.max(lineAmount - previewDiscountValue, 0));

        return {
          ...line,
          lineAmount,
          appliedPercent,
          percentInput: draft.percentInput ?? formatEditableDecimal(appliedPercent),
          valueInput: draft.valueInput ?? formatEditableDecimal(toNum(line.discount, 0)),
          previewPercent,
          previewDiscountValue,
          previewNetAmount,
        };
      }),
    [cartWithTotals, discountRowDrafts]
  );
  const discountDialogTotals = useMemo(() => {
    const selectedAmount = discountDialogRows.reduce(
      (sum, line) => sum + (discountDialogSelectedSet.has(line.lineId) ? line.lineAmount : 0),
      0
    );
    const previewDiscountValue = discountDialogRows.reduce(
      (sum, line) => sum + line.previewDiscountValue,
      0
    );

    return {
      selectedAmount: round2(selectedAmount),
      previewDiscountValue: round2(previewDiscountValue),
    };
  }, [discountDialogRows, discountDialogSelectedSet]);
  const posAddnlRows = useMemo(
    () =>
      posAddnlLines.map((line) => {
        const taxPerc = Math.max(0, toNum(line.taxPerc, 0));
        const cost = Math.max(0, toNum(line.cost, 0));
        const taxAmount = round2((cost * taxPerc) / 100);
        const amount = round2(cost + taxAmount);
        const isDiscountType = POS_ADDNL_DISCOUNT_TYPES.has(line.typeValue);
        const sign = isDiscountType ? -1 : 1;
        return {
          ...line,
          typeLabel: POS_ADDNL_TYPE_LABELS.get(line.typeValue) || "",
          taxPerc,
          costValue: cost,
          taxAmount,
          amount,
          signedCost: round2(cost * sign),
          signedTaxAmount: round2(taxAmount * sign),
          signedAmount: round2(amount * sign),
          isDiscountType,
        };
      }),
    [posAddnlLines]
  );
  const posAddnlSummary = useMemo(
    () =>
      posAddnlRows.reduce(
        (acc, line) => ({
          cost: round2(acc.cost + line.signedCost),
          tax: round2(acc.tax + line.signedTaxAmount),
          amount: round2(acc.amount + line.signedAmount),
        }),
        { cost: 0, tax: 0, amount: 0 }
      ),
    [posAddnlRows]
  );
  const summary = useMemo(() => {
    const subTotal = cartWithTotals.reduce((sum, line) => sum + line.subtotal, 0) + posAddnlSummary.cost;
    const taxAmount = cartWithTotals.reduce((sum, line) => sum + line.taxAmount, 0) + posAddnlSummary.tax;
    const billsAmount = cartWithTotals.reduce((sum, line) => sum + line.total, 0) + posAddnlSummary.amount;
    const saleAmount = cartWithTotals.reduce((sum, line) => sum + line.total, 0) + posAddnlSummary.amount;
    const availableReturnAmount = Math.max(0, Math.abs(toNum(appliedReturn?.amount, 0)));
    const returnAppliedAmount = round2(Math.min(saleAmount, availableReturnAmount));
    const refundDue = round2(Math.max(availableReturnAmount - returnAppliedAmount, 0));
    const returnAdjustment = round2(-returnAppliedAmount);
    const amount = round2(Math.max(saleAmount + returnAdjustment, 0));
    const totalQty = cartWithTotals.reduce((sum, line) => sum + toNum(line.qty, 0), 0);
    const grossValue = amount;
    const totalDiscount = cartWithTotals.reduce((sum, line) => sum + line.discount, 0);
    const addlDiscount = cartWithTotals.reduce(
      (sum, line) => sum + (line.discountSource === "additional" ? line.discount : 0),
      0
    );
    return {
      billsAmount,
      subTotal,
      taxAmount,
      saleAmount: round2(saleAmount),
      returnAdjustment: round2(returnAdjustment),
      returnAppliedAmount,
      refundDue,
      amount,
      totalQty,
      grossValue,
      addlDiscount,
      totalDiscount,
    };
  }, [appliedReturn?.amount, cartWithTotals, posAddnlSummary]);
  // Loyalty points redeemed in the payment dialog, kept with the customer they belong to (another customer: none).
  const [loyaltyRedeemState, setLoyaltyRedeemState] = useState(null);
  const loyaltyRedeem = loyaltyRedeemState && String(loyaltyRedeemState.customerId) === String(existingCustomerId) ? loyaltyRedeemState : null;
  // Gift vouchers, credit notes and coupons applied in the payment dialog: paid like loyalty points, from the server's balances.
  const [giftCredits, setGiftCredits] = useState([]);
  const giftCreditAmount = giftCreditTotal(giftCredits);
  const paymentTotals = useMemo(
    () => computePaymentTotalsFromForm(paymentForm, summary, (loyaltyRedeem?.amount || 0) + giftCreditAmount),
    [paymentForm, summary, loyaltyRedeem?.amount, giftCreditAmount]
  );
  const paymentDisplayTotals = useMemo(() => {
    if (!paymentForm.refundApproved || paymentTotals.refundAmount <= 0) {
      return paymentTotals;
    }
    return {
      ...paymentTotals,
      billAmount: 0,
      netAmount: 0,
      balanceAmount: 0,
      receivedAmount: 0,
      changeAmount: 0,
      refundAmount: 0,
    };
  }, [paymentForm.refundApproved, paymentTotals]);

  const buildQuickPaymentFormSnapshot = useCallback(({ unsettled = false } = {}) => {
    const netAmount = round2(summary.amount);
    const refundScenario = round2(toNum(summary.refundDue, 0)) > 0;
    if (unsettled) {
      return {
        cashAmount: "",
        cardAmount: "0",
        cardTypeId: "",
        upiAmount: "0",
        upiProviderId: "",
        refundApproved: refundScenario,
      };
    }
    if (creditEnabled) {
      return {
        cashAmount: "",
        cardAmount: "0",
        cardTypeId: "",
        upiAmount: "0",
        upiProviderId: "",
        refundApproved: refundScenario,
      };
    }
    if (netAmount <= 0) {
      return {
        cashAmount: "",
        cardAmount: "0",
        cardTypeId: "",
        upiAmount: "0",
        upiProviderId: "",
        refundApproved: refundScenario,
      };
    }
    return {
      cashAmount: String(netAmount),
      cardAmount: "0",
      cardTypeId: "",
      upiAmount: "0",
      upiProviderId: "",
      refundApproved: false,
    };
  }, [creditEnabled, summary.amount, summary.refundDue]);
  const hasCreditEligibleCustomer = useMemo(
    () =>
      Boolean(
        String(existingCustomerId || "").trim()
        || (
          String(newCustomer.mobileNo || "").trim()
          && String(newCustomer.name || "").trim()
        )
      ),
    [existingCustomerId, newCustomer.mobileNo, newCustomer.name]
  );
  useEffect(() => {
    searchFiltersRef.current = searchFilters;
  }, [searchFilters]);

  if (!hasCreditEligibleCustomer && creditEnabled) {
    setCreditEnabled(false);
    setCreditRemarks("");
  }


  const filteredCartLines = useMemo(() => {
    const activeFilters = Object.entries(lineFilters).filter(([, value]) => String(value || "").trim() !== "");
    if (activeFilters.length === 0) return displayCartLines;

    return displayCartLines.filter((line) => {
      const searchRow = {
        barcode: line.barcode || "",
        productName: line.productName || "",
        qty: String(line.qty ?? ""),
        price: String(line.price ?? ""),
        tax: String(line.tax ?? ""),
        cost: String(line.cost ?? ""),
        discount: String(line.discount ?? ""),
        total: String(line.total ?? ""),
        salesManName: line.salesManName || "",
      };

      return activeFilters.every(([key, value]) =>
        String(searchRow[key] ?? "").toLowerCase().includes(String(value).trim().toLowerCase())
      );
    });
  }, [displayCartLines, lineFilters]);

  useEffect(() => {
    if (showSearchPage || loading || paymentDialogOpen) return;
    barcodeInputRef.current?.focus();
  }, [showSearchPage, loading, paymentDialogOpen]);

  const handleCustomerNumberLookup = useCallback(async (rawValue) => {
    const query = String(rawValue || "").trim();
    const digitsQuery = query.replace(/\D/g, "");

    if (!query) {
      setExistingCustomerId("");
      setNewCustomer((prev) => ({ ...prev, mobileNo: "", name: "" }));
      return null;
    }

    const findByNumber = (list) => list.find((row) => {
      const mobileDigits = String(row.mobileNo || "").replace(/\D/g, "");
      return digitsQuery ? mobileDigits === digitsQuery : String(row.mobileNo || "").trim() === query;
    });

    // Fast path: already-cached customer, no network round trip.
    let matched = findByNumber(customers);
    if (!matched) {
      // Not in the local ~300-row seed cache -- the real table has ~1,000,000 rows, so this is
      // expected for most numbers, not an edge case. Ask the server before concluding "new customer".
      const serverResults = await handleAsyncCustomerSearch(query);
      matched = findByNumber(serverResults);
    }

    if (matched) {
      applyCustomerPanelRow(matched);
      return matched;
    }

    setExistingCustomerId("");
    setNewCustomer((prev) => ({
      ...prev,
      mobileNo: query,
      name: prev.name || "",
    }));
    return null;
  }, [applyCustomerPanelRow, customers, handleAsyncCustomerSearch]);

  // The name fills in as soon as a full mobile number is typed (or the field is left), not only on Enter.
  const customerLookupTimer = useRef(null);
  const lastLookedUpNumber = useRef("");
  useEffect(() => () => clearTimeout(customerLookupTimer.current), []);
  const lookupCustomerNumberOnce = useCallback((value) => {
    const digits = String(value || "").replace(/\D/g, "");
    if (!shouldAutoLookupCustomer(digits) || digits === lastLookedUpNumber.current) return;
    lastLookedUpNumber.current = digits;
    void handleCustomerNumberLookup(value);
  }, [handleCustomerNumberLookup]);

  const handleCustomerNumberChange = (value) => {
    const currentMatchedDigits = String(selectedCustomer?.mobileNo || "").replace(/\D/g, "");
    const nextDigits = String(value || "").replace(/\D/g, "");
    // A different number is no longer the customer found before: their name goes with them.
    const leavesMatch = Boolean(existingCustomerId) && nextDigits !== currentMatchedDigits;
    setNewCustomer((prev) => ({ ...prev, mobileNo: value, ...(leavesMatch ? { name: "" } : {}) }));

    if (leavesMatch) {
      setExistingCustomerId("");
    }
    clearTimeout(customerLookupTimer.current);
    if (nextDigits !== lastLookedUpNumber.current) lastLookedUpNumber.current = "";
    if (isFullMobileNumber(nextDigits) && nextDigits !== currentMatchedDigits) {
      customerLookupTimer.current = setTimeout(() => lookupCustomerNumberOnce(value), 250);
    }
  };

  const handleCustomerNamePanelChange = (value) => {
    setNewCustomer((prev) => ({ ...prev, name: value }));
    const currentMatchedName = String(selectedCustomer?.name || "").trim();
    const nextName = String(value || "").trim();

    if (existingCustomerId && nextName !== currentMatchedName) {
      setExistingCustomerId("");
    }
  };

  const openQuickCustomerDialog = () => {
    setQuickCustomer({ ...blankQuickCustomer });
    setQuickCustomerSearchResults([]);
    setQuickCustomerSelectedId("");
    setQuickCustomerDialogOpen(true);
  };

  const closeQuickCustomerDialog = () => {
    if (quickCustomerSaving) return;
    setQuickCustomerDialogOpen(false);
  };

  const handleQuickCustomerChange = (event) => {
    const { name, value } = event.target;
    setQuickCustomer((prev) => ({ ...prev, [name]: value }));
    if (name === "mobileNo") {
      setQuickCustomerSelectedId("");
      if (String(value || "").trim() === "") {
        setQuickCustomerSearchResults([]);
      }
    }
  };

  const runQuickCustomerSearch = useCallback(async (mobileValue = quickCustomer.mobileNo) => {
    const rawQuery = String(mobileValue || "").trim();
    if (!rawQuery) {
      setQuickCustomerSearchResults([]);
      setQuickCustomerSelectedId("");
      return [];
    }

    // Ask the server too -- customers is only a small seed cache (see handleAsyncCustomerSearch),
    // so a local-only filter here would miss most real matches. Built from this render's `customers`
    // snapshot plus the server's response rather than re-reading `customers` state after the await,
    // since the state update from the search wouldn't be visible in this closure yet.
    const serverResults = await handleAsyncCustomerSearch(rawQuery);
    const existingIds = new Set(customers.map((row) => row.id));
    const pool = [...customers, ...serverResults.filter((row) => !existingIds.has(row.id))];

    const digitsQuery = rawQuery.replace(/\D/g, "");
    const matched = pool
      .filter((row) => {
        const mobile = String(row.mobileNo || "").trim();
        const digitsMobile = mobile.replace(/\D/g, "");
        if (digitsQuery) return digitsMobile.includes(digitsQuery);
        return mobile.toLowerCase().includes(rawQuery.toLowerCase());
      })
      .sort((left, right) => {
        const leftDigits = String(left.mobileNo || "").replace(/\D/g, "");
        const rightDigits = String(right.mobileNo || "").replace(/\D/g, "");
        const leftExact = digitsQuery && leftDigits === digitsQuery ? 1 : 0;
        const rightExact = digitsQuery && rightDigits === digitsQuery ? 1 : 0;
        if (leftExact !== rightExact) return rightExact - leftExact;
        return left.name.localeCompare(right.name);
      })
      .slice(0, 20);

    setQuickCustomerSearchResults(matched);
    const exactMatch = matched.find(
      (row) => String(row.mobileNo || "").replace(/\D/g, "") === digitsQuery
    );
    setQuickCustomerSelectedId(exactMatch?.value || matched[0]?.value || "");
    return matched;
  }, [customers, quickCustomer.mobileNo, handleAsyncCustomerSearch]);

  const focusNextQuickCustomerField = (fieldName) => {
    const index = quickCustomerFieldOrder.indexOf(fieldName);
    const nextField = quickCustomerFieldOrder[index + 1];
    if (!nextField) return;
    quickCustomerFieldRefs.current[nextField]?.focus();
  };

  const handleQuickCustomerFieldKeyDown = (fieldName, event) => {
    if (event.key !== "Enter") return;
    event.preventDefault();
    if (fieldName === "mobileNo") {
      runQuickCustomerSearch(event.target.value);
    }
    focusNextQuickCustomerField(fieldName);
  };

  const applyQuickCustomerSelection = (customerRow) => {
    if (!customerRow) {
      toast.error("Please select a customer first");
      return;
    }
    applyCustomerPanelRow(customerRow);
    setQuickCustomerDialogOpen(false);
    setQuickCustomer({ ...blankQuickCustomer });
    setQuickCustomerSearchResults([]);
    setQuickCustomerSelectedId("");
    setAddBarcode("");
    setTimeout(() => barcodeInputRef.current?.focus(), 0);
  };

  const saveQuickCustomer = async () => {
    const mobileNo = String(quickCustomer.mobileNo || "").trim();
    const name = String(quickCustomer.name || "").trim();

    if (!mobileNo) {
      toast.error("Mobile number is required");
      return;
    }
    if (!name) {
      toast.error("Customer name is required");
      return;
    }

    const digitsQuery = mobileNo.replace(/\D/g, "");
    let exactExisting = customers.find(
      (row) => String(row.mobileNo || "").replace(/\D/g, "") === digitsQuery
    );
    if (!exactExisting) {
      // Local cache is only a ~300-row seed -- check the server before concluding this is a new
      // customer. Skipping this previously meant a customer that existed but wasn't in the local
      // cache would silently get a duplicate record created below.
      const serverResults = await handleAsyncCustomerSearch(mobileNo);
      exactExisting = serverResults.find(
        (row) => String(row.mobileNo || "").replace(/\D/g, "") === digitsQuery
      );
    }
    if (exactExisting) {
      await runQuickCustomerSearch(mobileNo);
      setQuickCustomerSelectedId(exactExisting.value);
      toast.info("Customer already exists. Select it from search results.");
      return;
    }

    setQuickCustomerSaving(true);
    try {
      const payload = {
        mobileNo,
        name,
        dateOfBirth: quickCustomer.dateOfBirth || null,
        billingName: quickCustomer.billingName || null,
        cardNo: quickCustomer.cardNo || null,
        gstNo: quickCustomer.gstNo || null,
        address: quickCustomer.address || null,
        cityId: quickCustomer.cityId || null,
        stateId: quickCustomer.stateId || null,
        customerCategoryId: quickCustomer.customerCategoryId || null,
        sectionReligion: quickCustomer.sectionReligion || null,
        emailId: quickCustomer.emailId || null,
        areaId: quickCustomer.areaId || null,
        active: true,
      };
      const res = await api.post("/customers", payload);
      const createdCustomer = res.data?.data;
      await loadMasterData();
      applyCustomerPanelRow({
        value: String(createdCustomer?.id || ""),
        name: createdCustomer?.name || name,
        mobileNo: createdCustomer?.mobile_no || mobileNo,
        dateOfBirth: createdCustomer?.date_of_birth || quickCustomer.dateOfBirth || "",
        billingName: createdCustomer?.billing_name || quickCustomer.billingName || "",
        cardNo: createdCustomer?.card_no || quickCustomer.cardNo || "",
        gstId: createdCustomer?.gst_id ? String(createdCustomer.gst_id) : "",
        address: createdCustomer?.address || quickCustomer.address || "",
        cityId: createdCustomer?.city_id ? String(createdCustomer.city_id) : quickCustomer.cityId || "",
        stateId: createdCustomer?.state_id ? String(createdCustomer.state_id) : quickCustomer.stateId || "",
        customerCategoryId: createdCustomer?.customer_category_id
          ? String(createdCustomer.customer_category_id)
          : quickCustomer.customerCategoryId || "",
        emailId: createdCustomer?.email_id || quickCustomer.emailId || "",
        areaId: createdCustomer?.area_id ? String(createdCustomer.area_id) : quickCustomer.areaId || "",
        sectionReligion: createdCustomer?.section_religion || quickCustomer.sectionReligion || "",
      });
      setQuickCustomerDialogOpen(false);
      setQuickCustomer({ ...blankQuickCustomer });
      setQuickCustomerSearchResults([]);
      setQuickCustomerSelectedId("");
      setAddBarcode("");
      toast.success("Customer created and selected");
      setTimeout(() => barcodeInputRef.current?.focus(), 0);
    } catch (err) {
      toast.error(err?.response?.data?.message || "Failed to save customer");
    } finally {
      setQuickCustomerSaving(false);
    }
  };

  const openDiscountDialog = () => {
    if (cartWithTotals.length === 0) {
      toast.error("Add at least one product before applying discount");
      return;
    }
    const nextDrafts = cartWithTotals.reduce((acc, line) => {
      const lineAmount = round2(toNum(line.lineAmount, 0));
      const appliedDiscountValue = Math.min(lineAmount, Math.max(0, toNum(line.discount, 0)));
      const appliedPercent = lineAmount > 0 ? round2((appliedDiscountValue / lineAmount) * 100) : 0;
      acc[line.lineId] = {
        percentInput: formatEditableDecimal(appliedPercent),
        valueInput: formatEditableDecimal(appliedDiscountValue),
      };
      return acc;
    }, {});
    setDiscountRowDrafts(nextDrafts);
    setDiscountSelectedLineIds(cartWithTotals.map((line) => line.lineId));
    setDiscountPercentInput("");
    setDiscountValueInput("");
    setDiscountDialogOpen(true);
  };

  const _handlePosAddnlFieldChange = (lineId, field, value) => {
    setPosAddnlLines((prev) => {
      const next = prev.map((line) => (line.id === lineId ? { ...line, [field]: value } : line));
      const hasBlankLine = next.some(
        (line) =>
          !String(line.typeValue || "").trim()
          && !String(line.cost || "").trim()
          && !String(line.taxPerc || "").trim()
      );
      return hasBlankLine ? next : [...next, createBlankPosAddnlLine()];
    });
  };

  const _handleRemovePosAddnlLine = (lineId) => {
    setPosAddnlLines((prev) => {
      const next = prev.filter((line) => line.id !== lineId);
      return next.length ? next : [createBlankPosAddnlLine()];
    });
  };

  const closeDiscountDialog = () => {
    setDiscountDialogOpen(false);
    setDiscountPercentInput("");
    setDiscountValueInput("");
  };

  const handleDiscountRowToggle = (lineId) => {
    setDiscountSelectedLineIds((prev) =>
      prev.includes(lineId) ? prev.filter((id) => id !== lineId) : [...prev, lineId]
    );
  };

  const handleDiscountToggleAll = () => {
    setDiscountSelectedLineIds((prev) =>
      prev.length === cartWithTotals.length ? [] : cartWithTotals.map((line) => line.lineId)
    );
  };

  const updateDiscountRowDraft = (lineId, patch) => {
    setDiscountRowDrafts((prev) => ({
      ...prev,
      [lineId]: {
        ...prev[lineId],
        ...patch,
      },
    }));
    setDiscountSelectedLineIds((prev) => (prev.includes(lineId) ? prev : [...prev, lineId]));
  };

  const handleDiscountRowPercentChange = (lineId, rawValue) => {
    const line = cartWithTotals.find((entry) => entry.lineId === lineId);
    if (!line) return;
    const lineAmount = round2(toNum(line.lineAmount, 0));
    const percent = Math.min(100, Math.max(0, toNum(rawValue, 0)));
    const discountValue = round2((lineAmount * percent) / 100);
    updateDiscountRowDraft(lineId, {
      percentInput: rawValue,
      valueInput: formatEditableDecimal(discountValue),
    });
  };

  const handleDiscountRowValueChange = (lineId, rawValue) => {
    const line = cartWithTotals.find((entry) => entry.lineId === lineId);
    if (!line) return;
    const lineAmount = round2(toNum(line.lineAmount, 0));
    const discountValue = Math.min(lineAmount, Math.max(0, toNum(rawValue, 0)));
    const percent = lineAmount > 0 ? round2((discountValue / lineAmount) * 100) : 0;
    updateDiscountRowDraft(lineId, {
      percentInput: formatEditableDecimal(percent),
      valueInput: rawValue,
    });
  };

  const applyDiscountPercentToSelected = (rawValue) => {
    setDiscountPercentInput(rawValue);
    const percent = Math.min(100, Math.max(0, toNum(rawValue, 0)));
    setDiscountRowDrafts((prev) =>
      discountDialogRows.reduce((acc, line) => {
        if (!discountDialogSelectedSet.has(line.lineId)) return acc;
        const discountValue = round2((line.lineAmount * percent) / 100);
        acc[line.lineId] = {
          ...(prev[line.lineId] || {}),
          percentInput: rawValue,
          valueInput: formatEditableDecimal(discountValue),
        };
        return acc;
      }, { ...prev })
    );
    setDiscountValueInput(formatEditableDecimal(round2((discountDialogTotals.selectedAmount * percent) / 100)));
  };

  const applyDiscountValueToSelected = (rawValue) => {
    setDiscountValueInput(rawValue);
    const totalTargetDiscount = Math.min(discountDialogTotals.selectedAmount, Math.max(0, toNum(rawValue, 0)));
    if (discountDialogSelectedSet.size === 0) return;
    setDiscountRowDrafts((prev) => {
      const selectedRows = discountDialogRows.filter((line) => discountDialogSelectedSet.has(line.lineId));
      const selectedAmount = round2(selectedRows.reduce((sum, line) => sum + line.lineAmount, 0));
      let allocated = 0;
      const next = { ...prev };

      selectedRows.forEach((line, index) => {
        const value =
          index === selectedRows.length - 1
            ? round2(totalTargetDiscount - allocated)
            : round2(selectedAmount > 0 ? (totalTargetDiscount * line.lineAmount) / selectedAmount : 0);
        const safeValue = Math.min(line.lineAmount, Math.max(0, value));
        allocated = round2(allocated + safeValue);
        const percent = line.lineAmount > 0 ? round2((safeValue / line.lineAmount) * 100) : 0;
        next[line.lineId] = {
          ...(next[line.lineId] || {}),
          percentInput: formatEditableDecimal(percent),
          valueInput: formatEditableDecimal(safeValue),
        };
      });

      return next;
    });
    const selectedAmount = Math.max(discountDialogTotals.selectedAmount, 0);
    const percent = selectedAmount > 0 ? round2((totalTargetDiscount / selectedAmount) * 100) : 0;
    setDiscountPercentInput(formatEditableDecimal(percent));
  };

  const applyDiscountDialog = () => {
    if (discountSelectedLineIds.length === 0) {
      toast.error("Select at least one row");
      return;
    }

    setCart((prev) =>
      prev.map((line) => {
        if (!discountDialogSelectedSet.has(line.lineId)) return line;
        const draft = discountRowDrafts[line.lineId] || {};
        const lineAmount = round2(toNum(line.price, 0) * toNum(line.qty, 0));
        const nextDiscount = Math.min(
          lineAmount,
          Math.max(0, toNum(draft.valueInput, line.discount))
        );
        return {
          ...line,
          discount: round2(nextDiscount),
          discountSource: nextDiscount > 0 ? "product" : null,
        };
      })
    );
    setDiscountDialogOpen(false);
    setDiscountPercentInput("");
    setDiscountValueInput("");
    setAddBarcode("");
    setTimeout(() => barcodeInputRef.current?.focus(), 0);
  };

  const clearAppliedReturn = useCallback(() => {
    setAppliedReturn(null);
  }, []);

  const applyReturnCredit = useCallback(async (returnQuery) => {
    const normalizedQuery = String(returnQuery || "").trim();
    if (!normalizedQuery) return;

    setApplyingReturn(true);
    try {
      const res = await api.get("/pos-returns/credit-return", { params: { returnNo: normalizedQuery } });
      let returnData = res.data?.data || null;
      if (!returnData) {
        toast.error("POS return not found");
        return;
      }

      if ((!Array.isArray(returnData.items) || returnData.items.length === 0) && returnData.id) {
        const detailRes = await api.get(`/pos-returns/${returnData.id}`).catch(() => ({ data: { data: null } }));
        const detailData = detailRes.data?.data || null;
        if (detailData) {
          returnData = {
            ...returnData,
            items: detailData.items || [],
          };
        }
      }

      setAppliedReturn(returnData);
      setAddBarcode("");
      setAddProductKey("");
      setAddQty("1");

      if (returnData.customerId) {
        const matchedCustomer = customers.find((row) => row.value === String(returnData.customerId));
        if (matchedCustomer) {
          applyCustomerPanelRow(matchedCustomer);
        } else {
          setExistingCustomerId(String(returnData.customerId));
          setNewCustomer((prev) => ({
            ...prev,
            mobileNo: returnData.customerMobile || "",
            name: returnData.customerName || "",
          }));
        }
      } else {
        setExistingCustomerId("");
        setNewCustomer((prev) => ({
          ...prev,
          mobileNo: returnData.customerMobile || prev.mobileNo,
          name: returnData.customerName || prev.name,
        }));
      }

      toast.success(`${returnData.displayReturnNo || formatReturnNo(returnData.returnNo)} applied`);
    } catch (err) {
      toast.error(err?.response?.data?.message || "Failed to fetch POS return");
    } finally {
      setApplyingReturn(false);
      focusBarcodeInput();
    }
  }, [applyCustomerPanelRow, customers, focusBarcodeInput]);

  const handleAddLine = async ({ barcode = addBarcode, product = addProductKey, quantityInput = addQty } = {}) => {
    setPendingScans(count => count + 1);
    // A queued salesperson belongs to the product being loaded: if that product is not added, it must not carry over.
    let keepQueuedSalesperson = false;
    try {
      const quantity = Math.floor(toNum(quantityInput, 0));

      const barcodeQuery = normalize(barcode);
      const productQuery = normalize(product);
      // A fast scanner can send the salesperson's sticker before the cursor has moved to the Salesperson field.
      const scannedPerson = posCheckoutPrefs.salespersonScan ? findSalesperson(salespeople, barcode) : null;
      if (scannedPerson) {
        keepQueuedSalesperson = true;
        setAddBarcode("");
        creditSalesperson(scannedPerson);
        return;
      }
      if (barcodeQuery.startsWith("rr/") || barcodeQuery.startsWith("ro/")) {
        await applyReturnCredit(barcode);
        return;
      }

      if (!quantity || quantity <= 0) {
        toast.error("Quantity must be greater than 0");
        focusBarcodeInput();
        return;
      }

      if (!barcodeQuery && !productQuery) {
        toast.error("Enter a barcode or select a product");
        focusBarcodeInput();
        return;
      }

      setAddBarcode("");
      focusBarcodeInput();
      let source = null;
      if (barcodeQuery) {
        try {
          if (isOffline) throw Object.assign(new Error("offline"), { offlineMode: true });
          const res = await api.get("/pos-sales/barcode-lookup", { params: { barcode: barcode.trim() } });
          const found = res.data?.data;
          source = found ? mapPosStockRow(found) : null;
        } catch (error) {
          source = null;
          if (offlineScope && (error.offlineMode || isNetworkFailure(error))) {
            markOffline();
            const found = await lookupOfflineItem(offlineScope, barcode.trim()).catch(() => null);
            source = found ? mapPosStockRow(found) : null;
          }
        }

        if (!source) {
          toast.error("Barcode not found in stock");
          focusBarcodeInput();
          return;
        }
        const used = usedQtyByBarcode.get(source.id) || 0;
        const remaining = source.qty - used;
        if (quantity > remaining && !allowSaleWithoutStock) {
          toast.error(`Quantity exceeds stock. Available: ${Math.max(remaining, 0)} pcs`);
          focusBarcodeInput();
          return;
        }
      } else {
        const candidates = stockRows
          .filter((row) => row.id === productQuery)
          .map((row) => ({
            row,
            remaining: row.qty - (usedQtyByBarcode.get(row.id) || 0),
          }))
          .filter((row) => row.remaining > 0)
          .sort((a, b) => b.remaining - a.remaining);

        source = candidates.find((c) => c.remaining >= quantity)?.row
          || (allowSaleWithoutStock ? candidates[0]?.row || stockRows.find((row) => row.id === productQuery) : null)
          || null;
        if (!source) {
          toast.error("Selected quantity is higher than available stock for this product");
          focusBarcodeInput();
          return;
        }
      }

      setStockRows(previous => mergePosStockRows(previous, [source]));
      // With the Salesperson field on, every scan is its own line until its salesperson is known (lines of the same
      // item and salesperson are merged then).
      const perItemSalesperson = posCheckoutPrefs.salespersonScan;
      const newLineId = `${source.id}-${Date.now()}`;
      const special = specialPrice(customerPrices, source.productId, source.variantId);
      setCart((prev) => {
        const index = perItemSalesperson ? -1 : prev.findIndex((line) => line.stockId === source.id && !line.isGift); // a scan never adds to a gift line
        lastLineIdRef.current = index === -1 ? newLineId : prev[index].lineId;
        if (index === -1) {
          return [
            ...prev,
            {
              lineId: newLineId,
              stockId: source.id,
              productId: source.productId,
              barcode: source.barcode,
              productName: source.productName,
              qty: quantity,
              price: special ?? source.price,
              // Catalog price at scan time (the customer's special price when they have one): offline, the till
              // checks the cashier's discount limit against it.
              listPrice: special ?? source.price,
              catalogPrice: source.price,
              specialPrice: special !== null,
              hsnCode: source.hsnCode || "",
              tax: source.tax,
              taxName: source.taxName || "",
              taxType: source.taxType || "",
              cost: source.cost,
              discount: 0,
              discountSource: null,
              salesManId: "",
              salesManName: "",
              sellingMode: source.sellingMode || "Piece",
              variantId: source.variantId ?? null,
              barcodeId: source.barcodeId ?? null,
            },
          ];
        }

        const next = [...prev];
        next[index] = {
          ...next[index],
          qty: toNum(next[index].qty, 0) + quantity,
        };
        return next;
      });

      keepQueuedSalesperson = true;
      if (perItemSalesperson) {
        const person = pendingSalespersonRef.current;
        pendingSalespersonRef.current = null;
        if (person) {
          setCart((prev) => assignSalesperson(prev, newLineId, person));
          setAwaitingSalesperson(null);
        } else {
          setAwaitingSalesperson(newLineId);
        }
      }
      setAddProductKey("");
      setAddQty("1");
      focusBarcodeInput();
    } finally {
      if (!keepQueuedSalesperson) pendingSalespersonRef.current = null;
      setPendingScans(count => count - 1);
      focusBarcodeInput();
    }
  };

  const handleLineValueChange = (lineId, field, raw) => {
    const numeric = Math.max(0, toNum(raw, 0));
    setCart((prev) =>
      prev.map((line) =>
        line.lineId === lineId && !(line.isGift && (field === "price" || field === "discount"))
          ? {
              ...line,
              [field]: numeric,
              ...(field === "discount" ? { discountSource: "manual" } : {}),
            }
          : line
      )
    );
  };

  /** Gift: the item goes free with this bill. Its price is set aside (kept as the MRP) and comes back when Gift is switched off. */
  const handleToggleGift = (lineId) => {
    setCart((prev) => prev.map((line) => {
      if (line.lineId !== lineId) return line;
      return line.isGift
        ? { ...line, isGift: false, price: line.giftMrp || 0, giftMrp: undefined }
        : { ...line, isGift: true, giftMrp: toNum(line.price, 0), price: 0, discount: 0, discountSource: null };
    }));
  };

  const handleLineQtyChange = (lineId, raw) => {
    const nextQty = Math.max(1, Math.floor(toNum(raw, 0)));
    setCart((prev) => {
      const currentLine = prev.find((line) => line.lineId === lineId);
      if (!currentLine) return prev;

      const stockRow = stockRows.find((row) => row.id === currentLine.stockId);
      if (!stockRow) return prev;

      const usedByOthers = prev.reduce((sum, line) => {
        if (line.lineId === lineId || line.stockId !== currentLine.stockId) return sum;
        return sum + toNum(line.qty, 0);
      }, 0);
      const maxAllowed = Math.max(0, toNum(stockRow.qty, 0) - usedByOthers);
      if (nextQty > maxAllowed && !allowSaleWithoutStock) {
        toast.error(`Available quantity for this is ${Math.max(maxAllowed, 0)}`);
        return prev;
      }

      const sanitizedQty = allowSaleWithoutStock ? nextQty : Math.min(nextQty, maxAllowed);

      return prev.map((line) =>
        line.lineId === lineId
          ? { ...line, qty: sanitizedQty }
          : line
      );
    });
  };

  const handleRemoveLine = (lineId) => {
    if (editingLineId === lineId) {
      setEditingLineId(null);
    }
    setCart((prev) => prev.filter((line) => line.lineId !== lineId));
  };

  const toggleLineEdit = (lineId) => {
    setEditingLineId((prev) => (prev === lineId ? null : lineId));
  };

  const handleLineFilterDraftChange = (key, value) => {
    setLineFilterDraft((prev) => ({ ...prev, [key]: value }));
  };

  const handleLineFilterKeyDown = (event) => {
    if (event.key !== "Enter") return;
    event.preventDefault();
    setLineFilters({ ...lineFilterDraft });
  };

  /** Credits the item waiting for its salesperson (else the last one without) and goes back to the product box. */
  function creditSalesperson(person) {
    if (pendingScans > 0 && !awaitingSalespersonRef.current) {
      // The product scanned just before is still loading: credit it as soon as it lands.
      pendingSalespersonRef.current = person;
      return;
    }
    const waiting = awaitingSalespersonRef.current && cart.some((line) => line.lineId === awaitingSalespersonRef.current)
      ? awaitingSalespersonRef.current
      : linesWithoutSalesperson(cart).at(-1)?.lineId;
    if (!waiting) {
      toast.info("Scan the product first, then the salesperson.");
      focusBarcodeInput();
      return;
    }
    setCart((prev) => assignSalesperson(prev, waiting, person));
    setAwaitingSalesperson(null);
    focusBarcodeInput();
  }

  const handleSalespersonKeyDown = (event) => {
    if (event.key !== "Enter") return;
    event.preventDefault();
    const value = salespersonValue.trim();
    setSalespersonValue("");
    if (!value) return;
    const person = findSalesperson(salespeople, value);
    if (!person) {
      toast.error(`${value} is not a salesperson's sticker. Scan the salesperson.`);
      setTimeout(() => salespersonInputRef.current?.focus(), 0);
      return;
    }
    creditSalesperson(person);
  };

  const openSalesManDialog = (line) => {
    setSalesManDialog({
      open: true,
      lineId: line.lineId,
      value: String(line.salesManCode || "").trim(),
    });
  };

  const closeSalesManDialog = () => {
    setSalesManDialog({ open: false, lineId: null, value: "" });
  };

  const saveSalesManDialog = async () => {
    if (!salesManDialog.lineId) return;
    const employeeCode = String(salesManDialog.value || "").trim();

    if (!employeeCode) {
      setCart((prev) =>
        prev.map((line) =>
          line.lineId === salesManDialog.lineId
            ? { ...line, salesManId: "", salesManName: "", salesManCode: "" }
            : line
        )
      );
      closeSalesManDialog();
      return;
    }

    try {
      // The salesperson is credited by employee id (incentives); a sticker or code is resolved to the employee.
      const employee = findSalesperson(salespeople, employeeCode)
        || (await api.get("/pos-sales/salesman-lookup", { params: { employeeCode } })).data?.data;
      if (!employee?.id) throw new Error("not found");
      const lineId = salesManDialog.lineId;
      setCart((prev) => assignSalesperson(prev, lineId, employee));
      if (awaitingSalespersonRef.current === lineId) setAwaitingSalesperson(null);
      closeSalesManDialog();
    } catch (err) {
      toast.error(err?.response?.data?.message || "Sales man code not found");
    }
  };

  const handleResetEntry = () => {
    setExistingCustomerId("");
    setNewCustomer({ ...blankCustomer });
    setCreditEnabled(false);
    setCreditRemarks("");
    setIgstEnabled(false);
    setAddnlEnabled(false);
    setPlaceOfSupplyStateId("");
    setPosAddnlLines([]);
    setAddBarcode("");
    setAddProductKey("");
    setAddQty("1");
    setCart([]);
    setEditingLineId(null);
    clearAppliedReturn();
    setPaymentForm({ ...blankPaymentForm });
    setLoyaltyRedeemState(null);
    setGiftCredits([]);
    setPaymentDialogOpen(false);
    setTimeout(() => barcodeInputRef.current?.focus(), 0);
  };

  // Held bills: the screen's bill set aside for the next customer (see utils/heldBills.js).
  const heldKey = heldBillsKey(sessionStorage.getItem("activeStoreId") || authUser?.store_id, authUser?.id);
  const [heldBills, setHeldBills] = useState(() => loadHeldBills(heldKey));
  const [heldOpen, setHeldOpen] = useState(false);

  const captureBill = () => ({
    cart, existingCustomerId, newCustomer, creditEnabled, creditRemarks, igstEnabled, addnlEnabled, placeOfSupplyStateId, posAddnlLines, appliedReturn,
  });

  /** Sets the current bill aside and starts a new one. Returns false when nothing was held. */
  const holdCurrentBill = () => {
    if (cart.length === 0) return false;
    const label = heldBillLabel(selectedCustomer?.name || newCustomer.name, selectedCustomer?.mobileNo || newCustomer.mobileNo);
    const next = addHeldBill(loadHeldBills(heldKey), makeHeldBill({ snapshot: captureBill(), label, amount: summary.saleAmount }));
    if (!saveHeldBills(heldKey, next)) {
      toast.error("This bill could not be put on hold. The browser would not keep it. Save the bill instead.");
      return false;
    }
    setHeldBills(next);
    handleResetEntry();
    return true;
  };

  const requestHold = () => {
    if (saving || pendingScans > 0) {
      toast.info("Wait for the last scan to finish, then hold the bill.");
      return;
    }
    if (cart.length === 0) {
      toast.info("There is nothing to hold. Add an item first.");
      focusBarcodeInput();
      return;
    }
    const label = heldBillLabel(selectedCustomer?.name || newCustomer.name, selectedCustomer?.mobileNo || newCustomer.mobileNo);
    if (holdCurrentBill()) toast.success(`Bill on hold for ${label}. Start the next customer.`);
  };

  const resumeHeldBill = (id) => {
    const bill = loadHeldBills(heldKey).find((row) => row.id === id);
    if (!bill) {
      toast.error("This held bill is no longer there.");
      setHeldBills(loadHeldBills(heldKey));
      return;
    }
    if (cart.length > 0 && !holdCurrentBill()) return; // The bill on screen is set aside first, so nothing is lost.
    const snapshot = bill.snapshot;
    setCart(snapshot.cart);
    setExistingCustomerId(snapshot.existingCustomerId || "");
    setNewCustomer({ ...blankCustomer, ...(snapshot.newCustomer || {}) });
    setCreditEnabled(Boolean(snapshot.creditEnabled));
    setCreditRemarks(snapshot.creditRemarks || "");
    setIgstEnabled(Boolean(snapshot.igstEnabled));
    setAddnlEnabled(Boolean(snapshot.addnlEnabled));
    setPlaceOfSupplyStateId(snapshot.placeOfSupplyStateId || "");
    setPosAddnlLines(snapshot.posAddnlLines || []);
    setAppliedReturn(snapshot.appliedReturn || null);
    const remaining = removeHeldBill(loadHeldBills(heldKey), id);
    saveHeldBills(heldKey, remaining);
    setHeldBills(remaining);
    setHeldOpen(false);
    toast.success(`Resumed the bill for ${bill.label}.`);
    focusBarcodeInput();
  };

  const deleteHeldBill = (id) => {
    const remaining = removeHeldBill(loadHeldBills(heldKey), id);
    saveHeldBills(heldKey, remaining);
    setHeldBills(remaining);
  };

  const clearAllHeldBills = () => {
    saveHeldBills(heldKey, []);
    setHeldBills([]);
    toast.success("All held bills are deleted.");
  };

  /** R2 + Enter in the barcode box: resume the second bill in the Held list (1 is the newest). */
  const resumeHeldByNumber = (number) => {
    const bill = loadHeldBills(heldKey)[number - 1];
    if (!bill) {
      toast.error(number === 1 ? "No bill is on hold." : `There is no held bill number ${number}. Press R to see the list.`);
      return;
    }
    resumeHeldBill(bill.id);
  };

  const validateSaleEntry = () => {
    if (cartWithTotals.length === 0) {
      toast.error("Add at least one product before save");
      return false;
    }
    if (posCheckoutPrefs.salespersonScan) {
      const missing = linesWithoutSalesperson(cart);
      if (missing.length) {
        toast.error(`Scan the salesperson for: ${missing.map((line) => line.productName).join(", ")}`);
        setAwaitingSalesperson(missing[0].lineId);
        focusBarcodeInput();
        return false;
      }
    }

    return true;
  };

  const openPaymentDialog = () => {
    if (!validateSaleEntry()) return;

    setPaymentForm({
      cashAmount: "",
      cardAmount: "0",
      cardTypeId: "",
      upiAmount: "0",
      upiProviderId: "",
      refundApproved: false,
    });
    skipCardTypeSaveOnNextEnterRef.current = false;
    skipUpiProviderSaveOnNextEnterRef.current = false;
    setPaymentDialogOpen(true);
  };

  const closePaymentDialog = () => {
    if (saving) return;
    setPaymentDialogOpen(false);
    focusBarcodeInput();
  };

  useEffect(() => {
    const handleGlobalEscape = (event) => {
      if (event.key !== "Escape") return;

      if (quickCustomerDialogOpen) {
        event.preventDefault();
        if (!quickCustomerSaving) {
          setQuickCustomerDialogOpen(false);
        }
        return;
      }

      if (discountDialogOpen) {
        event.preventDefault();
        setDiscountDialogOpen(false);
        return;
      }

      if (paymentDialogOpen) {
        event.preventDefault();
        if (!saving) {
          setPaymentDialogOpen(false);
        }
      }
    };

    window.addEventListener("keydown", handleGlobalEscape);
    return () => window.removeEventListener("keydown", handleGlobalEscape);
  }, [quickCustomerDialogOpen, discountDialogOpen, paymentDialogOpen, saving, quickCustomerSaving]);

  const handlePaymentFieldChange = (field, value) => {
    setPaymentForm((prev) => ({
      ...prev,
      [field]: value,
      ...(field === "cashAmount" || field === "cardAmount" || field === "upiAmount"
        ? { refundApproved: false }
        : {}),
    }));
  };

  const handleConfirmRefund = () => {
    setPaymentForm((prev) => ({
      ...prev,
      refundApproved: true,
      cashAmount: "",
      cardAmount: "0",
      cardTypeId: "",
      upiAmount: "0",
      upiProviderId: "",
    }));
  };

  const handlePaymentAmountKeyDown = (event) => {
    if (event.key !== "Enter") return;
    event.preventDefault();
    if (!saving) {
      handleSaveSale({ shouldPrint: true });
    }
  };

  const handleCardAmountKeyDown = (event) => {
    if (event.key !== "Enter") return;
    event.preventDefault();
    if (toNum(paymentForm.cardAmount, 0) <= 0) {
      if (!saving) {
        handleSaveSale({ shouldPrint: true });
      }
      return;
    }
    skipCardTypeSaveOnNextEnterRef.current = true;
    cardTypeSelectRef.current?.focus();
    openNativeSelect(cardTypeSelectRef.current);
  };

  const handleUpiAmountKeyDown = (event) => {
    if (event.key !== "Enter") return;
    event.preventDefault();
    if (toNum(paymentForm.upiAmount, 0) <= 0) {
      if (!saving) {
        handleSaveSale({ shouldPrint: true });
      }
      return;
    }
    skipUpiProviderSaveOnNextEnterRef.current = true;
    upiProviderSelectRef.current?.focus();
    openNativeSelect(upiProviderSelectRef.current);
  };

  const handleCardTypeKeyDown = (event) => {
    if (event.key !== "Enter") return;
    const selectedValue = String(event.target.value || "").trim();
    if (!selectedValue) {
      event.preventDefault();
      openNativeSelect(event.currentTarget);
      return;
    }
    if (skipCardTypeSaveOnNextEnterRef.current) {
      skipCardTypeSaveOnNextEnterRef.current = false;
      return;
    }
    event.preventDefault();
    if (!saving) {
      handleSaveSale({ shouldPrint: true });
    }
  };

  const handleUpiProviderKeyDown = (event) => {
    if (event.key !== "Enter") return;
    const selectedValue = String(event.target.value || "").trim();
    if (!selectedValue) {
      event.preventDefault();
      openNativeSelect(event.currentTarget);
      return;
    }
    if (skipUpiProviderSaveOnNextEnterRef.current) {
      skipUpiProviderSaveOnNextEnterRef.current = false;
      return;
    }
    event.preventDefault();
    if (!saving) {
      handleSaveSale({ shouldPrint: true });
    }
  };

  const buildSavePayload = (formSnapshot = undefined, { allowUnsettledWithoutPayment = posCheckoutPrefs.saleSaveAs === "unsettled" } = {}) => {
    if (!validateSaleEntry()) return null;

    const pf = formSnapshot === undefined ? paymentForm : formSnapshot;
    const { cashAmount, cardAmount, upiAmount, loyaltyAmount, receivedAmount, balanceAmount, netAmount, refundAmount } =
      computePaymentTotalsFromForm(pf, summary, (loyaltyRedeem?.amount || 0) + giftCreditAmount);
    const nonCashLimit = netAmount > 0 ? Math.max(netAmount - cashAmount - loyaltyAmount, 0) : 0;

    if (netAmount > 0 && cardAmount > nonCashLimit) {
      toast.error(`Card amount cannot be greater than remaining balance (${formatMoney(nonCashLimit)})`);
      return null;
    }

    if (netAmount > 0 && upiAmount > nonCashLimit) {
      toast.error(`UPI amount cannot be greater than remaining balance (${formatMoney(nonCashLimit)})`);
      return null;
    }

    if (netAmount > 0 && cardAmount + upiAmount > nonCashLimit) {
      toast.error(`Card and UPI amount cannot exceed remaining balance (${formatMoney(nonCashLimit)})`);
      return null;
    }

    if (cardAmount > 0 && !pf.cardTypeId) {
      toast.error("Please select card type");
      return null;
    }

    if (upiAmount > 0 && !pf.upiProviderId) {
      toast.error("Please select UPI provider");
      return null;
    }

    const temporaryCustomerName = String(newCustomer.name || "").trim();
    const temporaryCustomerMobile = String(newCustomer.mobileNo || "").trim();
    const effectiveCustomerMode = existingCustomerId
      ? "existing"
      : (temporaryCustomerName || temporaryCustomerMobile ? "temporary" : "walking");
    const effectiveCustomerName =
      String(selectedCustomer?.name || "").trim()
      || temporaryCustomerName
      || WALKING_CUSTOMER_NAME;
    const sanitizedAddnlLines = addnlEnabled
      ? posAddnlRows
          .filter((line) => line.typeValue && line.costValue > 0)
          .map((line) => ({
            typeValue: line.typeValue,
            cost: line.costValue,
            taxPerc: line.taxPerc,
            taxAmount: line.taxAmount,
            amount: line.amount,
          }))
      : [];

    if (creditEnabled && !hasCreditEligibleCustomer) {
      toast.error("Customer number and customer name are required for credit invoice");
      return null;
    }

    if (igstEnabled && !placeOfSupplyStateId) {
      toast.error("Please select place of supply");
      return null;
    }

    if (!creditEnabled && netAmount > 0 && receivedAmount <= 0 && !allowUnsettledWithoutPayment) {
      toast.error("Received amount is required");
      return null;
    }

    if (!creditEnabled && netAmount > 0 && balanceAmount > 0 && !allowUnsettledWithoutPayment) {
      toast.error("Received amount must be equal to or greater than net amount");
      return null;
    }

    if (refundAmount > 0 && !pf.refundApproved) {
      toast.error(`Refund ${formatMoney(refundAmount)} before saving this sale`);
      return null;
    }

    return {
      saleSaveAs: posCheckoutPrefs.saleSaveAs,
      customerMode: effectiveCustomerMode,
      customerId: effectiveCustomerMode === "existing" ? existingCustomerId : null,
      customerName: effectiveCustomerName,
      customer:
        effectiveCustomerMode === "temporary"
          ? {
              name: temporaryCustomerName || null,
              mobileNo: temporaryCustomerMobile || null,
            }
          : null,
      isCredit: creditEnabled,
      igst: igstEnabled,
      placeOfSupplyStateId: igstEnabled ? placeOfSupplyStateId || null : null,
      addnlLines: sanitizedAddnlLines,
      saleAt: new Date().toISOString(),
      cashAmount,
      cardAmount,
      cardTypeId: pf.cardTypeId || null,
      upiAmount,
      upiProviderId: pf.upiProviderId || null,
      ...loyaltyRedeemPayload(loyaltyRedeem),
      ...giftCreditPayload(giftCredits),
      receivedAmount,
      refundAmount: refundAmount > 0 ? refundAmount : 0,
      appliedPosReturnId:
        appliedReturn?.id != null && appliedReturn?.id !== ""
          ? Number(appliedReturn.id)
          : null,
      appliedReturnNo:
        appliedReturn?.displayReturnNo
        || (appliedReturn?.returnNo != null ? formatReturnNo(appliedReturn.returnNo) : null),
      appliedReturnBillId:
        appliedReturn?.billId != null && appliedReturn?.billId !== ""
          ? Number(appliedReturn.billId)
          : null,
      items: cartWithTotals.map((line) => ({
        productId: line.productId ?? line.stockId,
        variantId: line.variantId ?? null,
        barcodeId: line.barcodeId ?? null,
        barcode: line.barcode,
        productName: line.productName,
        qty: line.qty,
        // A gift item goes out free: no price or discount, its normal price kept as the MRP for the Gift Issue report.
        price: line.isGift ? 0 : line.price,
        ...(line.isGift ? { isGift: true, mrp: line.giftMrp || 0 } : {}),
        tax: line.tax,
        taxName: line.taxName || null,
        taxType: line.taxType || null,
        cost: line.cost,
        discount: line.isGift ? 0 : line.discount,
        salesManId: line.salesManId || null,
        salesManName: line.salesManName || null,
      })),
    };
  };

  const printSaleReceipt = async (savedSale) => {
    const savedItems = savedSale?.items || [];
    const billNumber = savedSale?.bill_no || billNo;
    const displayBillNo = getPosBillBarcodeValue(billNumber);
    const saleAt = savedSale?.sale_date || new Date().toISOString();
    const receiptCustomization = loadSalesReceiptCustomization(authUser?.company_id || "default");
    const printCopies = clampReceiptCopies(receiptCustomization.posReceiptPrintCopies);
    const appliedReturnId = toNum(
      savedSale?.applied_pos_return_id ?? savedSale?.appliedPosReturnId ?? appliedReturn?.id,
      0
    );
    const [companyInfo, linkedReturnRes] = await Promise.all([
      fetchReceiptCompanyInfo(getReceiptCompanyId(savedSale, { company_id: authUser?.company_id })),
      appliedReturnId
        ? api.get(`/pos-returns/${appliedReturnId}`).catch(() => ({ data: { data: null } }))
        : Promise.resolve({ data: { data: null } }),
    ]);
    const linkedReturn = linkedReturnRes?.data?.data || null;
    const storeName =
      requireReceiptStoreName(companyInfo);
    const cashierName = String(authUser?.name || authUser?.email || "").trim();
    const receiptCustomerName =
      String(savedSale?.customer_name || savedSale?.customer?.name || "").trim()
      || String(selectedCustomer?.name || "").trim()
      || String(newCustomer.name || "").trim()
      || WALKING_CUSTOMER_NAME;
    const allSalesMen = savedItems.map((item) => String(item.sales_man_name || "").trim());
    const namedSalesMen = allSalesMen.filter(Boolean);
    const uniqueSalesMen = [...new Set(namedSalesMen)];
    const commonSalesMan =
      namedSalesMen.length === savedItems.length && uniqueSalesMen.length === 1 ? uniqueSalesMen[0] : "";
    const receiptReceivedAmount = Math.max(0, toNum(savedSale?.paid_amount, paymentTotals.receivedAmount));
    const receiptChangeAmount = Math.max(0, toNum(savedSale?.change_amount, paymentTotals.changeAmount));
    const receiptTaxAmount = round2(toNum(savedSale?.tax_amount, 0));
    // PosSaleItem's own columns (quantity/selling_price/tax_rate/subtotal/discount/product relation)
    // are always present, whether savedSale just came back from store() or was re-fetched later
    // (Last Bill reprint, PDF download) - liveLine (the in-memory cart line) is no longer needed as
    // the primary source, only these real columns are.
    const receiptItems = savedItems.map((item) => {
      const qty = Math.max(0, toNum(item.quantity, 0));
      const rate = Math.max(0, toNum(item.selling_price, 0));
      const taxPerc = Math.max(0, toNum(item.tax_rate, 0));
      const discountAmount = round2(Math.max(0, toNum(item.discount, 0)));
      const taxAmount = round2(toNum(item.tax_amount, 0));
      const amount = round2(toNum(item.subtotal, qty * rate - discountAmount + taxAmount));
      const subtotal = round2(amount - taxAmount);
      const salesManName = String(item.sales_man_name || "").trim();
      const baseName = `${String(item.product?.name || item.barcode?.product_name || "-").trim()}${item.is_gift ? " (Gift)" : ""}`;
      const itemName =
        commonSalesMan || !salesManName ? baseName : `${baseName} / SM: ${salesManName}`;

      return {
        name: itemName,
        qty,
        rate,
        taxPerc,
        taxName: item.tax_name || "",
        taxType: item.tax_type || "",
        baseAmount: subtotal,
        taxAmount,
        discountAmount,
        amount,
        code: item.barcode?.barcode || item.product?.barcode || "",
        hsnCode: item.product?.hsn_code || "",
      };
    });
    const receiptTotalDiscount = Math.max(0, toNum(savedSale?.discount_amount, summary.totalDiscount));
    const receiptReturnAdjustment = Math.min(0, toNum(summary.returnAdjustment, 0));
    const receiptRefundAmount = Math.max(0, toNum(paymentTotals.refundAmount, 0));
    const receiptNetAmount = round2(toNum(savedSale?.grand_total, summary.amount));
    const receiptBillAmount = round2(
      receiptNetAmount < 0
        ? receiptNetAmount
        : round2(toNum(savedSale?.subtotal, 0)) + receiptTotalDiscount
    );
    const receiptPaymentMethod = getSaleReceiptPaymentMethod(savedSale, paymentTotals);
    const receiptReturnItems = (linkedReturn?.items || appliedReturn?.items || []).map((item) => ({
      name: String(item.product?.name || item.product_name || item.productName || "-").trim(),
      qty: Math.max(0, toNum(item.qty ?? item.quantity, 0)),
      amount: Math.abs(toNum(item.total ?? item.amount ?? item.subtotal, 0)),
      code: item.barcode?.barcode || item.barcodeRef?.barcode || "",
    }));

    const receiptData = {
      storeName,
      storeAddress: companyInfo.storeAddress,
      storePhone: companyInfo.storePhone,
      storeGstNo: companyInfo.storeGstNo,
      storeDetails: companyInfo,
      billNo: displayBillNo,
      billBarcode: displayBillNo,
      dateTime: saleAt,
      cashierName,
      counterName: String(authUser?.counter_name || savedSale?.counter_name || "").trim(),
      customerName: receiptCustomerName,
      paperSize: getSalesReceiptPaperSize(receiptCustomization.receiptWidthInches),
      items: receiptItems,
      billAmount: receiptBillAmount,
      discountAmount: receiptTotalDiscount,
      taxAmount: receiptTaxAmount,
      returnAdjustment: receiptReturnAdjustment,
      refundAmount: receiptRefundAmount,
      appliedReturnNo:
        linkedReturn?.display_return_no ||
        appliedReturn?.displayReturnNo ||
        savedSale?.applied_return_no ||
        (appliedReturn?.returnNo ? formatReturnNo(appliedReturn.returnNo) : ""),
      returnItems: receiptReturnItems,
      total: receiptNetAmount,
      paidAmount: receiptReceivedAmount,
      receivedAmount: receiptReceivedAmount,
      balanceAmount: Math.max(0, toNum(paymentTotals.balanceAmount, 0)),
      changeAmount: receiptChangeAmount,
      paymentMethod: receiptPaymentMethod,
      generalTaxVisible: Boolean(receiptCustomization.generalFields?.tax?.visible),
      generalPaidVisible: Boolean(receiptCustomization.generalFields?.paid?.visible),
      generalReceivedVisible: Boolean(receiptCustomization.generalFields?.receivedAmount?.visible),
      generalBalanceVisible: Boolean(receiptCustomization.generalFields?.balanceAmt?.visible),
      generalYouSavedVisible: Boolean(receiptCustomization.generalFields?.youSaved?.visible),
      loyalty: savedSale?.loyalty || null, // points redeemed / earned / balance (sale response)
      vouchers: savedSale?.vouchers || [], // gift vouchers, credit notes and coupons the bill used (sale response)
      footerNote: commonSalesMan ? `Salesman: ${commonSalesMan}` : "",
      message: receiptCustomization.thankYouMessage || DEFAULT_SALES_RECEIPT_MESSAGE,
      billCodeMarkup: await buildReceiptCodeMarkupAsync(displayBillNo, receiptCustomization, "bill"),
      paymentQrMarkup: await buildPaymentQrMarkup(receiptCustomization, {
        billAmount: receiptNetAmount,
        billNo: displayBillNo,
        storeName,
      }),
    };
    const browserReceiptHtml = buildPosSaleReceiptHtml(receiptData, receiptCustomization);

    const isDirectPrint = receiptCustomization.printMode !== "browser";

    if (isDirectPrint) {
      await queuePrintHtml(browserReceiptHtml, {
        label: `POSSale-${billNumber}`,
        docType: "pos_sale_receipt",
        copies: printCopies,
        companyId: authUser?.company_id,
        receiptData,
      });
      return;
    }

    browserPrintHtml(browserReceiptHtml, { copies: printCopies });
  };

  const { print: reprintDocument } = useBillReprint();
  const handlePrintLatestPosDocument = async () => {
    if (!latestPosDocument?.id) return;
    try {
      await reprintLastBill({ api, print: reprintDocument, document: latestPosDocument });
    } catch (err) {
      toast.error(reprintErrorMessage(err) || "Failed to print last document");
    }
  };

  const fetchLatestPosSaleDetail = async () => {
    const listRes = await api.get("/pos-sales", { params: { page: 1, limit: 1 } });
    const first = listRes.data?.data?.[0];
    if (!first?.id) return null;
    const res = await api.get(`/pos-sales/${first.id}`);
    return res.data?.data || null;
  };

  const downloadLastPosSalePdf = async () => {
    setDownloadingPosPdf(true);
    try {
      const saved = await fetchLatestPosSaleDetail();
      const items = saved?.items || [];
      if (!saved || items.length === 0) {
        toast.error("No saved POS bill to download yet");
        return;
      }

      const receiptCustomization = loadSalesReceiptCustomization(authUser?.company_id || "default");
      const companyInfo = await fetchReceiptCompanyInfo(getReceiptCompanyId(saved, { company_id: authUser?.company_id }));
      const savedBillNo = saved.bill_no ?? billNo;
      const displayBillNo = getPosBillBarcodeValue(savedBillNo);

      const receiptItems = items.map((item) => {
        const qty = Math.max(0, toNum(item.quantity, 0));
        const rate = Math.max(0, toNum(item.selling_price, 0));
        const taxPerc = Math.max(0, toNum(item.tax_rate, 0));
        const discountAmount = Math.max(0, toNum(item.discount, 0));
        const amount = round2(toNum(item.subtotal, qty * rate - discountAmount));
        const baseAmount = taxPerc > 0 ? round2(amount / (1 + taxPerc / 100)) : amount;
        const taxAmount = round2(toNum(item.tax_amount, amount - baseAmount));

        return {
          name: String(item.product?.name || item.barcode?.product_name || "-").trim(),
          qty,
          rate,
          taxPerc,
          taxName: item.tax_name || "",
          taxType: item.tax_type || "",
          baseAmount,
          taxAmount,
          discountAmount,
          amount,
          code: item.barcode?.barcode || item.product?.barcode || "",
          hsnCode: item.product?.hsn_code || "",
        };
      });

      const storeName =
        requireReceiptStoreName(companyInfo);

      const receiptData = {
        storeName,
        storeAddress: companyInfo.storeAddress,
        storePhone: companyInfo.storePhone,
        storeGstNo: companyInfo.storeGstNo,
        storeDetails: companyInfo,
        billNo: displayBillNo,
        billBarcode: displayBillNo,
        dateTime: saved.sale_date || new Date().toISOString(),
        cashierName: String(saved.user?.name || authUser?.name || authUser?.email || "").trim(),
        counterName: String(authUser?.counter_name || "").trim(),
        customerName: String(saved.customer?.name || "").trim() || WALKING_CUSTOMER_NAME,
        paperSize: getSalesReceiptPaperSize(receiptCustomization.receiptWidthInches),
        items: receiptItems,
        billAmount: round2(toNum(saved.subtotal, 0)),
        discountAmount: round2(toNum(saved.discount_amount, 0)),
        taxAmount: round2(toNum(saved.tax_amount, 0)),
        returnAdjustment: 0,
        refundAmount: 0,
        appliedReturnNo: "",
        returnItems: [],
        total: round2(toNum(saved.grand_total, 0)),
        paidAmount: round2(toNum(saved.paid_amount, 0)),
        receivedAmount: round2(toNum(saved.paid_amount, 0)),
        balanceAmount: Math.max(0, round2(toNum(saved.grand_total, 0) - toNum(saved.paid_amount, 0))),
        changeAmount: round2(toNum(saved.change_amount, 0)),
        paymentMethod: String(saved.payment_mode || "Cash").trim(),
        generalTaxVisible: Boolean(receiptCustomization.generalFields?.tax?.visible),
        generalPaidVisible: Boolean(receiptCustomization.generalFields?.paid?.visible),
        generalReceivedVisible: Boolean(receiptCustomization.generalFields?.receivedAmount?.visible),
        generalBalanceVisible: Boolean(receiptCustomization.generalFields?.balanceAmt?.visible),
        generalYouSavedVisible: Boolean(receiptCustomization.generalFields?.youSaved?.visible),
        loyalty: saved?.loyalty || null, // points redeemed / earned / balance (sale response)
        vouchers: saved?.vouchers || [], // gift vouchers, credit notes and coupons the bill used (sale response)
        footerNote: "",
        message: receiptCustomization.thankYouMessage || DEFAULT_SALES_RECEIPT_MESSAGE,
        billCodeMarkup: await buildReceiptCodeMarkupAsync(displayBillNo, receiptCustomization, "bill"),
        paymentQrMarkup: await buildPaymentQrMarkup(receiptCustomization, {
          billAmount: round2(toNum(saved.grand_total, 0)),
          billNo: displayBillNo,
          storeName,
        }),
      };

      const html = buildPosSaleReceiptHtml(receiptData, receiptCustomization);
      await downloadHtmlAsPdf(html, `pos-sale-${savedBillNo}.pdf`, { paperSize: receiptData.paperSize });
    } catch (err) {
      toast.error(err?.response?.data?.message || err?.message || "Failed to load last bill for PDF");
    } finally {
      setDownloadingPosPdf(false);
    }
  };

  const saveInFlight = useRef(false);
  const checkoutAttempt = useRef(null);

  const finishSavedSale = (saved, shouldPrint, savedLabel) => {
    toast.success(savedLabel);
    const printing = shouldPrint ? printSaleReceipt(saved) : Promise.resolve();
    printing.catch(error => toast.error(`Sale saved, but receipt was not printed. ${error.message || "Please retry printing."}`));
    const sold = new Map();
    cart.forEach(line => sold.set(line.stockId, (sold.get(line.stockId) || 0) + toNum(line.qty, 0)));
    setStockRows(rows => rows.map(row => ({ ...row, qty: Math.max(0, row.qty - (sold.get(row.id) || 0)) })));
    void reduceOfflineStock(posOffline.scope, cart).catch(() => {});
    handleResetEntry();
    checkoutAttempt.current = null;
  };

  // The offline pack, if this till has one to number bills from.
  const readyOfflinePack = async () => {
    const pack = posOffline.scope ? await getOfflinePack(posOffline.scope).catch(() => null) : null;
    return pack?.series?.code ? pack : null;
  };

  // The server can't be reached: number the bill from this counter's offline series and queue it.
  // A save that timed out keeps its checkout key, so if it did land the sync returns that sale.
  const saveSaleOffline = async (attempt, shouldPrint, pack) => {
    const reason = offlineBlockReason(attempt.payload, cart, pack);
    if (reason) {
      toast.error(`Offline: ${reason}`);
      return;
    }
    const billedAt = attempt.payload.saleAt || new Date().toISOString();
    attempt.offlineNumber ||= await mintOfflineNumber(posOffline.scope, pack);
    const { invoiceNo, billNo: offlineBillNo } = attempt.offlineNumber;
    const storeId = sessionStorage.getItem("activeStoreId") || authUser?.store_id;
    const payload = { ...attempt.payload, offline: { invoiceNo, billedAt } };
    const sale = buildOfflineSale(payload, { invoiceNo, billNo: offlineBillNo, billedAt, storeId, counterName: authUser?.counter_name, lines: cart });
    await queueOfflineBill({ scope: posOffline.scope, userId: authUser?.id, storeId, target: attempt.target, payload, sale });
    finishSavedSale(sale, shouldPrint, `Saved offline (Bill #${offlineBillNo}). It syncs when the server is back.`);
  };

  const handleSaveSale = async ({
    shouldPrint = false,
    paymentFormOverride,
    allowUnsettledWithoutPayment = posCheckoutPrefs.saleSaveAs === "unsettled",
    approvalTokens,
  } = {}) => {
    if (saveInFlight.current) return;
    if (!authUser?.counter_id) {
      setCounterAssignmentOpen(true);
      toast.error("Please assign a counter before checkout");
      return;
    }
    const built =
      paymentFormOverride !== undefined
        ? buildSavePayload(paymentFormOverride, { allowUnsettledWithoutPayment })
        : buildSavePayload(undefined, { allowUnsettledWithoutPayment });
    if (!built) return;
    const payload = withApprovalTokens(built, approvalTokens);

    checkoutAttempt.current = prepareCheckoutAttempt(checkoutAttempt.current, payload, [authUser?.id, sessionStorage.getItem("activeStoreId"), authUser?.company_id, authUser?.store_id, authUser?.counter_id]);
    const attempt = checkoutAttempt.current;

    saveInFlight.current = true;
    setSaving(true);
    try {
      const offlinePack = posOffline.offline ? await readyOfflinePack() : null;
      if (offlinePack) {
        await saveSaleOffline(attempt, shouldPrint, offlinePack);
        return;
      }
      const res = await api.post("/pos-sales", attempt.payload, { __posRetryTarget: attempt.target });
      const saved = res.data?.data;
      const savedBillNo = saved?.bill_no;
      setLatestPosDocument(saved ? { type: "sale", ...saved } : null);
      finishSavedSale(saved, shouldPrint, `POS saved successfully (Bill #${formatSaleBillNo(savedBillNo)})`);
      void loadNextBillNo();
    } catch (err) {
      // Keep an uncertain write on the same node. Retrying it on another DB
      // could create a second invoice before store sync catches up.
      if (err?.config?.__routingTarget) attempt.target = err.config.__routingTarget;
      const offlinePack = isNetworkFailure(err) ? await readyOfflinePack() : null;
      if (offlinePack) {
        posOffline.markOffline();
        try {
          await saveSaleOffline(attempt, shouldPrint, offlinePack);
        } catch (offlineError) {
          toast.error(offlineError.message || "Could not save the bill offline. Keep this page open and retry.");
        }
        return;
      }
      // No offline pack on this till: keep the same key so the cashier can retry this bill online.
      if (billingGate.handleError(err)) return;
      if (isApprovalRequired(err)) {
        // Nothing was saved; the dialog retries this same checkout once a supervisor approves.
        setApprovalRequirement({ ...approvalRequirementFrom(err), retry: { shouldPrint, paymentFormOverride, allowUnsettledWithoutPayment, approvalTokens } });
        return;
      }
      toast.error(err?.response?.data?.message || (!err?.config && err?.message) || "Failed to save POS sale");
    } finally {
      saveInFlight.current = false;
      setSaving(false);
    }
  };

  const requestCheckout = (shouldPrint = false) => {
    if (pendingScans > 0) { toast.info("Please wait for the scanned product to finish loading."); return; }
    if (saving || saveInFlight.current || !validateSaleEntry()) return;
    return runPosCheckout({ prefs: posCheckoutPrefs, shouldPrint, openPaymentDialog,
      saveSale: handleSaveSale, quickPaymentForm: buildQuickPaymentFormSnapshot });
  };

  const handleDeleteLastSavedSale = async () => {
    if (!latestPosDocument?.id) return;
    const deletePath = getLatestPosDocumentDeletePath(latestPosDocument);
    if (!deletePath) {
      toast.error("This document type cannot be deleted from POS Sale");
      return;
    }

    try {
      setDeletingLatestDocument(true);
      await api.delete(deletePath);
      if (latestPosDocument.type === "return") {
        toast.success(
          `Return #${latestPosDocument.display_return_no || formatReturnNo(latestPosDocument.return_no)} cancelled`
        );
      } else {
        toast.success(
          `Bill #${formatSaleBillNo(latestPosDocument.bill_no || latestPosDocument.id)} cancelled`
        );
      }
      setLatestPosDocument(null);
      await Promise.all([loadMasterData(), loadNextBillNo(), refreshLatestPosDocument()]);
    } catch (err) {
      toast.error(
        err?.response?.data?.message ||
          (latestPosDocument.type === "return" ? "Failed to cancel POS return" : "Failed to delete POS sale")
      );
    } finally {
      setDeletingLatestDocument(false);
    }
  };

  const runPosSearch = useCallback((overrideFilters = null, pageOverride = 1, limitOverride = searchLimit) => {
    const filters = resolvePosSearchFilters(overrideFilters);
    const params = {};
    if (String(filters.search || "").trim()) params.search = filters.search;
    if (String(filters.billNo || "").trim()) params.billNo = filters.billNo;
    if (String(filters.customerName || "").trim()) params.customerName = filters.customerName;
    if (String(filters.product || "").trim()) params.product = filters.product;
    if (String(filters.barcode || "").trim()) params.barcode = filters.barcode;
    loadSearchGrid(params, pageOverride, limitOverride);
  }, [loadSearchGrid, searchLimit, resolvePosSearchFilters]);

  const loadAllPosSearchRows = useCallback(async (overrideFilters = null) => {
    const filters = resolvePosSearchFilters(overrideFilters);
    const params = {};
    if (String(filters.search || "").trim()) params.search = filters.search;
    if (String(filters.billNo || "").trim()) params.billNo = filters.billNo;
    if (String(filters.customerName || "").trim()) params.customerName = filters.customerName;
    if (String(filters.product || "").trim()) params.product = filters.product;
    if (String(filters.barcode || "").trim()) params.barcode = filters.barcode;

    return fetchAllRows("/pos-sales", { params });
  }, [resolvePosSearchFilters]);

  const openSearchPage = async () => {
    setShowSearchPage(true);
    setSearchPage(1);
    const empty = { search: "", billNo: "", customerName: "", product: "", barcode: "" };
    setSearchFilters(empty);
    await runPosSearch(empty, 1, searchLimit);
  };

  const handleServerSearch = useCallback(({ query, field }) => {
    const normalizedQuery = String(query || "").trim();
    const normalizedField = String(field || "all").trim();
    setSearchFilters((prev) => {
      const nextFilters = {
        ...prev,
        search: "",
        billNo: "",
        customerName: "",
        product: "",
        barcode: "",
      };

      if (normalizedField === "bill_no") nextFilters.billNo = normalizedQuery;
      else if (normalizedField === "customer_name") nextFilters.customerName = normalizedQuery;
      else if (normalizedField === "products") nextFilters.product = normalizedQuery;
      else if (normalizedField === "barcodes") nextFilters.barcode = normalizedQuery;
      else nextFilters.search = normalizedQuery;

      runPosSearch(nextFilters, 1, searchLimit);
      return nextFilters;
    });
    setSearchPage(1);
  }, [runPosSearch, searchLimit, setSearchPage]);

  const renderEntryPage = () => (
    <Box
      sx={{
        display: { xs: "flex", xl: "grid" },
        flexDirection: "column",
        gap: 1,
        flex: { xl: 1 },
        minHeight: { xl: 0 },
        gridTemplateColumns: { xl: "minmax(0,1fr) 300px" },
        alignItems: { xl: "stretch" },
      }}
    >
      <Box sx={{ minWidth: 0, display: { xl: "flex" }, minHeight: { xl: 0 } }}>
        <Box
          sx={{
            width: "100%",
            bgcolor: "background.paper",
            border: 1,
            borderColor: "grey.300",
            borderRadius: "7px",
            boxShadow: 1,
            overflow: "hidden",
            display: { xl: "flex" },
            height: { xl: "100%" },
            minHeight: { xl: 0 },
            flexDirection: { xl: "column" },
          }}
        >
          <Box sx={{ borderBottom: 1, borderColor: "divider", bgcolor: "background.paper", px: 1.5, py: 1.5 }}>
            <Stack direction="row" sx={{ flexWrap: "wrap", alignItems: "flex-end", gap: 1 }}>
              <Box sx={{ width: "100%", minWidth: { md: 220 }, flex: 1 }}>
                <Box sx={{ mb: 0.5, display: "flex", alignItems: "center" }}>
                  <Typography component="label" sx={{ display: "block", fontSize: TYPE.label, fontWeight: 700, color: "error.main" }}>Barcode</Typography>
                  <BillingShortcutsHelp />
                </Box>
                <TextField
                  inputRef={barcodeInputRef}
                  type="text"
                  value={addBarcode}
                  disabled={applyingReturn}
                  onChange={(e) => setAddBarcode(e.target.value)}
                  onKeyDown={handleBarcodeKeyDown}
                  placeholder={applyingReturn ? "Fetching return..." : "Scan / enter barcode"}
                  // Enter here is a scan or a shortcut (C, D, 0) handled above; the layout's
                  // Enter-to-next-field must not also move focus to (and open) the product picker.
                  slotProps={{ htmlInput: { "data-enter-ignore": "true" } }}
                  size="small"
                  fullWidth
                  sx={{ "& .MuiInputBase-input": { fontSize: TYPE.small, py: 0.75 } }}
                />
              </Box>
              {posCheckoutPrefs.salespersonScan && (() => {
                const waitingLine = cart.find((line) => line.lineId === awaitingSalespersonId && !line.salesManId);
                return (
                  <Box sx={{ width: "100%", minWidth: { md: 220 }, flex: 1 }}>
                    <Typography component="label" htmlFor="pos-salesperson" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 700, color: waitingLine ? "warning.main" : "error.main" }}>
                      Salesperson
                    </Typography>
                    <TextField
                      id="pos-salesperson"
                      inputRef={salespersonInputRef}
                      value={salespersonValue}
                      onChange={(e) => setSalespersonValue(e.target.value)}
                      onKeyDown={handleSalespersonKeyDown}
                      placeholder={waitingLine ? `Scan salesperson for ${waitingLine.productName}` : "Scan employee sticker"}
                      slotProps={{ htmlInput: { "data-enter-ignore": "true", "aria-label": "Salesperson" } }}
                      size="small"
                      fullWidth
                      color={waitingLine ? "warning" : "primary"}
                      focused={waitingLine ? true : undefined}
                      sx={{ "& .MuiInputBase-input": { fontSize: TYPE.small, py: 0.75 } }}
                    />
                  </Box>
                );
              })()}
              <Box sx={{ width: "100%", minWidth: { md: 240 }, flex: 1 }}>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 700, color: "error.main" }}>{allowSaleWithoutStock ? "Product (All Stock Levels)" : "Product (In Stock)"}</Typography>
                <AsyncSearchSelect
                  name="posProduct"
                  value={addProductKey}
                  onChange={e => setAddProductKey(e.target.value)}
                  options={productOptions}
                  onAsyncSearch={searchStockProducts}
                  placeholder="Select product"
                  searchPlaceholder="Search product, code or barcode"
                />
              </Box>
              <Box sx={{ width: 112 }}>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 700, color: "error.main" }}>Qty</Typography>
                <TextField
                  type="number"
                  slotProps={{ htmlInput: { min: 1 } }}
                  value={addQty}
                  onChange={(e) => setAddQty(e.target.value)}
                  onKeyDown={(e) => {
                    if (e.key === "Enter") {
                      e.preventDefault();
                      handleAddLine();
                    }
                  }}
                  size="small"
                  fullWidth
                  sx={{ "& .MuiInputBase-input": { fontSize: TYPE.small, py: 0.75 } }}
                />
              </Box>
              <Box sx={{ width: 40 }}>
                <Button
                  onClick={handleAddLine}
                  disabled={applyingReturn}
                  className="glass-btn glass-btn-primary"
                  aria-label="Add product"
                  sx={{ height: "34px", width: "100%", minWidth: 0, p: 0 }}
                >
                  <PlusCircle size={16} />
                </Button>
              </Box>
              <Box sx={{ flexShrink: 0 }}>
                <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 700, color: "error.main", whiteSpace: "nowrap" }}>Qty / Pcs</Typography>
                <Box
                  data-testid="pos-qty-pcs"
                  aria-label={`Quantity ${cartQtyLabel}, ${displayCartLines.length} lines`}
                  sx={(theme) => ({ height: 34, minWidth: 96, px: 1.5, display: "flex", alignItems: "center", justifyContent: "center", gap: 0.75,
                    borderRadius: 1, border: 1, borderColor: alpha(theme.palette.primary.main, 0.4), bgcolor: alpha(theme.palette.primary.main, 0.08),
                    color: "primary.main", fontWeight: 800, fontSize: TYPE.posRow, whiteSpace: "nowrap", fontVariantNumeric: "tabular-nums" })}
                >
                  {cartQtyLabel}
                  <Box component="span" sx={{ color: "text.secondary", fontWeight: 600 }}>/</Box>
                  {displayCartLines.length}
                </Box>
              </Box>
            </Stack>
            {selectedStockHint ? <Typography sx={{ mt: 1, fontSize: TYPE.small, color: "text.secondary" }}>{selectedStockHint}</Typography> : null}
          </Box>

          <Box sx={{ flex: 1, minHeight: 0, overflowX: "auto" }}>
            <Box sx={{ display: "flex", height: { xs: 420, xl: "100%" }, minHeight: { xs: 420, xl: 0 }, flexDirection: "column", minWidth: POS_TABLE_MIN_WIDTH }}>
              <Box sx={{ display: "flex", borderBottom: 1, borderColor: "divider", bgcolor: (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.24 : 0.12), fontSize: { xs: 10, md: 14, lg: 16 }, fontWeight: 600, color: "text.secondary" }}>
                <Box sx={posSalesColCellSx("sNo", { textAlign: "center" })}>S.No</Box>
                <Box sx={posSalesColCellSx("barcode")}>Barcode</Box>
                <Box sx={posSalesColCellSx("product")}>Product</Box>
                <Box sx={posSalesColCellSx("qty", { textAlign: "center" })}>Qty</Box>
                <Box sx={posSalesColCellSx("price", { textAlign: "right" })}>Price</Box>
                <Box sx={posSalesColCellSx("tax", { textAlign: "right" })}>Tax%</Box>
                <Box sx={posSalesColCellSx("discount", { textAlign: "right" })}>Discount</Box>
                <Box sx={posSalesColCellSx("total", { textAlign: "right" })}>Total</Box>
                <Box sx={posSalesColCellSx("salesMan")}>Salesman</Box>
                <Box sx={{ px: 0.75, py: 0.75, width: POS_TABLE_COLS.action, flexShrink: 0, textAlign: "center" }}>Action</Box>
              </Box>

              <Box sx={{ display: "flex", borderBottom: 1, borderColor: "divider", bgcolor: (theme) => alpha(theme.palette.info.main, theme.palette.mode === "dark" ? 0.12 : 0.06) }}>
                <Box sx={posSalesColCellSx("sNo")} />
                <Box sx={posSalesColCellSx("barcode")}>
                  <Box
                    component="input"
                    type="text"
                    value={lineFilterDraft.barcode}
                    onChange={(e) => handleLineFilterDraftChange("barcode", e.target.value)}
                    onKeyDown={handleLineFilterKeyDown}
                    placeholder="Search barcode"
                    sx={posSalesFilterInputSx}
                  />
                </Box>
                <Box sx={posSalesColCellSx("product")}>
                  <Box
                    component="input"
                    type="text"
                    value={lineFilterDraft.productName}
                    onChange={(e) => handleLineFilterDraftChange("productName", e.target.value)}
                    onKeyDown={handleLineFilterKeyDown}
                    placeholder="Search product"
                    sx={posSalesFilterInputSx}
                  />
                </Box>
                <Box sx={posSalesColCellSx("qty")}>
                  <Box
                    component="input"
                    type="text"
                    value={lineFilterDraft.qty}
                    onChange={(e) => handleLineFilterDraftChange("qty", e.target.value)}
                    onKeyDown={handleLineFilterKeyDown}
                    placeholder="Qty"
                    sx={{ ...posSalesFilterInputSx, textAlign: "center" }}
                  />
                </Box>
                <Box sx={posSalesColCellSx("price")}>
                  <Box
                    component="input"
                    type="text"
                    value={lineFilterDraft.price}
                    onChange={(e) => handleLineFilterDraftChange("price", e.target.value)}
                    onKeyDown={handleLineFilterKeyDown}
                    placeholder="Price"
                    sx={{ ...posSalesFilterInputSx, textAlign: "right" }}
                  />
                </Box>
                <Box sx={posSalesColCellSx("tax")}>
                  <Box
                    component="input"
                    type="text"
                    value={lineFilterDraft.tax}
                    onChange={(e) => handleLineFilterDraftChange("tax", e.target.value)}
                    onKeyDown={handleLineFilterKeyDown}
                    placeholder="Tax"
                    sx={{ ...posSalesFilterInputSx, textAlign: "right" }}
                  />
                </Box>
                <Box sx={posSalesColCellSx("discount")}>
                  <Box
                    component="input"
                    type="text"
                    value={lineFilterDraft.discount}
                    onChange={(e) => handleLineFilterDraftChange("discount", e.target.value)}
                    onKeyDown={handleLineFilterKeyDown}
                    placeholder="Discount"
                    sx={{ ...posSalesFilterInputSx, textAlign: "right" }}
                  />
                </Box>
                <Box sx={posSalesColCellSx("total")}>
                  <Box
                    component="input"
                    type="text"
                    value={lineFilterDraft.total}
                    onChange={(e) => handleLineFilterDraftChange("total", e.target.value)}
                    onKeyDown={handleLineFilterKeyDown}
                    placeholder="Total"
                    sx={{ ...posSalesFilterInputSx, textAlign: "right" }}
                  />
                </Box>
                <Box sx={posSalesColCellSx("salesMan")}>
                  <Box
                    component="input"
                    type="text"
                    value={lineFilterDraft.salesManName}
                    onChange={(e) => handleLineFilterDraftChange("salesManName", e.target.value)}
                    onKeyDown={handleLineFilterKeyDown}
                    placeholder="Salesman"
                    sx={posSalesFilterInputSx}
                  />
                </Box>
                <Box sx={{ px: 0.75, py: 0.75, width: POS_TABLE_COLS.action, flexShrink: 0 }} />
              </Box>

              <Box sx={{ flex: 1, minHeight: 0, overflowY: "auto" }} style={{ scrollbarGutter: "stable" }}>
                {displayCartLines.length === 0 ? (
                  <Box sx={{ display: "flex", height: "100%", alignItems: "center", justifyContent: "center", py: 8, textAlign: "center", fontSize: EMPTY_CART_FONT, fontWeight: 500, color: "text.disabled" }}>
                    No products added yet.
                  </Box>
                ) : filteredCartLines.length === 0 ? (
                  <Box sx={{ display: "flex", height: "100%", alignItems: "center", justifyContent: "center", py: 8, textAlign: "center", fontSize: EMPTY_CART_FONT, fontWeight: 500, color: "text.disabled" }}>
                    No matching products found.
                  </Box>
                ) : (
                  filteredCartLines.map((line) => {
                    const isLineEditable = editingLineId === line.lineId;
                    const isReturnDisplayLine = Boolean(line.isReturnDisplayLine);
                    return (
                      <Box key={line.lineId} sx={[{ display: "flex", borderBottom: 1, borderColor: "divider", fontSize: { xs: 11, md: 16, lg: 18 }, "&:hover": { bgcolor: "action.hover" } }, shortByStock.has(line.stockId) && noStockRowSx]}>
                        <Box sx={posSalesColCellSx("sNo", { textAlign: "center" })}>
                          {displayCartLines.indexOf(line) + 1}
                        </Box>
                        <Box sx={posSalesColCellSx("barcode")}>
                          <Box sx={{ display: "-webkit-box", WebkitLineClamp: 2, WebkitBoxOrient: "vertical", overflow: "hidden", wordBreak: "break-all", fontFamily: "monospace", lineHeight: 1.2 }}>
                            {line.barcode || "-"}
                          </Box>
                        </Box>
                        <Box sx={posSalesColCellSx("product")}>
                          <Box sx={{ display: "-webkit-box", WebkitLineClamp: 2, WebkitBoxOrient: "vertical", overflow: "hidden", wordBreak: "break-word" }}>{line.productName}</Box>
                          <NoStockChip shortQty={shortByStock.get(line.stockId)} />
                          {line.isGift ? <Box component="span" sx={{ fontSize: { xs: 10, md: 12.25, lg: 14 }, fontWeight: 700, color: "success.main" }}>Gift (free)</Box> : null}
                          {isReturnDisplayLine ? (
                            <Box sx={{ fontSize: { xs: 10, md: 12.25, lg: 14 }, color: "text.disabled" }}>{line.salesManName}</Box>
                          ) : null}
                        </Box>
                        <Box sx={posSalesColCellSx("qty", { textAlign: "center" })}>
                          {isReturnDisplayLine || !isLineEditable ? (
                            line.qty
                          ) : (
                            <Box
                              component="input"
                              type="number"
                              min="1"
                              step="1"
                              value={line.qty}
                              onChange={(e) => handleLineQtyChange(line.lineId, e.target.value)}
                              sx={{ width: "100%", borderRadius: "3.5px", border: 1, borderColor: "grey.300", bgcolor: "background.paper", color: "text.primary", px: 0.75, py: 0.5, textAlign: "center", fontSize: { xs: 11, md: 16, lg: 18 } }}
                            />
                          )}
                        </Box>
                        <Box sx={posSalesColCellSx("price")}>
                          {isReturnDisplayLine || !isLineEditable ? (
                            <Box sx={{ textAlign: "right" }}>{formatMoney(line.price)}</Box>
                          ) : (
                            <Box
                              component="input"
                              type="number"
                              min="0"
                              step="0.01"
                              value={line.price}
                              onChange={(e) => handleLineValueChange(line.lineId, "price", e.target.value)}
                              sx={{ width: "100%", borderRadius: "3.5px", border: 1, borderColor: "grey.300", bgcolor: "background.paper", color: "text.primary", px: 0.75, py: 0.5, textAlign: "right", fontSize: { xs: 11, md: 16, lg: 18 } }}
                            />
                          )}
                        </Box>
                        <Box sx={posSalesColCellSx("tax")}>
                          <Box sx={{ textAlign: "right" }}>{toNum(line.tax, 0).toFixed(2)}</Box>
                        </Box>
                        <Box sx={posSalesColCellSx("discount")}>
                          {isReturnDisplayLine || !isLineEditable ? (
                            <Box sx={{ textAlign: "right" }}>{formatMoney(line.discount)}</Box>
                          ) : (
                            <Box
                              component="input"
                              type="number"
                              min="0"
                              step="0.01"
                              value={line.discount}
                              onChange={(e) => handleLineValueChange(line.lineId, "discount", e.target.value)}
                              sx={{ width: "100%", borderRadius: "3.5px", border: 1, borderColor: "grey.300", bgcolor: "background.paper", color: "text.primary", px: 0.75, py: 0.5, textAlign: "right", fontSize: { xs: 11, md: 16, lg: 18 } }}
                            />
                          )}
                        </Box>
                        <Box sx={posSalesColCellSx("total", { textAlign: "right", fontWeight: 500 })}>{formatMoney(line.total)}</Box>
                        <Box sx={posSalesColCellSx("salesMan", { overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" })}>
                          {isReturnDisplayLine ? "-" : (line.salesManName || "-")}
                        </Box>
                        <Box sx={{ px: 0.5, py: 0.75, width: POS_TABLE_COLS.action, flexShrink: 0 }}>
                          {isReturnDisplayLine ? null : (
                            <Stack direction="row" sx={{ width: "100%", alignItems: "center", justifyContent: "center", gap: 0.5 }}>
                              <IconButton
                                onClick={() => toggleLineEdit(line.lineId)}
                                className={isLineEditable ? "glass-btn glass-btn-warning" : "glass-btn glass-btn-secondary"}
                                sx={{ height: 36, width: 36, flexShrink: 0, borderRadius: "3.5px", p: 0.75 }}
                                aria-label={isLineEditable ? "Lock row editing" : "Edit row"}
                                title={isLineEditable ? "Lock row editing" : "Edit qty, price and discount"}
                              >
                                <Pencil size={20} style={{ color: "#334155" }} />
                              </IconButton>
                              <IconButton
                                onClick={() => handleToggleGift(line.lineId)}
                                className={line.isGift ? "glass-btn glass-btn-success" : "glass-btn glass-btn-secondary"}
                                sx={{ height: 36, width: 36, flexShrink: 0, borderRadius: "3.5px", p: 0.75 }}
                                aria-label={line.isGift ? `Remove gift from ${line.productName}` : `Give ${line.productName} as a gift`}
                                aria-pressed={Boolean(line.isGift)}
                                title={line.isGift ? "Gift: given free. Click to charge for it again" : "Give this item free as a gift"}
                              >
                                <Gift size={20} style={{ color: "#334155" }} />
                              </IconButton>
                              <IconButton
                                onClick={() => openSalesManDialog(line)}
                                className={line.salesManId ? "glass-btn glass-btn-success" : "glass-btn glass-btn-primary"}
                                sx={{ height: 36, width: 36, flexShrink: 0, borderRadius: "3.5px", p: 0.75 }}
                                aria-label="Assign sales man"
                                title={line.salesManId ? `Salesperson: ${line.salesManName || line.salesManCode || line.salesManId}` : "Assign salesperson"}
                              >
                                <UserRound size={20} style={{ color: "#334155" }} />
                              </IconButton>
                              <IconButton
                                onClick={() => handleRemoveLine(line.lineId)}
                                className="glass-btn glass-btn-danger"
                                sx={{ height: 36, width: 36, flexShrink: 0, borderRadius: "3.5px", p: 0.75 }}
                                aria-label="Remove line"
                              >
                                <Trash2 size={20} style={{ color: "#334155" }} />
                              </IconButton>
                            </Stack>
                          )}
                        </Box>
                      </Box>
                    );
                  })
                )}
              </Box>

              <Box sx={{ display: "flex", borderTop: 1, borderColor: "divider", bgcolor: "action.hover", fontSize: { xs: 11, md: 16, lg: 18 }, fontWeight: 700, color: "text.secondary" }}>
                <Box sx={posSalesColCellSx("sNo", { textAlign: "center" })}>-</Box>
                <Box sx={posSalesColCellSx("barcode")} />
                <Box sx={posSalesColCellSx("product")} />
                <Box sx={posSalesColCellSx("qty", { textAlign: "center", color: "error.main" })}>
                  {displayCartLines.reduce((sum, line) => sum + toNum(line.qty, 0), 0)}
                </Box>
                <Box sx={posSalesColCellSx("price")} />
                <Box sx={posSalesColCellSx("tax")} />
                <Box sx={posSalesColCellSx("discount", { textAlign: "right", color: "error.main" })}>{formatMoney(summary.totalDiscount)}</Box>
                <Box sx={posSalesColCellSx("total", { textAlign: "right", color: "error.main" })}>{formatMoney(summary.amount)}</Box>
                <Box sx={posSalesColCellSx("salesMan")} />
                <Box sx={{ px: 0.75, py: 0.75, width: POS_TABLE_COLS.action, flexShrink: 0 }} />
              </Box>
            </Box>
          </Box>
        </Box>
      </Box>

      <Box sx={{ width: "100%", display: { xl: "flex" }, minHeight: { xl: 0 } }}>
        <Box sx={{ width: "100%", bgcolor: "background.paper", border: 1, borderColor: "grey.300", borderRadius: "7px", boxShadow: 1, p: 1.5, display: { xl: "flex" }, height: { xl: "100%" }, flexDirection: { xl: "column" } }}>
          <Box sx={{ borderBottom: 1, borderColor: "divider", pb: 1 }}>
            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between", gap: 1.5, fontSize: TYPE.small }}>
              <LiveDateTime billingDate={billingDate} />
            </Stack>
          </Box>

          <Box sx={{ display: "flex", flexDirection: "column", gap: 0.75, borderBottom: 1, borderColor: "divider", py: 0.75 }}>
            <Box sx={{ display: "grid", gap: 1, gridTemplateColumns: { md: "minmax(0,1fr) 96px" } }}>
              <Box sx={{ display: "flex", flexDirection: "column", gap: 0.75 }}>
                <Box>
                  <Typography component="label" sx={{ mb: 0.25, display: "block", fontSize: TYPE.label, fontWeight: 700, textTransform: "uppercase", letterSpacing: 0.5, color: "text.secondary" }}>Customer Number</Typography>
                  <TextField
                    type="text"
                    value={newCustomer.mobileNo}
                    onChange={(e) => handleCustomerNumberChange(e.target.value)}
                    onBlur={(e) => { if (!existingCustomerId) lookupCustomerNumberOnce(e.target.value); }}
                    onKeyDown={(e) => {
                      if (e.key === "Enter") {
                        e.preventDefault();
                        clearTimeout(customerLookupTimer.current);
                        lastLookedUpNumber.current = String(e.target.value || "").replace(/\D/g, "");
                        handleCustomerNumberLookup(e.target.value);
                      }
                    }}
                    slotProps={{ htmlInput: { "aria-label": "Customer Number", inputMode: "tel" } }}
                    placeholder="Write customer number and press Enter"
                    size="small"
                    fullWidth
                    sx={{ "& .MuiInputBase-input": { fontSize: TYPE.small, py: 0.5 } }}
                  />
                </Box>
                <Box>
                  <Typography component="label" sx={{ mb: 0.25, display: "block", fontSize: TYPE.label, fontWeight: 700, textTransform: "uppercase", letterSpacing: 0.5, color: "text.secondary" }}>Customer Name</Typography>
                  <TextField
                    type="text"
                    value={newCustomer.name}
                    onChange={(e) => handleCustomerNamePanelChange(e.target.value)}
                    placeholder="Customer name"
                    size="small"
                    fullWidth
                    sx={{ "& .MuiInputBase-input": { fontSize: TYPE.small, py: 0.5 } }}
                  />
                </Box>
                {creditEnabled ? (
                  <Box>
                    <Typography component="label" sx={{ mb: 0.25, display: "block", fontSize: TYPE.label, fontWeight: 700, textTransform: "uppercase", letterSpacing: 0.5, color: "text.secondary" }}>Remarks</Typography>
                    <TextField
                      type="text"
                      value={creditRemarks}
                      onChange={(event) => setCreditRemarks(event.target.value)}
                      placeholder="Remarks"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { fontSize: TYPE.small, py: 0.5 } }}
                    />
                  </Box>
                ) : null}
              </Box>

              <Box sx={{ display: "flex", flexDirection: "column", gap: 1, pt: { xs: 0, md: 3 } }}>
                <Stack component="label" direction="row" sx={{ alignItems: "center", justifyContent: "space-between", gap: 1, fontSize: TYPE.label, fontWeight: 700, textTransform: "uppercase", letterSpacing: 0.5, color: "text.secondary" }}>
                  <Box component="span">Credit</Box>
                  <Checkbox
                    checked={creditEnabled}
                    disabled={!hasCreditEligibleCustomer}
                    onChange={(event) => {
                      const checked = event.target.checked;
                      setCreditEnabled(checked);
                      if (!checked) setCreditRemarks("");
                    }}
                    size="small"
                    sx={{ p: 0 }}
                  />
                </Stack>
                <Stack component="label" direction="row" sx={{ alignItems: "center", justifyContent: "space-between", gap: 1, fontSize: TYPE.label, fontWeight: 700, textTransform: "uppercase", letterSpacing: 0.5, color: "text.secondary" }}>
                  <Box component="span">IGST</Box>
                  <Checkbox
                    checked={igstEnabled}
                    onChange={(event) => {
                      const checked = event.target.checked;
                      setIgstEnabled(checked);
                      if (!checked) setPlaceOfSupplyStateId("");
                    }}
                    size="small"
                    sx={{ p: 0 }}
                  />
                </Stack>
              </Box>
            </Box>

            {igstEnabled ? (
              <Box>
                <Typography component="label" sx={{ mb: 0.25, display: "block", fontSize: TYPE.label, fontWeight: 700, textTransform: "uppercase", letterSpacing: 0.5, color: "text.secondary" }}>
                  Place Of Supply
                </Typography>
                <TextField
                  select
                  value={placeOfSupplyStateId}
                  onChange={(event) => setPlaceOfSupplyStateId(event.target.value)}
                  size="small"
                  fullWidth
                  sx={{ "& .MuiInputBase-input": { fontSize: TYPE.small, py: 0.5 } }}
                >
                  <MenuItem value="">Select state</MenuItem>
                  {customerConfigOptions.states.map((row) => (
                    <MenuItem key={row.value} value={row.value}>
                      {row.label}
                    </MenuItem>
                  ))}
                </TextField>
              </Box>
            ) : null}
          </Box>

          <Box sx={{ borderTop: 1, borderColor: "divider", py: 1.5 }}>
            <Box sx={{ overflow: "hidden", borderRadius: "3.5px", border: 1, borderColor: "divider" }}>
              <Box sx={{ display: "grid", gridTemplateColumns: "1.1fr 0.9fr 72px", borderBottom: 1, borderColor: "divider", bgcolor: "action.hover", fontSize: TYPE.small, fontWeight: 700, textTransform: "uppercase", letterSpacing: 0.5, color: "text.secondary" }}>
                <Box sx={{ px: 1, py: 1 }}>Last Bill</Box>
                <Box sx={{ borderLeft: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>Amount</Box>
                <Box sx={{ borderLeft: 1, borderColor: "divider", px: 1, py: 1, textAlign: "center" }}>Action</Box>
              </Box>
              <Box sx={{ height: 112, overflowY: "auto" }}>
                {latestPosDocument ? (
                  <Box sx={{ display: "grid", gridTemplateColumns: "1.1fr 0.9fr 72px", alignItems: "center", fontSize: TYPE.small, color: "text.secondary" }}>
                    <Box sx={{ px: 1, py: 1, fontWeight: 600 }}>
                      {formatLatestPosDocumentNumber(latestPosDocument)}
                    </Box>
                    <Box sx={{ borderLeft: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right", fontWeight: 600 }}>
                      {formatMoney(latestPosDocument.amount || 0)}
                    </Box>
                    <Box sx={{ borderLeft: 1, borderColor: "divider", px: 0.5, py: 0.75 }}>
                      <Stack direction="row" sx={{ alignItems: "center", justifyContent: "center", gap: 1 }}>
                        <IconButton
                          type="button"
                          onClick={handlePrintLatestPosDocument}
                          size="small"
                          sx={{ color: "primary.main", "&:hover": { color: "primary.dark" } }}
                          title={latestPosDocument.type === "return" ? "Print last saved return" : "Print last saved bill"}
                        >
                          <Printer size={16} />
                        </IconButton>
                        <IconButton
                          type="button"
                          onClick={handleDeleteLastSavedSale}
                          size="small"
                          disabled={
                            deletingLatestDocument ||
                            !canDeleteLatestPosDocument(latestPosDocument) ||
                            (latestPosDocument.type === "return"
                              ? ["settled", "paid", "cancelled"].includes(
                                  String(latestPosDocument?.bill?.status || "").toLowerCase()
                                )
                              : latestPosDocument.type === "sale"
                                ? ["settled", "cancelled"].includes(
                                    String(latestPosDocument?.bill?.status || "").toLowerCase()
                                  )
                                : false)
                          }
                          sx={{ color: "error.main", "&:hover": { color: "error.dark" } }}
                          title={
                            !canDeleteLatestPosDocument(latestPosDocument)
                              ? "This document cannot be deleted from POS Sale"
                              : latestPosDocument.type === "return"
                                ? ["settled", "paid", "cancelled"].includes(
                                    String(latestPosDocument?.bill?.status || "").toLowerCase()
                                  )
                                  ? "Closed return cannot be deleted"
                                  : "Cancel last saved return"
                                : ["settled", "cancelled"].includes(
                                    String(latestPosDocument?.bill?.status || "").toLowerCase()
                                  )
                                  ? "Closed bill cannot be deleted"
                                  : "Delete last saved bill"
                          }
                        >
                          <Trash2 size={16} />
                        </IconButton>
                      </Stack>
                    </Box>
                  </Box>
                ) : (
                  <Box sx={{ display: "flex", height: "100%", alignItems: "center", justifyContent: "center", px: 1, textAlign: "center", fontSize: TYPE.small, color: "text.disabled" }}>
                    No saved document yet
                  </Box>
                )}
              </Box>
            </Box>
          </Box>

          <Stack sx={{ gap: igstEnabled ? 0.75 : 1, borderTop: 1, borderColor: "divider", pt: 1.5, fontSize: igstEnabled ? TYPE.label : TYPE.posRow, fontVariantNumeric: "tabular-nums" }}>
            <Stack direction="row" className="pos-total" sx={{ alignItems: "center", justifyContent: "space-between", fontSize: TYPE.posTotal }}>
              <Box component="span" sx={{ fontWeight: 800, color: "text.primary" }}>Amount</Box>
              <Box component="span" sx={{ fontWeight: 800, color: summary.amount < 0 ? "error.main" : "text.primary" }}>
                {formatMoney(summary.amount)}
              </Box>
            </Stack>
            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between" }}>
              <Box component="span" sx={{ fontWeight: 600, color: "text.secondary" }}>Total Qty/Pcs</Box>
              <Box component="span" sx={{ fontWeight: 700, color: "text.primary" }}>
                {cartQtyTotal.toFixed(2)}/{displayCartLines.length}
              </Box>
            </Stack>
            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between" }}>
              <Box component="span" sx={{ fontWeight: 600, color: "text.secondary" }}>Gross Value</Box>
              <Box component="span" sx={{ fontWeight: 700, color: summary.grossValue < 0 ? "error.main" : "text.primary" }}>
                {formatMoney(summary.grossValue)}
              </Box>
            </Stack>
            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between" }}>
              <Box component="span" sx={{ fontWeight: 600, color: "text.secondary" }}>Addl Discount</Box>
              <Box component="span" sx={{ fontWeight: 700, color: "text.primary" }}>{formatMoney(summary.addlDiscount)}</Box>
            </Stack>
            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between" }}>
              <Box component="span" sx={{ fontWeight: 600, color: "text.secondary" }}>Total Discount</Box>
              <Box component="span" sx={{ fontWeight: 700, color: "text.primary" }}>{formatMoney(summary.totalDiscount)}</Box>
            </Stack>
          </Stack>
        </Box>
      </Box>
    </Box>
  );

  const renderSearchPage = () => (
    <SearchGridPanel>
      <FilterableDataTable
        rows={searchResults}
        columns={posSearchColumns}
        loading={searching}
        loadingText="Searching..."
        emptyText="No POS sales found"
        searchPlaceholder="Search in POS sale fields..."
        exportFileName="pos_sale_report"
        exportSheetName="POS Sale"
        exportTitle={resolvedExportCompanyName}
        exportTitleResolver={resolveExportCompanyTitle}
        exportSubtitle="POS SALE Report"
        enableColumnResize
        tablePreferenceKey="sales.pos_sale.search"
        onExportRows={loadAllPosSearchRows}
        enableServerSearch
        onServerSearch={handleServerSearch}
        pagination={searchGrid.rawPagination}
        onNextCursor={searchGrid.navigateCursor}
        onPreviousCursor={searchGrid.navigateCursor}
        page={searchPage}
        limit={searchLimit}
        totalPages={searchPagination.totalPages}
        totalRows={searchPagination.total}
        onPageChange={setSearchPage}
        onLimitChange={setSearchLimit}
        onFetchGroupSummaries={fetchPosSaleGroupSummaries}
        onFetchGroupRows={fetchPosSaleGroupRows}
        paginationMode="server"
        enableVirtualization
        fillHeight
      />
    </SearchGridPanel>
  );

  /** "10*" before a barcode, "10*" alone for the next scan, "*10" for the last scanned item. See quantityShortcut.js. */
  function applyQuantityShortcut(shortcut) {
    setAddBarcode("");
    if (!(shortcut.quantity >= 1)) {
      toast.error("Quantity must be at least 1.");
      focusBarcodeInput();
      return;
    }
    if (shortcut.kind === "scan") {
      void handleAddLine({ barcode: shortcut.barcode, quantityInput: String(shortcut.quantity) });
      return;
    }
    if (shortcut.kind === "next") {
      setAddQty(String(shortcut.quantity)); // The Qty box shows it; it goes back to 1 after the next item.
      focusBarcodeInput();
      return;
    }
    if (pendingScans > 0) {
      toast.info("The last scan is still loading. Try again in a moment.");
      focusBarcodeInput();
      return;
    }
    if (shortcut.kind === "row") {
      // The S.No on screen counts every line, a returned item included, so the number typed is the number seen.
      const target = displayCartLines[shortcut.row - 1];
      if (!target) toast.error(`There is no item on S.No ${shortcut.row}.`);
      else if (target.isReturnDisplayLine) toast.error(`S.No ${shortcut.row} is a returned item. Its quantity cannot be changed here.`);
      else handleLineQtyChange(target.lineId, shortcut.quantity);
      focusBarcodeInput();
      return;
    }
    const lineId = lastScannedLineId(cart, lastLineIdRef.current);
    if (!lineId) {
      toast.info("Scan an item first, then set its quantity.");
    } else {
      handleLineQtyChange(lineId, shortcut.quantity); // The same stock check as editing the quantity in the table.
    }
    focusBarcodeInput();
  }

  function handleBarcodeKeyDown(e) {
                    if (e.key === "Enter") {
                      e.preventDefault();
                      const quantityShortcut = parseQuantityShortcut(addBarcode);
                      if (quantityShortcut) {
                        applyQuantityShortcut(quantityShortcut);
                        return;
                      }
                      const shortcut = String(addBarcode || "").trim().toUpperCase();
                      if (shortcut === "C") {
                        setAddBarcode("");
                        openQuickCustomerDialog();
                        return;
                      }
                      if (shortcut === "D") {
                        setAddBarcode("");
                        openDiscountDialog();
                        return;
                      }
                      if (shortcut === "0") {
                        setAddBarcode("");
                        requestCheckout(true);
                        return;
                      }
                      if (shortcut === "H") {
                        setAddBarcode("");
                        requestHold();
                        return;
                      }
                      if (shortcut === "R") {
                        setAddBarcode("");
                        setHeldOpen(true);
                        return;
                      }
                      const heldNumber = /^R\s*(\d{1,2})$/.exec(shortcut);
                      if (heldNumber) {
                        setAddBarcode("");
                        resumeHeldByNumber(Number(heldNumber[1]));
                        return;
                      }
                      handleAddLine();
                      focusBarcodeInput();
                    }
                  }

  return (
    <Box className="pos-sale-page" sx={{ minHeight: "100%", bgcolor: "background.default", color: "text.primary", display: "flex", flexDirection: "column", ...(showSearchPage ? { height: "100%", minHeight: 0, display: "flex", flexDirection: "column", overflow: "hidden" } : {}) }}>
      <PageHeader
        onBack={posFocus ? undefined : () => navigate("/sales")}
        backLabel="Back to sales"
        title={posFocus ? null : <>
          <Typography component="span" className="pos-sale-page-title" sx={{
  display: "flex",
  alignItems: "center",
  gap: 0.5
}}>
            <Breadcrumbs
              items={[
                { label: "Sales", onClick: () => navigate("/sales") },
                { label: "POS Sale" },
              ]}
            />
          </Typography>
        </>}
        actions={<>
          <Stack direction="row" sx={{ alignItems: "center", gap: 1 }}>
          {!showSearchPage && (
            <>
              <PosOfflineStatus
                {...posOffline}
                onSync={() => void posOffline.sync()}
                onReprint={bill => printSaleReceipt(bill.sale).catch(error => toast.error(error.message || "Could not print the receipt"))}
                onRetry={bill => void retryOfflineBill(bill).then(() => posOffline.sync())}
                onDiscard={bill => void discardOfflineBill(bill.checkoutKey)}
              />
              <Button
                onClick={() => void downloadLastPosSalePdf()}
                disabled={downloadingPosPdf}
                className="glass-btn glass-btn-secondary"
                startIcon={<FileText size={16} />}
              >
                PDF
              </Button>
              <Button onClick={requestHold} disabled={saving || pendingScans > 0 || cart.length === 0} className="glass-btn glass-btn-secondary" startIcon={<Pause size={16} />} title="Set this bill aside for the next customer (H)">
                Hold
              </Button>
              <Button onClick={() => setHeldOpen(true)} className="glass-btn glass-btn-secondary" startIcon={<Clock3 size={16} />} title="Bills on hold (R)">
                Held ({heldBills.length})
              </Button>
              <Button
                onClick={() => requestCheckout(false)}
                disabled={saving || pendingScans > 0}
                className="glass-btn glass-btn-success"
                startIcon={<Save size={16} />}
              >
                {saving ? "Saving..." : "Save"}
              </Button>
              {!posCheckoutPrefs.paymentDialogVisible ? (
                <Button
                  type="button"
                  onClick={() => requestCheckout(true)}
                  disabled={saving || pendingScans > 0}
                  className="glass-btn glass-btn-primary"
                  startIcon={<Printer size={16} />}
                >
                  {saving ? "Saving..." : "Save & Print"}
                </Button>
              ) : null}
            </>
          )}
          {showSearchPage && (
            <UploadImportButton
              endpoint="/pos-sales/bulk"
              fieldConfig={POS_SALE_IMPORT_CONFIG}
            />
          )}
          <Button
            onClick={showSearchPage ? () => setShowSearchPage(false) : openSearchPage}
            className="glass-btn glass-btn-primary"
            startIcon={<Search size={16} />}
          >
            {showSearchPage ? "Back" : "Search"}
          </Button>
        </Stack>
        </>}
      />
      {!showSearchPage && <Box sx={{ px: 1, pt: 0.5, display: "flex", flexDirection: "column", gap: 0.5 }}><CashNotOpenedBanner warning={billingGate.warning} /><BillingDateBanner /></Box>}

      <Box sx={showSearchPage ? masterSearchAreaSx : { flex: 1, minHeight: 0, p: 2, display: "flex", flexDirection: "column", gap: 2, pb: { xs: 14, xl: 2 } }}>
        {showSearchPage ? renderSearchPage() : renderEntryPage()}

        {loading && <Typography sx={{ fontSize: TYPE.small, color: "text.secondary", px: 0.5 }}>Loading master data...</Typography>}
      </Box>

      <HeldBillsDialog open={heldOpen} bills={heldBills} onResume={resumeHeldBill} onDelete={deleteHeldBill} onClearAll={clearAllHeldBills} onClose={() => { setHeldOpen(false); focusBarcodeInput(); }} />

      {salesManDialog.open && (
        <SalesManDialog
          value={salesManDialog.value}
          onChange={(value) => setSalesManDialog((prev) => ({ ...prev, value }))}
          onSave={saveSalesManDialog}
          onClose={closeSalesManDialog}
        />
      )}

      {quickCustomerDialogOpen && (
        <QuickCustomerDialog
          customer={quickCustomer}
          configOptions={customerConfigOptions}
          fieldRefs={quickCustomerFieldRefs}
          results={quickCustomerSearchResults}
          selectedId={quickCustomerSelectedId}
          selectedRow={selectedQuickCustomerSearchRow}
          saving={quickCustomerSaving}
          onChange={handleQuickCustomerChange}
          onFieldKeyDown={handleQuickCustomerFieldKeyDown}
          onSelectId={setQuickCustomerSelectedId}
          onApplySelection={applyQuickCustomerSelection}
          onSave={saveQuickCustomer}
          onClose={closeQuickCustomerDialog}
        />
      )}

      {discountDialogOpen && (
        <DiscountDialog
          rows={discountDialogRows}
          allSelected={cartWithTotals.length > 0 && discountSelectedLineIds.length === cartWithTotals.length}
          selectedSet={discountDialogSelectedSet}
          percentInput={discountPercentInput}
          valueInput={discountValueInput}
          totals={discountDialogTotals}
          onToggleAll={handleDiscountToggleAll}
          onToggleRow={handleDiscountRowToggle}
          onRowPercentChange={handleDiscountRowPercentChange}
          onRowValueChange={handleDiscountRowValueChange}
          onPercentChange={applyDiscountPercentToSelected}
          onValueChange={applyDiscountValueToSelected}
          onApply={applyDiscountDialog}
          onClose={closeDiscountDialog}
        />
      )}

      {paymentDialogOpen && (
        <PaymentDialog
          loyaltySlot={(
            <>
              {existingCustomerId ? (
                <LoyaltyRedeemPanel customerId={existingCustomerId} billAmount={summary.amount} value={loyaltyRedeem}
                  onChange={(value) => setLoyaltyRedeemState(value ? { ...value, customerId: existingCustomerId } : null)} />
              ) : null}
              {!isOffline ? (
                <GiftCreditPanel billAmount={summary.amount} otherPaid={loyaltyRedeem?.amount || 0} value={giftCredits} onChange={setGiftCredits} enabled={giftCreditRedeemOn(loadSalesReceiptCustomization(authUser?.company_id || "default"))} />
              ) : null}
            </>
          )}
          totals={paymentDisplayTotals}
          totalDiscount={summary.totalDiscount}
          refundAmount={paymentTotals.refundAmount}
          form={paymentForm}
          cardTypes={cardTypes}
          upiProviders={upiProviders}
          cardTypeSelectRef={cardTypeSelectRef}
          upiProviderSelectRef={upiProviderSelectRef}
          saving={saving}
          onFieldChange={handlePaymentFieldChange}
          onCardTypeChange={(value) => {
            skipCardTypeSaveOnNextEnterRef.current = false;
            handlePaymentFieldChange("cardTypeId", value);
          }}
          onUpiProviderChange={(value) => {
            skipUpiProviderSaveOnNextEnterRef.current = false;
            handlePaymentFieldChange("upiProviderId", value);
          }}
          onToggleRefund={() =>
            paymentForm.refundApproved
              ? handlePaymentFieldChange("refundApproved", false)
              : handleConfirmRefund()
          }
          onCashKeyDown={handlePaymentAmountKeyDown}
          onCardAmountKeyDown={handleCardAmountKeyDown}
          onCardTypeKeyDown={handleCardTypeKeyDown}
          onUpiAmountKeyDown={handleUpiAmountKeyDown}
          onUpiProviderKeyDown={handleUpiProviderKeyDown}
          onSave={(shouldPrint) => handleSaveSale({ shouldPrint })}
          onClose={closePaymentDialog}
        />
      )}
      <CounterAssignmentDialog
        open={counterAssignmentOpen}
        onClose={() => setCounterAssignmentOpen(false)}
      />
      <CashNotOpenedDialog block={billingGate.block} onClose={billingGate.close} />
      {approvalRequirement && (
        <ApprovalDialog
          requirement={approvalRequirement}
          onClose={() => setApprovalRequirement(null)}
          onApproved={(token) => {
            const { retry, action } = approvalRequirement;
            setApprovalRequirement(null);
            toast.success("Approved. Saving the sale…");
            // Keep an earlier approval (a discount) when this one (a credit) was the second the bill needed.
            void handleSaveSale({ ...retry, approvalTokens: { ...retry.approvalTokens, [action]: token } });
          }}
        />
      )}
    </Box>
  );
};

export default PosSales;
