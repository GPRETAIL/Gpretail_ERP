import { TYPE } from "@/shared/theme/typeScale";
import DealerPaymentBlock from "@/features/sales/dealer/components/DealerPaymentBlock";
import DealerPaymentDialog from "@/features/sales/dealer/components/DealerPaymentDialog";
import { paymentDialogOn } from "@/features/sales/customisation/utils/salesReceiptCustomisation";
import { modeLabel, paymentsPayload } from "@/features/sales/dealer/utils/dealerPayments";
import PageHeader from "@/shared/components/PageHeader";
import useResetOnChange from "@/shared/hooks/useResetOnChange";
import { masterSearchAreaSx } from "@/shared/theme/erpUi";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import useSearchGrid, { createSearchGridAdapter } from "@/shared/hooks/useSearchGrid";
import React, { useCallback, useEffect, useMemo, useState, useRef } from "react";
import { Pencil, PlusCircle, Save, Search, Trash2 } from "lucide-react";
import { toast } from "react-toastify";
import { useNavigate } from "react-router-dom";
import api from "@/shared/api/apiClient";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import ConfirmDialog from "@/shared/components/ConfirmDialog";
import useStockRules, { noStockRowSx, shortQtyByStock } from "@/shared/hooks/useStockRules";
import NoStockChip from "@/shared/components/NoStockChip";
import ApprovalDialog from "@/features/sales/approvals/components/ApprovalDialog";
import { approvalRequirementFrom, isApprovalRequired, withApprovalTokens } from "@/features/sales/approvals/utils/approvals";
import { createGroupFetchers } from "@/shared/utils/serverGrouping";
import SearchableSelect from "@/shared/components/SearchableSelect";
import AsyncSearchSelect from "@/shared/components/AsyncSearchSelect";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import { Box, Stack, Typography, TextField, MenuItem, IconButton, Button, Checkbox, Table, TableHead, TableBody, TableRow, TableCell, alpha } from "@mui/material";
import { muiFieldSx } from "@/shared/theme/formControlSizes";
import productTaxRate from "@/features/sales/pos/utils/productTaxRate";
import { repriceLines, specialPrice, useCustomerPrices } from "@/features/sales/pos/utils/customerPrices";

// Matches config('pagination.resources.dealer_invoices.groupable_columns') on the backend.
const { onFetchGroupSummaries: fetchDealerInvoiceGroupSummaries, onFetchGroupRows: fetchDealerInvoiceGroupRows } =
  createGroupFetchers("/dealer-invoices", { customer_name: "customer_id" });

const mapCustomerOption = (row) => ({
  value: String(row.id),
  id: String(row.id),
  label: `${row.name || "Unnamed"}${row.phone ? ` (${row.phone})` : ""}`,
  name: row.name || "Unnamed",
  mobileNo: row.phone || "",
});

const normalize = (value) => String(value || "").trim().toLowerCase();
const round2 = (value) => Math.round((Number(value || 0) + Number.EPSILON) * 100) / 100;
const toNum = (value, fallback = 0) => {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : fallback;
};

// Prices arrive as decimal strings and "0.00" is truthy, so `a || b` would pick a zero price.
const firstPrice = (...values) => values.map((v) => toNum(v, 0)).find((v) => v > 0) ?? 0;

const formatMoney = (value) =>
  Number(value || 0).toLocaleString("en-IN", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });

const createDefaultItemFilters = () => ({
  barcode: "",
  productName: "",
  tax: "",
  mrp: "",
  cost: "",
  price: "",
  qty: "",
  discount: "",
  addlDiscount: "",
  discountPerc: "",
  amount: "",
});

const createEmptyTaxLine = () => ({
  id: Date.now() + Math.random(),
  taxTypeId: "",
  taxValue: "",
  taxDiscount: "",
  chargeTypeValue: "",
});

const CHARGE_TYPE_GROUPS = [
  {
    label: "Base Amount",
    options: [{ label: "Base Amount", value: "Amount" }],
  },
  {
    label: "Taxes",
    options: [
      { label: "Tax", value: "Tax" },
      { label: "Cess", value: "Cess" },
      { label: "TCS", value: "TCS" },
    ],
  },
  {
    label: "Discounts",
    options: [
      { label: "Discount", value: "Discount" },
      { label: "Discount on Discount", value: "OnDiscount" },
      { label: "Agent Discount", value: "Agnt Discount" },
      { label: "Agent Commission", value: "Agnt Comm" },
    ],
  },
  {
    label: "Charges",
    options: [
      { label: "Service Charge", value: "Service" },
      { label: "Courier Charge", value: "Courier" },
      { label: "Packing Charge", value: "Packing" },
      { label: "Freight Charge", value: "Fright" },
      { label: "Insurance", value: "Insurance" },
    ],
  },
  {
    label: "Other",
    options: [
      { label: "Rounding Adjustment", value: "Rounding" },
      { label: "Job Work Charge", value: "Job Work" },
    ],
  },
];

const CHARGE_TYPE_OPTIONS = CHARGE_TYPE_GROUPS.flatMap((group) => group.options);
const CHARGE_TYPE_DIALOG_OPTIONS = CHARGE_TYPE_GROUPS.flatMap((group, index) => [
  { label: group.label, disabled: true },
  { divider: true, value: `divider-${index}` },
  ...group.options,
]);
const CHARGE_TYPE_LABELS = new Map(CHARGE_TYPE_OPTIONS.map((option) => [option.value, option.label]));

const buildTaxRow = (line, taxes) => {
  const tax = taxes.find((row) => String(row.id) === String(line.taxTypeId));
  const taxPerc = Math.max(0, toNum(tax?.tax_percentage, 0));
  const taxValue = Math.max(0, toNum(line.taxValue, 0));
  const taxDiscount = Math.max(0, toNum(line.taxDiscount, 0));
  const taxable = Math.max(0, round2(taxValue - taxDiscount));
  const taxAmount = round2(taxable * (taxPerc / 100));

  return {
    ...line,
    taxName: tax?.name || "",
    taxPerc,
    taxValue,
    taxDiscount,
    taxable,
    taxAmount,
    chargeTypeValue: line.chargeTypeValue || "",
    chargeTypeLabel: CHARGE_TYPE_LABELS.get(line.chargeTypeValue) || "",
  };
};

const TaxChargeTypeDialog = ({ open, value, onClose, onConfirm }) => {
  const [selectedValue, setSelectedValue] = useState(value || "");

  useResetOnChange([open, value], () => {
    if (!open) return;
    setSelectedValue(value || "");
  });

  if (!open) return null;

  return (
    <Box sx={{ position: "fixed", inset: 0, zIndex: 50, display: "flex", alignItems: "center", justifyContent: "center", bgcolor: "rgba(0,0,0,0.4)" }} onClick={onClose}>
      <Box
        sx={{ width: "100%", maxWidth: 448, borderRadius: "7px", border: "1px solid", borderColor: "divider", bgcolor: "background.paper", boxShadow: 8 }}
        onClick={(event) => event.stopPropagation()}
      >
        <Box sx={{ borderBottom: 1, borderColor: "divider", px: 2, py: 1.5 }}>
          <Typography sx={{ fontSize: 12.25, fontWeight: 600, color: "text.primary" }}>Charge Type</Typography>
        </Box>
        <Box sx={{ px: 2, py: 2 }}>
          <Typography component="label" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 600, textTransform: "uppercase", letterSpacing: 0.5, color: "text.secondary" }}>Type</Typography>
          <SearchableSelect
            name="chargeType"
            options={CHARGE_TYPE_DIALOG_OPTIONS}
            value={selectedValue}
            onChange={(event) => setSelectedValue(event.target.value)}
            placeholder="Select Type"
          />
        </Box>
        <Stack direction="row" spacing={1} sx={{ justifyContent: "flex-end", borderTop: 1, borderColor: "divider", bgcolor: "action.hover", px: 2, py: 1.5 }}>
          <Button type="button" onClick={onClose} className="glass-btn glass-btn-secondary">Cancel</Button>
          <Button type="button" onClick={() => onConfirm(selectedValue)} className="glass-btn glass-btn-primary">
            Save
          </Button>
        </Stack>
      </Box>
    </Box>
  );
};

const DealerInvoice = () => {
  const navigate = useNavigate();

  const [now, setNow] = useState(new Date());
  const [billNo, setBillNo] = useState(1);
  const [customers, setCustomers] = useState([]);
  const [taxes, setTaxes] = useState([]);
  const [customerId, setCustomerId] = useState("");
  // The dealer's special prices go on the invoice, and come off again when another dealer is picked.
  const customerPrices = useCustomerPrices(customerId);
  const [soNo, setSoNo] = useState("");
  const [remarks, setRemarks] = useState("");

  const [discountEnabled, setDiscountEnabled] = useState(false);
  const [dealerSales, setDealerSales] = useState(true);

  const [addlDiscount, setAddlDiscount] = useState("0");
  const [payments, setPayments] = useState([]); // money taken now (Payment block)
  // Sales Customisation can make Save open the payment as a dialog instead of the block on the page.
  const [paymentDialogMode, setPaymentDialogMode] = useState(false);
  const [paymentDialogOpen, setPaymentDialogOpen] = useState(false);
  useEffect(() => {
    let alive = true;
    api.get("/sales-customization").then((res) => alive && setPaymentDialogMode(paymentDialogOn(res.data?.data || {}, "dealer_invoice"))).catch(() => {});
    return () => { alive = false; };
  }, []);
  const [addlCharge, setAddlCharge] = useState("0");
  const [taxLines, setTaxLines] = useState([]);
  const [taxDraft, setTaxDraft] = useState(createEmptyTaxLine);
  const [taxChargeTypeDialog, setTaxChargeTypeDialog] = useState({ open: false, lineId: null, value: "" });

  const [stockRows, setStockRows] = useState([]);
  // Warehouse Customisation's "sell without stock": when on, a line may exceed the stock on hand.
  const { allowSaleWithoutStock } = useStockRules();
  // A discount over the user's limit: ask for approval (PIN or inbox), then retry the save with its token.
  const [approvalRequirement, setApprovalRequirement] = useState(null);
  const [productOptions, setProductOptions] = useState([]);
  const [addBarcode, setAddBarcode] = useState("");
  const [addProductKey, setAddProductKey] = useState("");
  const [addQty, setAddQty] = useState("1");
  const [cart, setCart] = useState([]);
  // Re-priced while rendering when the prices change (React's way to adjust state to a new input).
  const [pricedWith, setPricedWith] = useState(customerPrices);
  if (pricedWith !== customerPrices) {
    setPricedWith(customerPrices);
    setCart((prev) => repriceLines(prev, customerPrices));
  }
  const [itemFilterDraft, setItemFilterDraft] = useState(createDefaultItemFilters);
  const [itemFilters, setItemFilters] = useState(createDefaultItemFilters);

  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [showSearchPage, setShowSearchPage] = useState(false);
  const searchGrid = useSearchGrid({
    adapter: createSearchGridAdapter("/dealer-invoices"), enabled: showSearchPage,
    onError: err => toast.error(err.response?.data?.message || "Failed to load records"),
  });
  const loadSearchGrid = searchGrid.load;
  const { rows: searchResults, loading: searching, page: searchPage, setPage: setSearchPage, limit: searchLimit, setLimit: setSearchLimit, pagination: searchPagination } = searchGrid;
  const [searchFilters, setSearchFilters] = useState({
    search: "",
    billNo: "",
    customerName: "",
    product: "",
  });
  // The search callbacks read filters from here so the grid's onServerSearch stays stable (a new one re-searches).
  const searchFiltersRef = useRef(searchFilters);
  useEffect(() => {
    searchFiltersRef.current = searchFilters;
  }, [searchFilters]);

  useEffect(() => {
    const timer = setInterval(() => setNow(new Date()), 1000);
    return () => clearInterval(timer);
  }, []);

  const loadNextBillNo = useCallback(async () => {
    try {
      const res = await api.get("/dealer-invoices/next-bill-no");
      setBillNo(toNum(res.data?.data?.billNo, 1));
    } catch {
      setBillNo(1);
    }
  }, []);

  const loadMasterData = useCallback(async () => {
    try {
      const [customersRes, barcodesRes, productsRes, taxesRes] = await Promise.all([
        // Was default (~50 rows), no way to search beyond it -- customer now has real async
        // search (handleAsyncCustomerSearch below) covering the real table.
        api.get("/customers", { params: { limit: 300 } }).catch(() => ({ data: { data: [] } })),
        // Labels with their real stock: plain /barcodes carries no qty, which emptied the in-stock list.
        api.get("/barcodes/physical-stock", { params: { all: true } }).catch(() => ({ data: { data: [] } })),
        api.get("/products", { params: { limit: 500 } }).catch(() => ({ data: { data: [] } })),
        api.get("/taxes").catch(() => ({ data: { data: [] } })),
      ]);

      const customerRows = customersRes.data?.data || [];
      // row.mobile_no doesn't exist on the /customers response (the real field is `phone`), so
      // the phone suffix here never actually showed.
      setCustomers(customerRows.map(mapCustomerOption));
      setTaxes(taxesRes.data?.data || []);

      const products = productsRes.data?.data || [];
      const productTaxMap = new Map();
      products.forEach((p) => {
        const key = normalize(p.name);
        if (!key) return;
        productTaxMap.set(key, productTaxRate(p));
      });

      const stock = (barcodesRes.data?.data || [])
        .map((row) => {
          const productName = row.product_name || "Unknown Product";
          const tax = productTaxMap.get(normalize(productName)) || 0;
          return {
            id: String(row.id),
            // Every label of a variant reports that variant's whole stock; totals count it once.
            stockKey: `${row.product_id}:${row.variant_id ?? ""}`,
            productId: row.product_id,
            variantId: row.variant_id ?? null,
            barcode: row.barcode || "",
            productName,
            qty: Math.max(0, toNum(row.qty, 0)),
            mrp: firstPrice(row.mrp, row.final_price, row.selling_price),
            cost: toNum(row.cost, 0),
            price: firstPrice(row.final_price, row.selling_price, row.mrp),
            tax,
          };
        });

      // Zero-stock labels stay scannable; the "sell without stock" switch decides when they are added.
      setStockRows(stock);

      const groupedProducts = new Map();
      const countedStock = new Set();
      stock.forEach((row) => {
        const key = normalize(row.productName);
        if (!key || row.qty <= 0) return;
        const current = groupedProducts.get(key) || {
          value: key,
          label: row.productName,
          stockQty: 0,
        };
        if (!countedStock.has(row.stockKey)) {
          countedStock.add(row.stockKey);
          current.stockQty += row.qty;
        }
        groupedProducts.set(key, current);
      });

      const productList = Array.from(groupedProducts.values())
        .sort((a, b) => a.label.localeCompare(b.label))
        .map((row) => ({
          value: row.value,
          label: `${row.label} (Stock: ${row.stockQty})`,
        }));

      setProductOptions(productList);
    } catch {
      toast.error("Failed to load dealer invoice data");
    }
  }, []);

  useEffect(() => {
    let mounted = true;
    (async () => {
      setLoading(true);
      await Promise.all([loadMasterData(), loadNextBillNo()]);
      if (mounted) setLoading(false);
    })();
    return () => {
      mounted = false;
    };
  }, [loadMasterData, loadNextBillNo]);

  const selectedCustomer = useMemo(
    () => customers.find((row) => row.value === customerId) || null,
    [customers, customerId]
  );

  // customers is only ever seeded with a small batch (see loadMasterData above) -- this hits
  // /customers' own ?search= endpoint for anything beyond that.
  const handleAsyncCustomerSearch = useCallback(async (query) => {
    const trimmed = String(query || "").trim();
    if (!trimmed) return [];
    try {
      const res = await api.get("/customers", { params: { search: trimmed, limit: 20 } });
      const mapped = (res.data?.data || []).map(mapCustomerOption);
      if (mapped.length) {
        setCustomers((prev) => {
          const existingIds = new Set(prev.map((c) => c.value));
          const newOnes = mapped.filter((c) => !existingIds.has(c.value));
          return newOnes.length ? [...prev, ...newOnes] : prev;
        });
      }
      return mapped;
    } catch {
      return [];
    }
  }, []);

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
      const row = stockRows.find((s) => normalize(s.barcode) === byBarcode);
      if (!row) return "Barcode not found in current stock";
      const remaining = row.qty - (usedQtyByBarcode.get(row.id) || 0);
      return `Available stock for ${row.barcode}: ${Math.max(remaining, 0)} pcs`;
    }

    const byProduct = normalize(addProductKey);
    if (byProduct) {
      const total = stockRows
        .filter((s) => normalize(s.productName) === byProduct)
        .reduce((sum, s) => sum + Math.max(0, s.qty - (usedQtyByBarcode.get(s.id) || 0)), 0);
      return `Available stock for selected product: ${total} pcs`;
    }

    return "Add by barcode or by selecting a product in stock";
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
        const mrp = Math.max(0, toNum(line.mrp, 0));
        const price = Math.max(0, toNum(line.price, 0));
        const tax = Math.max(0, toNum(line.tax, 0));
        const discount = Math.max(0, toNum(line.discount, 0));
        const addlDiscount = Math.max(0, toNum(line.addlDiscount, 0));
        const discountPerc = Math.max(0, toNum(line.discountPerc, 0));
        const subtotal = qty * price;
        const percentDiscountAmount = round2((subtotal * discountPerc) / 100);
        // Discount first, then tax: GST is charged on the price less the discount, to the paisa as the server does.
        const totalLineDiscount = Math.min(round2(discount + addlDiscount + percentDiscountAmount), round2(subtotal));
        const taxAmount = round2(((round2(subtotal) - totalLineDiscount) * tax) / 100);
        const total = round2(round2(subtotal) - totalLineDiscount + taxAmount);
        const gross = Math.max(0, toNum(line.cost, 0)) * qty;
        return {
          ...line,
          mrp,
          subtotal,
          taxAmount,
          total,
          gross,
          discount,
          addlDiscount,
          discountPerc,
          percentDiscountAmount,
          totalLineDiscount,
          amount: total,
        };
      }),
    [cart]
  );

  const taxDraftRow = useMemo(() => buildTaxRow(taxDraft, taxes), [taxDraft, taxes]);
  const taxRows = useMemo(() => taxLines.map((line) => buildTaxRow(line, taxes)), [taxLines, taxes]);

  const taxSummary = useMemo(
    () =>
      taxRows.reduce(
        (acc, row) => ({
          taxable: acc.taxable + row.taxable,
          discount: acc.discount + row.taxDiscount,
          tax: acc.tax + row.taxAmount,
        }),
        { taxable: 0, discount: 0, tax: 0 }
      ),
    [taxRows]
  );

  const summary = useMemo(() => {
    const lineAmount = round2(cartWithTotals.reduce((sum, line) => sum + line.total, 0));
    const totalQty = cartWithTotals.reduce((sum, line) => sum + toNum(line.qty, 0), 0);
    const grossValue = round2(cartWithTotals.reduce((sum, line) => sum + line.gross, 0));
    const lineDiscount = round2(cartWithTotals.reduce((sum, line) => sum + line.totalLineDiscount, 0));
    const addlDiscountNum = Math.max(0, toNum(addlDiscount, 0));
    const addlChargeNum = Math.max(0, toNum(addlCharge, 0));
    const taxDiscount = round2(taxSummary.discount);
    const extraTax = round2(taxSummary.tax);
    const amount = Math.max(0, round2(lineAmount + extraTax - taxDiscount - addlDiscountNum + addlChargeNum));

    return {
      lineAmount,
      totalQty,
      grossValue,
      lineDiscount,
      taxDiscount,
      totalDiscount: round2(lineDiscount + taxDiscount + addlDiscountNum),
      taxAmount: extraTax,
      addlDiscountNum,
      addlChargeNum,
      amount,
    };
  }, [cartWithTotals, addlDiscount, addlCharge, taxSummary]);

  const filteredCartWithTotals = useMemo(() => {
    const activeFilters = Object.entries(itemFilters).filter(([, value]) => String(value || "").trim() !== "");
    if (activeFilters.length === 0) return cartWithTotals;

    return cartWithTotals.filter((item) =>
      activeFilters.every(([key, value]) =>
        String(item[key] ?? "").toLowerCase().includes(String(value).trim().toLowerCase())
      )
    );
  }, [cartWithTotals, itemFilters]);

  const cartColumnTotals = useMemo(
    () =>
      cartWithTotals.reduce(
        (acc, item) => ({
          barcode: acc.barcode,
          productName: acc.productName,
          mrp: acc.mrp + (Number(item.mrp) || 0),
          tax: acc.tax + (Number(item.tax) || 0),
          cost: acc.cost + (Number(item.cost) || 0),
          price: acc.price + (Number(item.price) || 0),
          qty: acc.qty + (Number(item.qty) || 0),
          discount: acc.discount + (Number(item.discount) || 0),
          addlDiscount: acc.addlDiscount + (Number(item.addlDiscount) || 0),
          discountPerc: acc.discountPerc + (Number(item.discountPerc) || 0),
          amount: acc.amount + (Number(item.amount) || 0),
        }),
        { barcode: 0, productName: 0, mrp: 0, tax: 0, cost: 0, price: 0, qty: 0, discount: 0, addlDiscount: 0, discountPerc: 0, amount: 0 }
      ),
    [cartWithTotals]
  );

  const handleAddLine = () => {
    const quantity = Math.floor(toNum(addQty, 0));
    if (!quantity || quantity <= 0) {
      toast.error("Quantity must be greater than 0");
      return;
    }

    const barcodeQuery = normalize(addBarcode);
    const productQuery = normalize(addProductKey);
    if (!barcodeQuery && !productQuery) {
      toast.error("Enter a barcode or select a product");
      return;
    }

    let source = null;
    if (barcodeQuery) {
      source = stockRows.find((row) => normalize(row.barcode) === barcodeQuery) || null;
      if (!source) {
        toast.error("Barcode not found in stock");
        return;
      }
      const used = usedQtyByBarcode.get(source.id) || 0;
      const remaining = source.qty - used;
      if (quantity > remaining && !allowSaleWithoutStock) {
        toast.error(`Quantity exceeds stock. Available: ${Math.max(remaining, 0)} pcs`);
        return;
      }
    } else {
      const candidates = stockRows
        .filter((row) => normalize(row.productName) === productQuery)
        .map((row) => ({
          row,
          remaining: row.qty - (usedQtyByBarcode.get(row.id) || 0),
        }))
        .filter((row) => row.remaining > 0)
        .sort((a, b) => b.remaining - a.remaining);

      source = candidates.find((c) => c.remaining >= quantity)?.row
        || (allowSaleWithoutStock ? candidates[0]?.row || stockRows.find((row) => normalize(row.productName) === productQuery) : null)
        || null;
      if (!source) {
        toast.error("Selected quantity is higher than available stock for this product");
        return;
      }
    }

    const special = specialPrice(customerPrices, source.productId, source.variantId);
    setCart((prev) => {
      const index = prev.findIndex((line) => line.stockId === source.id);
      if (index === -1) {
        return [
          ...prev,
          {
            lineId: `${source.id}-${Date.now()}`,
            stockId: source.id,
            barcode: source.barcode,
            productName: source.productName,
            qty: quantity,
            mrp: source.mrp,
            productId: source.productId,
            variantId: source.variantId,
            price: special ?? source.price,
            listPrice: special ?? source.price,
            catalogPrice: source.price,
            specialPrice: special !== null,
            tax: source.tax,
            cost: source.cost,
            discount: 0,
            addlDiscount: 0,
            discountPerc: 0,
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

    setAddBarcode("");
    setAddProductKey("");
    setAddQty("1");
  };

  const handleLineValueChange = (lineId, field, raw) => {
    const numeric = Math.max(0, toNum(raw, 0));
    setCart((prev) =>
      prev.map((line) => (line.lineId === lineId ? { ...line, [field]: numeric } : line))
    );
  };

  const handleRemoveLine = (lineId) => {
    setCart((prev) => prev.filter((line) => line.lineId !== lineId));
  };

  const handleTaxDraftChange = (key, value) => {
    setTaxDraft((prev) => ({ ...prev, [key]: value }));
  };

  const handleAddTaxLine = () => {
    if (!taxDraft.taxTypeId) {
      toast.error("Select tax type");
      return;
    }

    if (toNum(taxDraft.taxValue, 0) <= 0) {
      toast.error("Tax value must be greater than 0");
      return;
    }

    setTaxLines((prev) => [...prev, { ...taxDraft, id: Date.now() + Math.random() }]);
    setTaxDraft(createEmptyTaxLine());
  };

  const handleRemoveTaxLine = (lineId) => {
    setTaxLines((prev) => prev.filter((line) => line.id !== lineId));
  };

  const handleOpenTaxChargeTypeDialog = (line) => {
    setTaxChargeTypeDialog({
      open: true,
      lineId: line.id,
      value: line.chargeTypeValue || "",
    });
  };

  const handleSaveTaxChargeType = (chargeTypeValue) => {
    setTaxLines((prev) =>
      prev.map((line) =>
        line.id === taxChargeTypeDialog.lineId
          ? { ...line, chargeTypeValue: chargeTypeValue || "" }
          : line
      )
    );
    setTaxChargeTypeDialog({ open: false, lineId: null, value: "" });
  };

  const handleItemFilterDraftChange = (key, value) => {
    setItemFilterDraft((prev) => ({ ...prev, [key]: value }));
  };

  const handleItemFilterKeyDown = (event) => {
    if (event.key !== "Enter") return;
    event.preventDefault();
    setItemFilters({ ...itemFilterDraft });
  };

  const handleResetEntry = () => {
    setPayments([]);
    setCustomerId("");
    setSoNo("");
    setRemarks("");
    setDiscountEnabled(false);
    setDealerSales(true);
    setAddlDiscount("0");
    setAddlCharge("0");
    setTaxLines([]);
    setTaxDraft(createEmptyTaxLine());
    setAddBarcode("");
    setAddProductKey("");
    setAddQty("1");
    setCart([]);
    setItemFilterDraft(createDefaultItemFilters());
    setItemFilters(createDefaultItemFilters());
  };

  const handleSave = async ({ approvalTokens, paymentConfirmed = false } = {}) => {
    if (!customerId) {
      toast.error("Please select customer");
      return;
    }

    if (cartWithTotals.length === 0) {
      toast.error("Add at least one product before save");
      return;
    }

    if (paymentDialogMode && !paymentConfirmed && !approvalTokens) {
      setPaymentDialogOpen(true);
      return;
    }

    const payload = {
      customerId,
      soNo: String(soNo || "").trim() || null,
      remarks: String(remarks || "").trim() || null,
      discountEnabled,
      dealerSales,
      addlDiscount: summary.addlDiscountNum,
      addlCharge: summary.addlChargeNum,
      taxLines: taxRows.map((row) => ({
        taxTypeId: row.taxTypeId,
        taxValue: row.taxValue,
        taxDiscount: row.taxDiscount,
        taxAmount: row.taxAmount,
      })),
      saleAt: now.toISOString(),
      // Money taken now; whatever is not paid stays on the dealer's account (credit).
      payments: paymentsPayload(payments),
      items: cartWithTotals.map((line) => ({
        barcodeId: line.stockId,
        barcode: line.barcode,
        productName: line.productName,
        qty: line.qty,
        price: line.price,
        tax: line.tax,
        cost: line.cost,
        discount: line.totalLineDiscount,
      })),
    };

    setSaving(true);
    try {
      const res = await api.post("/dealer-invoices", withApprovalTokens(payload, approvalTokens));
      const savedBillNo = res.data?.data?.bill_no;
      toast.success(`Dealer invoice saved successfully (Bill #${savedBillNo})`);
      handleResetEntry();
      await Promise.all([loadMasterData(), loadNextBillNo()]);
    } catch (err) {
      if (isApprovalRequired(err)) {
        setApprovalRequirement({ ...approvalRequirementFrom(err), approvalTokens });
        return;
      }
      toast.error(err?.response?.data?.message || "Failed to save dealer invoice");
    } finally {
      setSaving(false);
    }
  };

  const runDealerInvoiceSearch = useCallback((overrideFilters = null, pageOverride = 1, limitOverride = searchLimit) => {
    const filters = overrideFilters || searchFiltersRef.current;
    const params = {};
    if (String(filters.search || "").trim()) params.search = filters.search;
    if (String(filters.billNo || "").trim()) params.billNo = filters.billNo;
    if (String(filters.customerName || "").trim()) params.customerName = filters.customerName;
    if (String(filters.product || "").trim()) params.product = filters.product;
    loadSearchGrid(params, pageOverride, limitOverride);
  }, [loadSearchGrid, searchLimit]);

  const loadAllDealerInvoiceSearchRows = useCallback(async (overrideFilters = null) => {
    const filters = overrideFilters || searchFilters;
    const params = { all: "true" };
    if (String(filters.search || "").trim()) params.search = filters.search;
    if (String(filters.billNo || "").trim()) params.billNo = filters.billNo;
    if (String(filters.customerName || "").trim()) params.customerName = filters.customerName;
    if (String(filters.product || "").trim()) params.product = filters.product;

    const res = await api.get("/dealer-invoices", { params });
    return res.data?.data || [];
  }, [searchFilters]);

  const openSearchPage = async () => {
    setShowSearchPage(true);
    setSearchPage(1);
    const empty = { search: "", billNo: "", customerName: "", product: "" };
    setSearchFilters(empty);
    await runDealerInvoiceSearch(empty, 1, searchLimit);
  };

  const handleServerSearch = useCallback(({ query }) => {
    setSearchFilters((prev) => {
      const nextFilters = { ...prev, search: query };
      runDealerInvoiceSearch(nextFilters, 1, searchLimit);
      return nextFilters;
    });
    setSearchPage(1);
  }, [setSearchPage, runDealerInvoiceSearch, searchLimit]);

  // Cancelling puts the invoice's stock back and takes it out of the books (DELETE /dealer-invoices/{id}).
  const [cancelling, setCancelling] = useState(null);
  const cancelInvoice = async () => {
    const row = cancelling;
    setCancelling(null);
    try {
      const res = await api.delete(`/dealer-invoices/${row.id}`);
      toast.success(res.data?.message || "Dealer invoice cancelled");
      await runDealerInvoiceSearch(null, searchPage, searchLimit);
    } catch (err) {
      toast.error(err?.response?.data?.message || "Could not cancel the dealer invoice");
    }
  };

  const dealerInvoiceSearchColumns = useMemo(
    () => [
      {
        key: "bill_no",
        label: "Bill No",
        valueGetter: (row) => row.bill_no || "-",
      },
      {
        key: "sale_at",
        label: "Date",
        valueGetter: (row) => row.sale_at || "",
        render: (value) => (value ? new Date(value).toLocaleString() : "-"),
        searchValue: (row) => (row.sale_at ? new Date(row.sale_at).toLocaleString() : ""),
      },
      {
        key: "customer_name",
        label: "Customer",
        valueGetter: (row) => row.customer_name || row.customer?.name || "-",
      },
      {
        key: "products",
        label: "Products",
        valueGetter: (row) =>
          (row.items || []).map((item) => item.product_name || item.barcode || "-").join(", "),
        render: (_, row) => {
          const items = row.items || [];
          const productText = items
            .slice(0, 2)
            .map((item) => item.product_name || item.barcode || "-")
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
      {
        key: "paid_amount",
        label: "Paid",
        valueGetter: (row) => toNum(row.paid_amount || 0),
        render: (value) => <Box sx={{ textAlign: "right" }}>{formatMoney(value || 0)}</Box>,
      },
      {
        key: "balance",
        label: "Balance",
        valueGetter: (row) => toNum(row.balance || 0),
        render: (value) => <Box sx={{ textAlign: "right", fontWeight: value > 0 ? 600 : 400 }}>{formatMoney(value || 0)}</Box>,
      },
      {
        key: "payment_status",
        label: "Payment",
        valueGetter: (row) => row.payment_status || "Credit",
        render: (value, row) => <Box component="span" title={(row.payments || []).map((p) => `${modeLabel(p.mode)} ${formatMoney(p.amount)}`).join(", ")}
          sx={{ color: value === "Paid" ? "success.main" : value === "Part paid" ? "warning.main" : "text.secondary", fontWeight: 600 }}>{value}</Box>,
      },
      {
        key: "status",
        label: "Status",
        valueGetter: (row) => row.status || "",
        render: (value, row) => (String(value).toUpperCase() === "CANCELLED"
          ? <Typography sx={{ fontSize: "inherit", color: "error.main", fontWeight: 600 }}>Cancelled</Typography>
          : <Button type="button" size="small" className="glass-btn glass-btn-danger" startIcon={<Trash2 size={12} />} onClick={() => setCancelling(row)}>Cancel</Button>),
      },
    ],
    []
  );


  const renderEntryPage = () => (
    <Box sx={{ display: "grid", height: { xs: "auto", xl: "100%" }, minHeight: 0, gridTemplateColumns: { xs: "minmax(0, 1fr)", xl: "repeat(12, minmax(0, 1fr))" }, gap: 2 }}>
      <Stack spacing={1.5} sx={{ gridColumn: { xl: "span 3" }, height: { xs: "auto", xl: "100%" }, minWidth: 0, minHeight: 0, overflowY: "auto", overflowX: "hidden", bgcolor: "background.paper", border: "1px solid", borderColor: "divider", borderRadius: "7px", boxShadow: 1, p: 1.5 }}>
        <Box sx={{ display: "grid", gridTemplateColumns: "repeat(3, 1fr)", gap: 0.5, fontSize: TYPE.small }}>
          <Box sx={{ border: "1px solid", borderColor: "divider", borderRadius: "3.5px", px: 1, py: 0.5 }}>
            <Typography sx={{ fontSize: TYPE.small, lineHeight: 1, color: "text.secondary" }}>Bill No</Typography>
            <Typography sx={{ mt: 0.5, fontSize: TYPE.small, fontWeight: 600, lineHeight: 1 }}>{billNo}</Typography>
          </Box>
          <Box sx={{ border: "1px solid", borderColor: "divider", borderRadius: "3.5px", px: 1, py: 0.5 }}>
            <Typography sx={{ fontSize: TYPE.small, lineHeight: 1, color: "text.secondary" }}>Date</Typography>
            <Typography sx={{ mt: 0.5, fontSize: TYPE.small, fontWeight: 600, lineHeight: 1 }}>{now.toLocaleDateString()}</Typography>
          </Box>
          <Box sx={{ border: "1px solid", borderColor: "divider", borderRadius: "3.5px", px: 1, py: 0.5 }}>
            <Typography sx={{ fontSize: TYPE.small, lineHeight: 1, color: "text.secondary" }}>Time</Typography>
            <Typography sx={{ mt: 0.5, fontSize: TYPE.small, fontWeight: 600, lineHeight: 1 }}>{now.toLocaleTimeString()}</Typography>
          </Box>
        </Box>

        <Box>
          <Typography component="label" sx={{ display: "block", mb: 0.5, fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Customer Name</Typography>
          <AsyncSearchSelect
            name="customerId"
            value={customerId}
            onChange={(e) => setCustomerId(e.target.value)}
            options={customers}
            onAsyncSearch={handleAsyncCustomerSearch}
            placeholder="Select customer"
            searchPlaceholder="Search customer..."
          />
          {selectedCustomer && (
            <Typography sx={{ mt: 1, fontSize: 12.25, color: "success.dark", bgcolor: (theme) => alpha(theme.palette.success.main, theme.palette.mode === "dark" ? 0.16 : 0.08), border: "1px solid", borderColor: (theme) => alpha(theme.palette.success.main, 0.4), borderRadius: "3.5px", p: 1 }}>
              Selected: {selectedCustomer.label}
            </Typography>
          )}
        </Box>

        <Stack direction="row" spacing={2} sx={{ fontSize: 12.25 }}>
          <Stack component="label" direction="row" spacing={1} sx={{ alignItems: "center" }}>
            <Checkbox
              size="small"
              checked={discountEnabled}
              onChange={(e) => setDiscountEnabled(e.target.checked)}
              sx={{ p: 0 }}
            />
            Discount
          </Stack>

          <Stack component="label" direction="row" spacing={1} sx={{ alignItems: "center" }}>
            <Checkbox
              size="small"
              checked={dealerSales}
              onChange={(e) => setDealerSales(e.target.checked)}
              sx={{ p: 0 }}
            />
            Dealer Sales
          </Stack>
        </Stack>

        <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1 }}>
          <Box>
            <Typography component="label" sx={{ display: "block", mb: 0.5, fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>SO No</Typography>
            <TextField
              type="text"
              value={soNo}
              onChange={(e) => setSoNo(e.target.value)}
              placeholder="Enter SO number"
              size="small"
              fullWidth
              sx={muiFieldSx}
            />
          </Box>

          <Box>
            <Typography component="label" sx={{ display: "block", mb: 0.5, fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Remarks</Typography>
            <TextField
              type="text"
              value={remarks}
              onChange={(e) => setRemarks(e.target.value)}
              placeholder="Enter remarks"
              size="small"
              fullWidth
              sx={muiFieldSx}
            />
          </Box>
        </Box>

        <Box sx={{ borderRadius: "5.25px", border: "1px solid", borderColor: "divider", p: 1.5 }}>
          <Box sx={{ display: "grid", gridTemplateColumns: "minmax(0,1.4fr) repeat(3,minmax(0,1fr)) 32px", alignItems: "center", gap: 1, px: 0.5, fontSize: TYPE.small, fontWeight: 700, textTransform: "uppercase", letterSpacing: 0.5, color: "error.dark" }}>
            <Box>Type</Box>
            <Box>Cost</Box>
            <Box>Tax</Box>
            <Box>Amount</Box>
            <Box></Box>
          </Box>

          <Box sx={{ mt: 0.5, mb: 1.5, display: "grid", gridTemplateColumns: "minmax(0,1.4fr) repeat(3,minmax(0,1fr)) 32px", alignItems: "center", gap: 1 }}>
            <TextField
              select
              value={taxDraft.taxTypeId}
              onChange={(e) => handleTaxDraftChange("taxTypeId", e.target.value)}
              size="small"
              fullWidth
              sx={muiFieldSx}
            >
              <MenuItem value="">Select tax</MenuItem>
              {taxes.map((tax) => (
                <MenuItem key={tax.id} value={tax.id}>
                  {tax.name}
                </MenuItem>
              ))}
            </TextField>
            <TextField
              type="number"
              value={taxDraft.taxValue}
              onChange={(e) => handleTaxDraftChange("taxValue", e.target.value)}
              placeholder="taxable"
              size="small"
              fullWidth
              sx={muiFieldSx}
            />
            <TextField
              type="text"
              value={taxDraft.taxTypeId ? `${taxDraftRow.taxPerc.toFixed(2)}%` : ""}
              slotProps={{ input: { readOnly: true } }}
              placeholder="tax"
              size="small"
              fullWidth
              sx={[muiFieldSx, { "& .MuiInputBase-root": { bgcolor: "action.hover" }, "& .MuiInputBase-input": { color: "text.secondary" } }]}
            />
            <TextField
              type="text"
              value={taxDraftRow.taxAmount ? taxDraftRow.taxAmount.toFixed(2) : ""}
              slotProps={{ input: { readOnly: true } }}
              placeholder="amount"
              size="small"
              fullWidth
              sx={[muiFieldSx, { "& .MuiInputBase-root": { bgcolor: "action.hover" }, "& .MuiInputBase-input": { color: "text.secondary" } }]}
            />
            <Button
              type="button"
              onClick={handleAddTaxLine}
              className="glass-btn glass-btn-primary"
              sx={{ display: "inline-flex", height: 32, width: 32, minWidth: 0, alignItems: "center", justifyContent: "center" }}
              title="Add tax line"
            >
              <PlusCircle size={16} />
            </Button>
          </Box>

          <Box sx={{ borderRadius: "3.5px", border: "1px solid", borderColor: "divider" }}>
            <Box sx={{ display: "grid", gridTemplateColumns: "repeat(4, minmax(0, 1fr)) 32px", gap: 1, borderBottom: 1, borderColor: "divider", bgcolor: "background.paper", px: 1.5, py: 1, fontSize: 12.25, fontWeight: 600, color: "text.secondary" }}>
              <Box>Type</Box>
              <Box>Cost</Box>
              <Box>Tax</Box>
              <Box>Amount</Box>
              <Box></Box>
            </Box>
            <Box sx={{ height: 96, overflowY: "auto" }}>
              {taxRows.length > 0 ? (
                taxRows.map((line) => (
                  <Box key={line.id} sx={{ display: "grid", gridTemplateColumns: "repeat(4, minmax(0, 1fr)) 32px", alignItems: "center", gap: 1, borderBottom: 1, borderColor: "divider", "&:last-child": { borderBottom: 0 }, px: 1.5, py: 1, fontSize: 12.25, color: "text.primary" }}>
                    <Box>{line.chargeTypeLabel || line.taxName || "-"}</Box>
                    <Box>{line.taxValue.toFixed(2)}</Box>
                    <Box>{line.taxPerc.toFixed(2)}%</Box>
                    <Box>{line.taxAmount.toFixed(2)}</Box>
                    <Stack direction="row" spacing={0.5} sx={{ alignItems: "center", justifyContent: "center" }}>
                      <IconButton
                        type="button"
                        onClick={() => handleOpenTaxChargeTypeDialog(line)}
                        size="small"
                        sx={{ color: "text.secondary", "&:hover": { color: "primary.main" }, p: 0.25 }}
                        title="Edit charge type"
                      >
                        <Pencil size={14} />
                      </IconButton>
                      <IconButton
                        type="button"
                        onClick={() => handleRemoveTaxLine(line.id)}
                        size="small"
                        sx={{ color: "text.secondary", "&:hover": { color: "error.main" }, p: 0.25 }}
                        title="Remove tax row"
                      >
                        <Trash2 size={14} />
                      </IconButton>
                    </Stack>
                  </Box>
                ))
              ) : (
                <Box sx={{ display: "flex", height: "100%", alignItems: "center", justifyContent: "center", px: 2, fontSize: 12.25, color: "text.disabled" }}>No tax rows added</Box>
              )}
            </Box>
            <Box sx={{ display: "grid", gridTemplateColumns: "repeat(4, 1fr)", gap: 1, borderTop: 1, borderColor: "divider", bgcolor: "action.hover", px: 1.5, py: 1, fontSize: 12.25, fontWeight: 700, color: "text.primary" }}>
              <Box>-</Box>
              <Box>{taxSummary.taxable.toFixed(2)}</Box>
              <Box>-</Box>
              <Box>{taxSummary.tax.toFixed(2)}</Box>
            </Box>
          </Box>
        </Box>

        <Box sx={{ border: "1px solid", borderColor: "divider", borderRadius: "5.25px", p: 1.5 }}>
          <Typography component="h2" sx={{ mb: 1, fontSize: 12.25, fontWeight: 600, color: "text.secondary" }}>Bill</Typography>

          <Stack spacing={1} sx={{ fontSize: 12.25 }}>
            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between", border: "1px solid", borderColor: "divider", borderRadius: "3.5px", px: 1.5, py: 1 }}>
              <Box component="span" sx={{ color: "text.secondary" }}>Total Qty/Pcs</Box>
              <Box component="span" sx={{ fontWeight: 600, color: "text.primary" }}>{summary.totalQty.toFixed(2)}/{cartWithTotals.length}</Box>
            </Stack>

            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between", border: "1px solid", borderColor: "divider", borderRadius: "3.5px", px: 1.5, py: 1 }}>
              <Box component="span" sx={{ color: "text.secondary" }}>Total Discount</Box>
              <Box component="span" sx={{ fontWeight: 600, color: "text.primary" }}>{formatMoney(summary.totalDiscount)}</Box>
            </Stack>

            <Stack direction="row" spacing={1} sx={{ alignItems: "center", justifyContent: "space-between", border: "1px solid", borderColor: "divider", borderRadius: "3.5px", px: 1.5, py: 1 }}>
              <Box component="span" sx={{ color: "text.secondary" }}>Addl Discount</Box>
              <TextField
                type="number"
                slotProps={{ htmlInput: { min: 0, step: 0.01 } }}
                value={addlDiscount}
                onChange={(e) => setAddlDiscount(e.target.value)}
                size="small"
                sx={[muiFieldSx, { width: 112, "& .MuiInputBase-input": { textAlign: "right" } }]}
              />
            </Stack>

            <Stack direction="row" spacing={1} sx={{ alignItems: "center", justifyContent: "space-between", border: "1px solid", borderColor: "divider", borderRadius: "3.5px", px: 1.5, py: 1 }}>
              <Box component="span" sx={{ color: "text.secondary" }}>Addl Charge</Box>
              <TextField
                type="number"
                slotProps={{ htmlInput: { min: 0, step: 0.01 } }}
                value={addlCharge}
                onChange={(e) => setAddlCharge(e.target.value)}
                size="small"
                sx={[muiFieldSx, { width: 112, "& .MuiInputBase-input": { textAlign: "right" } }]}
              />
            </Stack>
          </Stack>
        </Box>

        {!paymentDialogMode && <DealerPaymentBlock total={summary.amount} payments={payments} onChange={setPayments} />}
      </Stack>

      <Stack spacing={1.5} sx={{ gridColumn: { xl: "span 9" }, minWidth: 0, minHeight: { xs: 400, xl: 0 } }}>
        <Box sx={{ bgcolor: "background.paper", border: "1px solid", borderColor: "divider", borderRadius: "7px", boxShadow: 1, px: 1.5, py: 1.25 }}>
          <Typography component="h2" sx={{ mb: 1, fontSize: 12.25, fontWeight: 600, color: "text.secondary" }}>Add Product</Typography>
          <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", md: "repeat(12, 1fr)" }, gap: 0.75, alignItems: "end" }}>
            <Box sx={{ gridColumn: { md: "span 4" } }}>
              <Typography component="label" sx={{ display: "block", mb: 0.5, fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Barcode</Typography>
              <TextField
                type="text"
                value={addBarcode}
                onChange={(e) => setAddBarcode(e.target.value)}
                placeholder="Scan / enter barcode"
                size="small"
                fullWidth
                sx={muiFieldSx}
              />
            </Box>
            <Box sx={{ gridColumn: { md: "span 5" } }}>
              <Typography component="label" sx={{ display: "block", mb: 0.5, fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Product (In Stock)</Typography>
              <TextField
                select
                value={addProductKey}
                onChange={(e) => setAddProductKey(e.target.value)}
                size="small"
                fullWidth
                sx={muiFieldSx}
              >
                <MenuItem value="">Select product</MenuItem>
                {productOptions.map((row) => (
                  <MenuItem key={row.value} value={row.value}>
                    {row.label}
                  </MenuItem>
                ))}
              </TextField>
            </Box>
            <Box sx={{ gridColumn: { md: "span 2" } }}>
              <Typography component="label" sx={{ display: "block", mb: 0.5, fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Qty</Typography>
              <TextField
                type="number"
                slotProps={{ htmlInput: { min: 1 } }}
                value={addQty}
                onChange={(e) => setAddQty(e.target.value)}
                size="small"
                fullWidth
                sx={muiFieldSx}
              />
            </Box>
            <Box sx={{ gridColumn: { md: "span 1" } }}>
              <Button
                onClick={handleAddLine}
                className="glass-btn glass-btn-primary"
                fullWidth
                sx={{ display: "inline-flex", height: 32, alignItems: "center", justifyContent: "center" }}
                aria-label="Add product"
              >
                <PlusCircle size={14} />
              </Button>
            </Box>
          </Box>
          <Typography sx={{ mt: 0.75, fontSize: TYPE.small, color: "text.secondary" }}>{selectedStockHint}</Typography>
        </Box>

        <Stack sx={{ bgcolor: "background.paper", border: "1px solid", borderColor: "divider", borderRadius: "7px", boxShadow: 1, flex: 1, minHeight: 0, overflow: "hidden" }}>
          <Box sx={{ borderBottom: 1, borderColor: "divider", px: 2, py: 1.5 }}>
            <Typography component="h2" sx={{ fontSize: 12.25, fontWeight: 600, color: "text.secondary" }}>Added Products</Typography>
          </Box>
          <Box sx={{ flex: 1, minHeight: 0, overflow: "auto" }}>
            <Table sx={{ minWidth: 1048, width: "100%", tableLayout: "fixed", fontSize: 12.25 }}>
              <TableHead sx={{ position: "sticky", top: 0, zIndex: 10, bgcolor: (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.16 : 0.08), color: "text.secondary" }}>
                <TableRow>
                  <TableCell sx={{ width: 112, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "left" }}>Barcode</TableCell>
                  <TableCell sx={{ width: 158, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "left" }}>Product</TableCell>
                  <TableCell sx={{ width: 62, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right" }}>Tax</TableCell>
                  <TableCell sx={{ width: 72, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right" }}>MRP</TableCell>
                  <TableCell sx={{ width: 72, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right" }}>Cost</TableCell>
                  <TableCell sx={{ width: 72, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right" }}>Price</TableCell>
                  <TableCell sx={{ width: 58, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "center" }}>Qty</TableCell>
                  <TableCell sx={{ width: 76, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right" }}>Discount</TableCell>
                  <TableCell sx={{ width: 64, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right" }}>A.D</TableCell>
                  <TableCell sx={{ width: 54, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right" }}>%</TableCell>
                  <TableCell sx={{ width: 86, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right" }}>Amount</TableCell>
                  <TableCell sx={{ width: 40, border: 1, borderColor: "divider", px: 0.5, py: 1, textAlign: "center" }}></TableCell>
                </TableRow>
                <TableRow sx={{ bgcolor: (theme) => alpha(theme.palette.info.main, theme.palette.mode === "dark" ? 0.12 : 0.06) }}>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.barcode}
                      onChange={(e) => handleItemFilterDraftChange("barcode", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="Barcode"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.productName}
                      onChange={(e) => handleItemFilterDraftChange("productName", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="Product"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.tax}
                      onChange={(e) => handleItemFilterDraftChange("tax", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="Tax"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.mrp}
                      onChange={(e) => handleItemFilterDraftChange("mrp", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="MRP"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.cost}
                      onChange={(e) => handleItemFilterDraftChange("cost", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="Cost"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.price}
                      onChange={(e) => handleItemFilterDraftChange("price", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="Price"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.qty}
                      onChange={(e) => handleItemFilterDraftChange("qty", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="Qty"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.discount}
                      onChange={(e) => handleItemFilterDraftChange("discount", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="Discount"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.addlDiscount}
                      onChange={(e) => handleItemFilterDraftChange("addlDiscount", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="A.D"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.discountPerc}
                      onChange={(e) => handleItemFilterDraftChange("discountPerc", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="%"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5 }}>
                    <TextField
                      type="text"
                      value={itemFilterDraft.amount}
                      onChange={(e) => handleItemFilterDraftChange("amount", e.target.value)}
                      onKeyDown={handleItemFilterKeyDown}
                      placeholder="Amount"
                      size="small"
                      fullWidth
                      sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, fontWeight: 400, py: 0.5 } }}
                    />
                  </TableCell>
                  <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.5, textAlign: "center", fontSize: TYPE.small, fontWeight: 400, color: "text.secondary" }}>Enter</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {filteredCartWithTotals.length === 0 ? (
                  <TableRow>
                    <TableCell colSpan={12} sx={{ px: 1.5, py: 4, textAlign: "center", color: "text.disabled" }}>
                      {cartWithTotals.length === 0 ? "No products added yet" : "No products match current filters"}
                    </TableCell>
                  </TableRow>
                ) : (
                  filteredCartWithTotals.map((line) => (
                    <TableRow key={line.lineId} sx={[{ "&:hover": { bgcolor: "action.hover" } }, shortByStock.has(line.stockId) && noStockRowSx]}>
                      <TableCell sx={{ overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap", border: 1, borderColor: "divider", px: 0.75, py: 0.75, fontFamily: "monospace", fontSize: TYPE.small }}>{line.barcode || "-"}</TableCell>
                      <TableCell sx={{ overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap", border: 1, borderColor: "divider", px: 0.75, py: 0.75, fontSize: TYPE.small }}>{line.productName}<NoStockChip shortQty={shortByStock.get(line.stockId)} sx={{ ml: 0.5 }} /></TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.75, py: 0.75, textAlign: "right", fontSize: TYPE.small }}>{line.tax.toFixed(2)}</TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.75, py: 0.75, textAlign: "right", fontSize: TYPE.small }}>{formatMoney(line.mrp || 0)}</TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.75, py: 0.75, textAlign: "right", fontSize: TYPE.small }}>{formatMoney(line.cost)}</TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.75, py: 0.75 }}>
                        <TextField
                          type="number"
                          slotProps={{ htmlInput: { min: 0, step: 0.01 } }}
                          value={line.price}
                          onChange={(e) => handleLineValueChange(line.lineId, "price", e.target.value)}
                          size="small"
                          fullWidth
                          sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, py: 0.25 } }}
                        />
                      </TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.75, py: 0.75, textAlign: "center", fontSize: TYPE.small }}>{line.qty}</TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>
                        <TextField
                          type="number"
                          slotProps={{ htmlInput: { min: 0, step: 0.01 } }}
                          value={line.discount}
                          onChange={(e) => handleLineValueChange(line.lineId, "discount", e.target.value)}
                          size="small"
                          fullWidth
                          sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, py: 0.25 } }}
                        />
                      </TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>
                        <TextField
                          type="number"
                          slotProps={{ htmlInput: { min: 0, step: 0.01 } }}
                          value={line.addlDiscount || 0}
                          onChange={(e) => handleLineValueChange(line.lineId, "addlDiscount", e.target.value)}
                          size="small"
                          fullWidth
                          sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, py: 0.25 } }}
                        />
                      </TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>
                        <TextField
                          type="number"
                          slotProps={{ htmlInput: { min: 0, step: 0.01 } }}
                          value={line.discountPerc || 0}
                          onChange={(e) => handleLineValueChange(line.lineId, "discountPerc", e.target.value)}
                          size="small"
                          fullWidth
                          sx={{ "& .MuiInputBase-input": { textAlign: "right", fontSize: TYPE.small, py: 0.25 } }}
                        />
                      </TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.75, py: 0.75, textAlign: "right", fontSize: TYPE.small, fontWeight: 600 }}>{formatMoney(line.amount)}</TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.5, py: 0.75, textAlign: "center" }}>
                        <IconButton
                          type="button"
                          onClick={() => handleRemoveLine(line.lineId)}
                          size="small"
                          sx={{ color: "error.main", p: 0.25 }}
                          aria-label="Remove line"
                        >
                          <Trash2 size={14} style={{ display: "inline" }} />
                        </IconButton>
                      </TableCell>
                    </TableRow>
                  ))
                )}
              </TableBody>
            </Table>
          </Box>
          <Box sx={{ flexShrink: 0, overflowX: "auto", borderTop: 1, borderColor: "divider", bgcolor: "background.default" }}>
            <Table sx={{ minWidth: 1048, width: "100%", tableLayout: "fixed", fontSize: 12.25 }}>
              <TableBody>
                <TableRow sx={{ bgcolor: "background.default", fontSize: 12.25, fontWeight: 700, color: "text.secondary" }}>
                  <TableCell sx={{ width: 112, border: 1, borderColor: "divider", px: 0.75, py: 1 }}></TableCell>
                  <TableCell sx={{ width: 158, border: 1, borderColor: "divider", px: 0.75, py: 1 }}></TableCell>
                  <TableCell sx={{ width: 62, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right", color: "error.main" }}>{cartColumnTotals.tax.toFixed(2)}</TableCell>
                  <TableCell sx={{ width: 72, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right", color: "error.main" }}>{cartColumnTotals.mrp.toFixed(2)}</TableCell>
                  <TableCell sx={{ width: 72, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right", color: "error.main" }}>{cartColumnTotals.cost.toFixed(2)}</TableCell>
                  <TableCell sx={{ width: 72, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right", color: "error.main" }}>{cartColumnTotals.price.toFixed(2)}</TableCell>
                  <TableCell sx={{ width: 58, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "center", color: "error.main" }}>{cartColumnTotals.qty}</TableCell>
                  <TableCell sx={{ width: 76, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right", color: "error.main" }}>{cartColumnTotals.discount.toFixed(2)}</TableCell>
                  <TableCell sx={{ width: 64, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right", color: "error.main" }}>{cartColumnTotals.addlDiscount.toFixed(2)}</TableCell>
                  <TableCell sx={{ width: 54, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right", color: "error.main" }}>{cartColumnTotals.discountPerc.toFixed(2)}</TableCell>
                  <TableCell sx={{ width: 86, border: 1, borderColor: "divider", px: 0.75, py: 1, textAlign: "right", color: "error.main" }}>{cartColumnTotals.amount.toFixed(2)}</TableCell>
                  <TableCell sx={{ width: 40, border: 1, borderColor: "divider", px: 0.5, py: 1 }}></TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Box>
        </Stack>
      </Stack>
    </Box>
  );

  const renderSearchPage = () => (
    <SearchGridPanel>
      <FilterableDataTable
        rows={searchResults}
        columns={dealerInvoiceSearchColumns}
        loading={searching}
        loadingText="Searching..."
        emptyText="No dealer invoices found"
        searchPlaceholder="Search in dealer invoice fields..."
        showExport={false}
        tablePreferenceKey="sales.dealer_invoice.search"
        onRefresh={() => runDealerInvoiceSearch(null, searchPage, searchLimit)}
        refreshDisabled={searching}
        onExportRows={() => loadAllDealerInvoiceSearchRows()}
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
        onFetchGroupSummaries={fetchDealerInvoiceGroupSummaries}
        onFetchGroupRows={fetchDealerInvoiceGroupRows}
        paginationMode="server"
        enableVirtualization
      />
      <ConfirmDialog open={Boolean(cancelling)} title={`Cancel dealer invoice ${cancelling?.bill_no || ""}?`}
        message="Its items go back into stock and the sale is removed from the books." confirmLabel="Cancel invoice"
        onConfirm={() => void cancelInvoice()} onCancel={() => setCancelling(null)} />
    </SearchGridPanel>
  );

  return (
    <Box sx={{ height: "100%", display: "flex", flexDirection: "column", overflow: "hidden", bgcolor: "background.default", color: "text.primary", ...(showSearchPage ? { height: "100%", minHeight: 0, display: "flex", flexDirection: "column", overflow: "hidden" } : {}) }}>
      <PageHeader
        onBack={showSearchPage ? () => setShowSearchPage(false) : () => navigate("/sales")}
        backLabel={showSearchPage ? "Back to dealer invoice entry" : "Back to sales"}
        title={<>
          <Breadcrumbs
            items={[
              { label: "Sales", onClick: () => navigate("/sales") },
              { label: "Dealer Invoice" },
            ]}
          />
        </>}
        actions={<>
          <Stack direction="row" spacing={1} sx={{ alignItems: "center" }}>
          <Button
            onClick={handleSave}
            disabled={saving || showSearchPage}
            className="glass-btn glass-btn-success"
            sx={{ display: "inline-flex", alignItems: "center" }}
          >
            <Save size={16} style={{marginRight: 4}} />
            {saving ? "Saving..." : "Save"}
          </Button>
          <Button
            onClick={showSearchPage ? () => setShowSearchPage(false) : openSearchPage}
            className="glass-btn glass-btn-primary"
            sx={{ display: "inline-flex", alignItems: "center" }}
            aria-label="Search"
          >
            <Search size={16} style={{marginRight: 4}} />
            {showSearchPage ? "Back" : "Search"}
          </Button>
        </Stack>
        </>}
      />

      <Box sx={showSearchPage ? masterSearchAreaSx : { p: 2, flex: 1, minHeight: 0, overflow: { xs: "auto", xl: "hidden" } }}>
        {showSearchPage ? renderSearchPage() : renderEntryPage()}
        {loading && <Typography sx={{ fontSize: TYPE.small, color: "text.secondary", px: 0.5 }}>Loading master data...</Typography>}
      </Box>

      {approvalRequirement && (
        <ApprovalDialog
          requirement={approvalRequirement}
          onClose={() => setApprovalRequirement(null)}
          onApproved={(token) => {
            const { action, approvalTokens } = approvalRequirement;
            setApprovalRequirement(null);
            toast.success("Approved. Saving the dealer invoice…");
            // A dealer invoice can need two approvals (discount, then credit): keep the first token for the retry.
            void handleSave({ approvalTokens: { ...approvalTokens, [action]: token } });
          }}
        />
      )}
      <TaxChargeTypeDialog
        open={taxChargeTypeDialog.open}
        value={taxChargeTypeDialog.value}
        onClose={() => setTaxChargeTypeDialog({ open: false, lineId: null, value: "" })}
        onConfirm={handleSaveTaxChargeType}
      />
      {paymentDialogOpen && (
        <DealerPaymentDialog total={summary.amount} payments={payments} onChange={setPayments} saving={saving}
          onClose={() => setPaymentDialogOpen(false)}
          onConfirm={() => { setPaymentDialogOpen(false); void handleSave({ paymentConfirmed: true }); }} />
      )}
    </Box>
  );
};

export default DealerInvoice;
