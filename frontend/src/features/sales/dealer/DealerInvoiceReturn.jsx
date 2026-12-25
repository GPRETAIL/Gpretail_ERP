import { TYPE } from "@/shared/theme/typeScale";
import PageHeader from "@/shared/components/PageHeader";
import { masterSearchAreaSx } from "@/shared/theme/erpUi";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import useSearchGrid, { createSearchGridAdapter } from "@/shared/hooks/useSearchGrid";
import React, { useCallback, useEffect, useMemo, useState, useRef } from "react";
import { PlusCircle, Save, Search, Trash2 } from "lucide-react";
import { toast } from "react-toastify";
import { lineAmounts } from "@/features/sales/pos/utils/posSalesUtils";
import { useNavigate } from "react-router-dom";
import api from "@/shared/api/apiClient";
import ApprovalDialog from "@/features/sales/approvals/components/ApprovalDialog";
import { approvalRequirementFrom, isApprovalRequired } from "@/features/sales/approvals/utils/approvals";
import fetchAllRows from "@/shared/api/fetchAllRows";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import AsyncSearchSelect from "@/shared/components/AsyncSearchSelect";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import { createGroupFetchers } from "@/shared/utils/serverGrouping";
import { Box, Stack, Typography, TextField, MenuItem, IconButton, Button, Table, TableHead, TableBody, TableRow, TableCell, alpha } from "@mui/material";
import { muiFieldSx } from "@/shared/theme/formControlSizes";


// dealer-invoice-returns reuses DealerInvoiceController::groupedSummary() (same underlying
// dealer_invoices table -- returnsIndex() just calls index() directly), so this matches
// config('pagination.resources.dealer_invoices.groupable_columns') on the backend.
const { onFetchGroupSummaries: fetchDealerInvoiceReturnGroupSummaries, onFetchGroupRows: fetchDealerInvoiceReturnGroupRows } =
  createGroupFetchers("/dealer-invoice-returns", { customer_name: "customer_id" });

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
});

const buildTaxRow = (line, taxes) => {
  const tax = taxes.find((row) => String(row.id) === String(line.taxTypeId));
  const taxPerc = Math.max(0, toNum(tax?.tax_percentage, 0));
  const taxValue = Math.max(0, toNum(line.taxValue, 0));
  const taxAmount = round2(taxValue * (taxPerc / 100));

  return {
    ...line,
    taxName: tax?.name || "",
    taxPerc,
    taxValue,
    taxAmount,
  };
};

const mapInvoiceOption = (row) => ({
  value: String(row.id),
  id: String(row.id),
  label: `${row.bill_no}, ${String(row.invoice_date || "").slice(0, 10).split("-").reverse().join("/")}, ₹${formatMoney(row.amount)}`,
});

/** The lines of an invoice that still have pieces to come back, as this page keeps them. */
const invoiceReturnLines = (invoice, stockRows) => (invoice?.items || []).filter((item) => toNum(item.left_qty, 0) > 0).map((item) => {
  const label = stockRows.find((row) => row.id === String(item.barcode_id));
  return withQty({
    lineId: `invoice-${item.id}`,
    stockId: item.barcode_id ? String(item.barcode_id) : "",
    productId: item.product_id,
    variantId: item.variant_id ?? null,
    barcode: item.barcode || "",
    productName: item.product_name || "Unknown Product",
    maxQty: toNum(item.left_qty, 0),
    unitDiscount: toNum(item.quantity, 0) > 0 ? toNum(item.discount, 0) / toNum(item.quantity, 0) : 0,
    mrp: label?.mrp ?? toNum(item.price, 0),
    cost: label?.cost ?? 0,
    price: toNum(item.price, 0),
    tax: toNum(item.tax_rate, 0),
    taxInclusive: Boolean(item.tax_inclusive),
    discount: 0,
    addlDiscount: 0,
    discountPerc: 0,
  }, toNum(item.left_qty, 0));
});

/** A line with another quantity; the discount an invoice gave stays the same per piece. */
const withQty = (line, qty) => ({ ...line, qty, ...(line.unitDiscount !== undefined ? { discount: round2(line.unitDiscount * qty) } : {}) });

const DealerInvoiceReturn = () => {
  const navigate = useNavigate();

  const [now, setNow] = useState(new Date());
  const [returnNo, setReturnNo] = useState("");
  const [customers, setCustomers] = useState([]);
  const [taxes, setTaxes] = useState([]);
  const [customerId, setCustomerId] = useState("");


  const [addlDiscount, setAddlDiscount] = useState("0");
  const [addlCharge, setAddlCharge] = useState("0");
  // The invoice the goods were sold on, with what can still come back from it. Empty: a return without an invoice.
  const [source, setSource] = useState(null);
  const [customerInvoices, setCustomerInvoices] = useState([]);
  const [discountTyped, setDiscountTyped] = useState(false);
  const [taxLines, setTaxLines] = useState([]);
  // A return above the user's refund limit, or without an invoice: a supervisor approves it, then it is saved again.
  const [approvalRequirement, setApprovalRequirement] = useState(null);
  const [taxDraft, setTaxDraft] = useState(createEmptyTaxLine);

  const [stockRows, setStockRows] = useState([]);
  const [productOptions, setProductOptions] = useState([]);
  const [addBarcode, setAddBarcode] = useState("");
  const [addProductKey, setAddProductKey] = useState("");
  const [addQty, setAddQty] = useState("1");
  const [cart, setCart] = useState([]);
  const [itemFilterDraft, setItemFilterDraft] = useState(createDefaultItemFilters);
  const [itemFilters, setItemFilters] = useState(createDefaultItemFilters);

  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [showSearchPage, setShowSearchPage] = useState(false);
  const searchGrid = useSearchGrid({
    adapter: createSearchGridAdapter("/dealer-invoice-returns"), enabled: showSearchPage,
    onError: err => toast.error(err.response?.data?.message || "Failed to load records"),
  });
  const loadSearchGrid = searchGrid.load;
  const { rows: searchResults, loading: searching, page: searchPage, setPage: setSearchPage, limit: searchLimit, setLimit: setSearchLimit, pagination: searchPagination } = searchGrid;
  const [searchFilters, setSearchFilters] = useState({
    search: "",
    returnNo: "",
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

  const loadNextReturnNo = useCallback(async () => {
    try {
      const res = await api.get("/dealer-invoice-returns/next-return-no");
      setReturnNo(res.data?.data || "");
    } catch {
      setReturnNo("");
    }
  }, []);

  const loadMasterData = useCallback(async () => {
    try {
      const [customersRes, barcodesRes, taxesRes] = await Promise.all([
        // Was default (~50 rows), no way to search beyond it -- customer now has real async
        // search (handleAsyncCustomerSearch below) covering the real table.
        api.get("/customers", { params: { limit: 300 } }).catch(() => ({ data: { data: [] } })),
        // Labels with their real stock: plain /barcodes carries no qty, which emptied the in-stock list.
        fetchAllRows("/barcodes/physical-stock", { params: { view: "picker" } }).catch(() => []),
        api.get("/taxes").catch(() => ({ data: { data: [] } })),
      ]);

      const customerRows = customersRes.data?.data || [];
      // row.mobile_no doesn't exist on the /customers response (the real field is `phone`).
      setCustomers(customerRows.map(mapCustomerOption));
      setTaxes(taxesRes.data?.data || []);

      const stock = barcodesRes
        .map((row) => {
          const productName = row.product_name || "Unknown Product";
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
            taxInclusive: Boolean(row.tax_inclusive),
            tax: toNum(row.sales_tax_rate, 0), // The product's sales tax at this price, from the server.
          };
        })
        .filter((row) => row.barcode);

      setStockRows(stock);

      const groupedProducts = new Map();
      const countedStock = new Set();
      stock.forEach((row) => {
        const key = normalize(row.productName);
        if (!key) return;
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
      toast.error("Failed to load dealer invoice return data");
    }
  }, []);

  useEffect(() => {
    let mounted = true;
    (async () => {
      setLoading(true);
      await Promise.all([loadMasterData(), loadNextReturnNo()]);
      if (mounted) setLoading(false);
    })();
    return () => {
      mounted = false;
    };
  }, [loadMasterData, loadNextReturnNo]);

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

  const findInvoices = useCallback(async (search = "") => {
    if (!customerId) return [];
    const res = await api.get("/dealer-invoices", { params: { customer_id: customerId, returnable: 1, limit: 50, ...(search ? { search } : {}) } });
    return (res.data?.data || []).map(mapInvoiceOption);
  }, [customerId]);

  useEffect(() => {
    let alive = true;
    findInvoices().then((rows) => alive && setCustomerInvoices(rows)).catch(() => alive && setCustomerInvoices([]));
    return () => { alive = false; };
  }, [findInvoices]);

  const searchInvoices = useCallback(async (query) => {
    const found = await findInvoices(String(query || "").trim()).catch(() => []);
    setCustomerInvoices((prev) => [...prev, ...found.filter((row) => !prev.some((old) => old.value === row.value))]);
    return found;
  }, [findInvoices]);

  const clearSource = () => {
    setSource(null);
    setCart([]);
    setAddlDiscount("0");
    setDiscountTyped(false);
  };

  const changeCustomer = (id) => {
    if (id === customerId) return;
    if (source) clearSource();
    setCustomerInvoices([]);
    setCustomerId(id);
  };

  // Fills the list with the goods left on the invoice, at the price, discount and GST they were billed at.
  const changeInvoice = async (id) => {
    if (!id) {
      clearSource();
      return;
    }
    try {
      const invoice = (await api.get(`/dealer-invoices/${id}`)).data?.data;
      const lines = invoiceReturnLines(invoice, stockRows);
      if (lines.length === 0) {
        toast.info(`Everything on invoice ${invoice.bill_no} is already returned.`);
        return;
      }
      setSource({ id: String(invoice.id), billNo: invoice.bill_no, lines, billDiscount: toNum(invoice.bill_discount, 0), subtotal: toNum(invoice.subtotal, 0), left: toNum(invoice.left_amount, 0) });
      setCart(lines);
      setAddlDiscount("0");
      setDiscountTyped(false);
    } catch (err) {
      toast.error(err?.response?.data?.message || "Could not open that invoice. Try again.");
    }
  };

  const selectedStockHint = useMemo(() => {
    if (source) return `Only the goods of invoice ${source.billNo} can be added`;
    const byBarcode = normalize(addBarcode);
    if (byBarcode) {
      const row = stockRows.find((s) => normalize(s.barcode) === byBarcode);
      if (!row) return "Barcode not found in current stock";
      return `Current stock for ${row.barcode}: ${Math.max(0, row.qty)} pcs`;
    }

    const byProduct = normalize(addProductKey);
    if (byProduct) {
      const total = stockRows
        .filter((s) => normalize(s.productName) === byProduct)
        .reduce((sum, s) => sum + Math.max(0, s.qty), 0);
      return `Current stock for selected product: ${total} pcs`;
    }

    return "Add by barcode or by selecting a product in stock";
  }, [addBarcode, addProductKey, stockRows, source]);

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
        // Discount first, then tax, as the invoice and the server do.
        const totalLineDiscount = Math.min(round2(discount + addlDiscount + percentDiscountAmount), round2(subtotal));
        const { taxAmount, total } = lineAmounts({ qty, price, discount: totalLineDiscount, tax, taxInclusive: line.taxInclusive });
        return {
          ...line,
          mrp,
          subtotal,
          taxAmount,
          total,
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
          taxable: acc.taxable + row.taxValue,
          tax: acc.tax + row.taxAmount,
        }),
        { taxable: 0, tax: 0 }
      ),
    [taxRows]
  );

  const summary = useMemo(() => {
    const lineAmount = round2(cartWithTotals.reduce((sum, line) => sum + line.total, 0));
    const totalQty = cartWithTotals.reduce((sum, line) => sum + toNum(line.qty, 0), 0);
    const totalDiscount = round2(cartWithTotals.reduce((sum, line) => sum + line.totalLineDiscount, 0));
    // The invoice's discount on the whole bill comes off the return for the share of the goods coming back, until one is typed.
    const goods = cartWithTotals.reduce((sum, line) => sum + line.subtotal, 0);
    const share = source?.subtotal > 0 ? round2((source.billDiscount * goods) / source.subtotal) : 0;
    const addlDiscountNum = source && !discountTyped ? share : Math.max(0, toNum(addlDiscount, 0));
    const addlChargeNum = Math.max(0, toNum(addlCharge, 0));
    const extraTax = round2(taxSummary.tax);
    const amount = Math.max(0, round2(lineAmount + extraTax - addlDiscountNum + addlChargeNum));

    return {
      totalQty,
      totalDiscount,
      addlDiscountNum,
      addlChargeNum,
      taxAmount: extraTax,
      amount,
    };
  }, [cartWithTotals, addlDiscount, addlCharge, taxSummary, source, discountTyped]);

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

    if (source) {
      const sold = source.lines.find((line) => (barcodeQuery ? normalize(line.barcode) === barcodeQuery : normalize(line.productName) === productQuery));
      if (!sold) {
        toast.error(`That item is not on invoice ${source.billNo}, or all of it is already returned`);
        return;
      }
      const now = toNum(cart.find((line) => line.lineId === sold.lineId)?.qty, 0);
      if (now + quantity > sold.maxQty) {
        toast.error(`Only ${sold.maxQty} of ${sold.productName} can be returned on invoice ${source.billNo}`);
        return;
      }
      setCart((prev) => (prev.some((line) => line.lineId === sold.lineId)
        ? prev.map((line) => (line.lineId === sold.lineId ? withQty(line, now + quantity) : line))
        : [...prev, withQty(sold, quantity)]));
      setAddBarcode("");
      setAddProductKey("");
      setAddQty("1");
      return;
    }

    let label = null;
    if (barcodeQuery) {
      label = stockRows.find((row) => normalize(row.barcode) === barcodeQuery) || null;
      if (!label) {
        toast.error("Barcode not found in stock");
        return;
      }
    } else {
      const candidates = stockRows
        .filter((row) => normalize(row.productName) === productQuery)
        .map((row) => ({ row }))
        .sort((a, b) => a.row.productName.localeCompare(b.row.productName));

      label = candidates[0]?.row || null;
      if (!label) {
        toast.error("Selected product not found");
        return;
      }
    }

    setCart((prev) => {
      const index = prev.findIndex((line) => line.stockId === label.id);
      if (index === -1) {
        return [
          ...prev,
          {
            lineId: `${label.id}-${Date.now()}`,
            stockId: label.id,
            productId: label.productId,
            variantId: label.variantId,
            barcode: label.barcode,
            productName: label.productName,
            qty: quantity,
            mrp: label.mrp,
            price: label.price,
            tax: label.tax,
            taxInclusive: label.taxInclusive,
            cost: label.cost,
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

  const handleQtyChange = (lineId, raw) => {
    setCart((prev) => prev.map((line) => (line.lineId === lineId ? withQty(line, Math.min(Math.max(0, toNum(raw, 0)), line.maxQty ?? Infinity)) : line)));
  };

  const handleTaxDraftChange = (key, value) => {
    setTaxDraft((prev) => ({ ...prev, [key]: value }));
  };

  const handleAddTaxLine = () => {
    if (!taxDraft.taxTypeId) {
      toast.error("Please select a tax");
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

  const handleItemFilterDraftChange = (field, value) => {
    setItemFilterDraft((prev) => ({ ...prev, [field]: value }));
  };

  const applyItemFilters = useCallback(() => {
    setItemFilters(itemFilterDraft);
  }, [itemFilterDraft]);

  const handleItemFilterKeyDown = useCallback(
    (event) => {
      if (event.key === "Enter") {
        event.preventDefault();
        applyItemFilters();
      }
    },
    [applyItemFilters]
  );

  const handleRemoveLine = (lineId) => {
    setCart((prev) => prev.filter((line) => line.lineId !== lineId));
  };

  const handleResetEntry = () => {
    setSource(null);
    setDiscountTyped(false);
    setCustomerId("");
    setAddlDiscount("0");
    setAddlCharge("0");
    setAddBarcode("");
    setAddProductKey("");
    setAddQty("1");
    setCart([]);
    setTaxLines([]);
    setTaxDraft(createEmptyTaxLine());
    setItemFilterDraft(createDefaultItemFilters());
    setItemFilters(createDefaultItemFilters());
  };

  const handleSave = async (approvalToken) => {
    if (!customerId) {
      toast.error("Please select customer");
      return;
    }

    if (cartWithTotals.length === 0) {
      toast.error("Add at least one product before save");
      return;
    }

    if (cartWithTotals.some((line) => !(toNum(line.qty, 0) > 0))) {
      toast.error("Enter the quantity that came back, or remove the line");
      return;
    }

    const payload = {
      customerId,
      dealerInvoiceId: source?.id || null,
      ...(typeof approvalToken === "string" ? { approvalToken } : {}),
      addlDiscount: summary.addlDiscountNum,
      addlCharge: summary.addlChargeNum,
      taxLines: taxRows.map((row) => ({
        taxTypeId: row.taxTypeId,
        taxValue: row.taxValue,
        taxDiscount: 0,
        taxAmount: row.taxAmount,
      })),
      returnAt: now.toISOString(),
      items: cartWithTotals.map((line) => ({
        barcodeId: line.stockId || undefined,
        productId: line.productId,
        variantId: line.variantId,
        barcode: line.barcode,
        productName: line.productName,
        qty: line.qty,
        price: line.price,
        tax: line.tax,
        taxInclusive: Boolean(line.taxInclusive),
        cost: line.cost,
        discount: line.totalLineDiscount,
      })),
    };

    setSaving(true);
    try {
      const res = await api.post("/dealer-invoice-returns", payload);
      const savedReturnNo = res.data?.data?.return_no;
      toast.success(`Dealer return ${savedReturnNo} saved`);
      handleResetEntry();
      await Promise.all([loadMasterData(), loadNextReturnNo()]);
    } catch (err) {
      if (isApprovalRequired(err)) {
        setApprovalRequirement(approvalRequirementFrom(err));
        return;
      }
      toast.error(err?.response?.data?.message || "Failed to save dealer invoice return");
    } finally {
      setSaving(false);
    }
  };

  const runDealerInvoiceReturnSearch = useCallback((overrideFilters = null, pageOverride = 1, limitOverride = searchLimit) => {
    const filters = overrideFilters || searchFiltersRef.current;
    const params = {};
    if (String(filters.search || "").trim()) params.search = filters.search;
    if (String(filters.returnNo || "").trim()) params.returnNo = filters.returnNo;
    if (String(filters.customerName || "").trim()) params.customerName = filters.customerName;
    if (String(filters.product || "").trim()) params.product = filters.product;
    loadSearchGrid(params, pageOverride, limitOverride);
  }, [loadSearchGrid, searchLimit]);

  const loadAllDealerInvoiceReturnSearchRows = useCallback(
    async (overrideFilters = null) => {
      const filters = overrideFilters || searchFilters;
      const params = {};
      if (String(filters.search || "").trim()) params.search = filters.search;
      if (String(filters.returnNo || "").trim()) params.returnNo = filters.returnNo;
      if (String(filters.customerName || "").trim()) params.customerName = filters.customerName;
      if (String(filters.product || "").trim()) params.product = filters.product;

      return fetchAllRows("/dealer-invoice-returns", { params });
    },
    [searchFilters]
  );

  const openSearchPage = async () => {
    setShowSearchPage(true);
    setSearchPage(1);
    const empty = { search: "", returnNo: "", customerName: "", product: "" };
    setSearchFilters(empty);
    await runDealerInvoiceReturnSearch(empty, 1, searchLimit);
  };

  const handleServerSearch = useCallback(({ query }) => {
    setSearchFilters((prev) => {
      const nextFilters = { ...prev, search: query };
      runDealerInvoiceReturnSearch(nextFilters, 1, searchLimit);
      return nextFilters;
    });
    setSearchPage(1);
  }, [runDealerInvoiceReturnSearch, searchLimit, setSearchPage]);

  const dealerInvoiceReturnSearchColumns = useMemo(
    () => [
      {
        key: "return_no",
        label: "Return No",
        valueGetter: (row) => row.return_no || "-",
      },
      {
        key: "return_at",
        label: "Date",
        valueGetter: (row) => row.return_at || "",
        render: (value) => (value ? new Date(value).toLocaleString() : "-"),
        searchValue: (row) => (row.return_at ? new Date(row.return_at).toLocaleString() : ""),
      },
      {
        key: "customer_name",
        label: "Customer",
        valueGetter: (row) => row.customer_name || row.customer?.name || "-",
      },
      {
        key: "dealer_invoice",
        label: "Against Invoice",
        valueGetter: (row) => row.dealer_invoice?.bill_no || "",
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
    ],
    []
  );


  const renderEntryPage = () => (
    <Box sx={{ display: "grid", height: { xs: "auto", xl: "100%" }, minHeight: 0, gridTemplateColumns: { xs: "minmax(0, 1fr)", xl: "repeat(12, minmax(0, 1fr))" }, gap: 1.5 }}>
      <Stack spacing={1.5} sx={{ gridColumn: { xl: "span 3" }, height: { xs: "auto", xl: "100%" }, minWidth: 0, minHeight: 0, overflowY: "auto", overflowX: "hidden", borderRadius: "7px", border: "1px solid", borderColor: "divider", bgcolor: "background.paper", p: 1.5, boxShadow: 1, fontSize: 12.25 }}>
        <Box sx={{ display: "grid", gridTemplateColumns: "repeat(3, 1fr)", gap: 0.75, fontSize: TYPE.small }}>
          <Box sx={{ borderRadius: "3.5px", border: "1px solid", borderColor: "divider", px: 1, py: 0.75 }}>
            <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>Return No</Typography>
            <Typography sx={{ fontWeight: 600, fontSize: TYPE.small, overflowWrap: "anywhere" }}>{returnNo || "-"}</Typography>
          </Box>
          <Box sx={{ borderRadius: "3.5px", border: "1px solid", borderColor: "divider", px: 1, py: 0.75 }}>
            <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>Date</Typography>
            <Typography sx={{ fontWeight: 600, fontSize: TYPE.small }}>{now.toLocaleDateString()}</Typography>
          </Box>
          <Box sx={{ borderRadius: "3.5px", border: "1px solid", borderColor: "divider", px: 1, py: 0.75 }}>
            <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>Time</Typography>
            <Typography sx={{ fontWeight: 600, fontSize: TYPE.small }}>{now.toLocaleTimeString()}</Typography>
          </Box>
        </Box>

        <Box>
          <Typography component="label" sx={{ display: "block", mb: 0.5, fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Customer Name</Typography>
          <AsyncSearchSelect
            name="customerId"
            value={customerId}
            onChange={(e) => changeCustomer(e.target.value)}
            options={customers}
            onAsyncSearch={handleAsyncCustomerSearch}
            placeholder="Select customer"
            searchPlaceholder="Search customer..."
          />
          {selectedCustomer && (
            <Typography sx={{ mt: 0.75, borderRadius: "3.5px", border: "1px solid", borderColor: (theme) => alpha(theme.palette.success.main, 0.4), bgcolor: (theme) => alpha(theme.palette.success.main, theme.palette.mode === "dark" ? 0.16 : 0.08), p: 1, fontSize: TYPE.small, color: "success.dark" }}>
              Selected: {selectedCustomer.label}
            </Typography>
          )}
        </Box>

        <Box>
          <Typography component="label" sx={{ display: "block", mb: 0.5, fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Against Invoice</Typography>
          <AsyncSearchSelect
            name="dealerInvoiceId"
            value={source?.id || ""}
            onChange={(e) => void changeInvoice(e.target.value)}
            options={customerInvoices}
            onAsyncSearch={searchInvoices}
            disabled={!customerId}
            placeholder={customerId ? "Without an invoice" : "Select the customer first"}
            searchPlaceholder="Search invoice number..."
          />
          <Typography sx={{ mt: 0.5, fontSize: TYPE.small, color: "text.secondary" }}>
            {source ? `The goods left on ${source.billNo} are in the list. Lower the quantity or remove what did not come back. Up to ₹${formatMoney(source.left)} can be returned.`
              : "Choose the invoice to take the return off its balance, at the price it was billed."}
          </Typography>
        </Box>

        <Box sx={{ borderRadius: "5.25px", border: "1px solid", borderColor: "divider", p: 1 }}>
          <Box sx={{ display: "grid", gridTemplateColumns: "minmax(0,1.2fr) minmax(0,0.85fr) minmax(0,0.85fr) minmax(0,0.95fr) 30px", alignItems: "center", gap: 0.75, px: 0.5, fontSize: TYPE.small, fontWeight: 700, textTransform: "uppercase", letterSpacing: 0.5, color: "error.dark" }}>
            <Box>Type</Box>
            <Box>Cost</Box>
            <Box>Tax</Box>
            <Box>Amount</Box>
            <Box></Box>
          </Box>

          <Box sx={{ mt: 0.5, mb: 1.5, display: "grid", gridTemplateColumns: "minmax(0,1.2fr) minmax(0,0.85fr) minmax(0,0.85fr) minmax(0,0.95fr) 30px", alignItems: "center", gap: 0.75 }}>
            <TextField
              select
              value={taxDraft.taxTypeId}
              onChange={(e) => handleTaxDraftChange("taxTypeId", e.target.value)}
              size="small"
              sx={[muiFieldSx, { minWidth: 0 }]}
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
              placeholder="cost"
              size="small"
              sx={[muiFieldSx, { minWidth: 0 }]}
            />
            <TextField
              type="text"
              value={taxDraft.taxTypeId ? `${taxDraftRow.taxPerc.toFixed(2)}%` : ""}
              slotProps={{ input: { readOnly: true } }}
              placeholder="tax"
              size="small"
              sx={[muiFieldSx, { minWidth: 0, "& .MuiInputBase-root": { bgcolor: "action.hover" }, "& .MuiInputBase-input": { color: "text.secondary" } }]}
            />
            <TextField
              type="text"
              value={taxDraftRow.taxAmount ? taxDraftRow.taxAmount.toFixed(2) : ""}
              slotProps={{ input: { readOnly: true } }}
              placeholder="amount"
              size="small"
              sx={[muiFieldSx, { minWidth: 0, "& .MuiInputBase-root": { bgcolor: "action.hover" }, "& .MuiInputBase-input": { color: "text.secondary" } }]}
            />
            <Button
              type="button"
              onClick={handleAddTaxLine}
              className="glass-btn glass-btn-primary"
              sx={{ display: "inline-flex", height: 28, width: 28, minWidth: 0, alignItems: "center", justifyContent: "center" }}
              title="Add tax line"
            >
              <PlusCircle size={14} />
            </Button>
          </Box>

          <Box sx={{ borderRadius: "3.5px", border: "1px solid", borderColor: "divider" }}>
            <Box sx={{ display: "grid", gridTemplateColumns: "minmax(0,1fr) minmax(0,1fr) minmax(0,1fr) minmax(0,1fr) 30px", gap: 0.75, borderBottom: 1, borderColor: "divider", bgcolor: "background.paper", px: 1, py: 1, fontSize: TYPE.small, fontWeight: 600, color: "text.secondary" }}>
              <Box>Type</Box>
              <Box>Cost</Box>
              <Box>Tax</Box>
              <Box>Amount</Box>
              <Box></Box>
            </Box>
            <Box sx={{ height: 96, overflowY: "auto" }}>
              {taxRows.length > 0 ? (
                taxRows.map((line) => (
                  <Box key={line.id} sx={{ display: "grid", gridTemplateColumns: "minmax(0,1fr) minmax(0,1fr) minmax(0,1fr) minmax(0,1fr) 30px", alignItems: "center", gap: 0.75, borderBottom: 1, borderColor: "divider", "&:last-child": { borderBottom: 0 }, px: 1, py: 1, fontSize: TYPE.small, color: "text.primary" }}>
                    <Box sx={{ overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{line.taxName || "-"}</Box>
                    <Box>{line.taxValue.toFixed(2)}</Box>
                    <Box>{line.taxPerc.toFixed(2)}%</Box>
                    <Box>{line.taxAmount.toFixed(2)}</Box>
                    <Box sx={{ display: "flex", alignItems: "center", justifyContent: "center" }}>
                      <IconButton
                        type="button"
                        onClick={() => handleRemoveTaxLine(line.id)}
                        size="small"
                        sx={{ color: "error.main", p: 0.25 }}
                        title="Remove tax row"
                      >
                        <Trash2 size={14} />
                      </IconButton>
                    </Box>
                  </Box>
                ))
              ) : (
                <Box sx={{ display: "flex", height: "100%", alignItems: "center", justifyContent: "center", px: 2, fontSize: 12.25, color: "text.disabled" }}>No tax rows added</Box>
              )}
            </Box>
            <Box sx={{ display: "grid", gridTemplateColumns: "repeat(4, 1fr)", gap: 0.75, borderTop: 1, borderColor: "divider", bgcolor: "action.hover", px: 1, py: 1, fontSize: TYPE.small, fontWeight: 700, color: "text.primary" }}>
              <Box>-</Box>
              <Box>{taxSummary.taxable.toFixed(2)}</Box>
              <Box>-</Box>
              <Box>{taxSummary.tax.toFixed(2)}</Box>
            </Box>
          </Box>
        </Box>

        <Box sx={{ borderRadius: "5.25px", border: "1px solid", borderColor: "divider", p: 1.5 }}>
          <Typography component="h2" sx={{ mb: 1, fontSize: 12.25, fontWeight: 600, color: "text.secondary" }}>Bill</Typography>

          <Stack spacing={1} sx={{ fontSize: 12.25 }}>
            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between", borderRadius: "3.5px", border: "1px solid", borderColor: "divider", px: 1.5, py: 1 }}>
              <Box component="span" sx={{ color: "text.secondary" }}>Total Qty/Pcs</Box>
              <Box component="span" sx={{ fontWeight: 600 }}>{summary.totalQty.toFixed(2)}/{cartWithTotals.length}</Box>
            </Stack>

            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between", borderRadius: "3.5px", border: "1px solid", borderColor: "divider", px: 1.5, py: 1 }}>
              <Box component="span" sx={{ color: "text.secondary" }}>Total Discount</Box>
              <Box component="span" sx={{ fontWeight: 600 }}>{formatMoney(summary.totalDiscount)}</Box>
            </Stack>

            <Stack direction="row" spacing={1} sx={{ alignItems: "center", justifyContent: "space-between", borderRadius: "3.5px", border: "1px solid", borderColor: "divider", px: 1.5, py: 1 }}>
              <Box component="span" sx={{ color: "text.secondary" }}>Addl Discount</Box>
              <TextField
                type="number"
                slotProps={{ htmlInput: { min: 0, step: 0.01 } }}
                value={source && !discountTyped ? summary.addlDiscountNum : addlDiscount}
                onChange={(e) => { setDiscountTyped(true); setAddlDiscount(e.target.value); }}
                size="small"
                sx={[muiFieldSx, { width: 112, "& .MuiInputBase-input": { textAlign: "right" } }]}
              />
            </Stack>

            <Stack direction="row" spacing={1} sx={{ alignItems: "center", justifyContent: "space-between", borderRadius: "3.5px", border: "1px solid", borderColor: "divider", px: 1.5, py: 1 }}>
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
      </Stack>

      <Stack spacing={1.5} sx={{ gridColumn: { xl: "span 9" }, minWidth: 0, minHeight: { xs: 400, xl: 0 } }}>
        <Box sx={{ borderRadius: "7px", border: "1px solid", borderColor: "divider", bgcolor: "background.paper", px: 1.5, py: 1.25, boxShadow: 1 }}>
          <Typography component="h2" sx={{ mb: 1, fontSize: 12.25, fontWeight: 600, color: "text.secondary" }}>Add Product</Typography>
          <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", md: "repeat(12, 1fr)" }, gap: 0.75, alignItems: "end" }}>
            <Box sx={{ gridColumn: { md: "span 4" } }}>
              <Typography component="label" sx={{ display: "block", mb: 0.5, fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Barcode</Typography>
              <TextField
                type="text"
                value={addBarcode}
                onChange={(e) => setAddBarcode(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key !== "Enter") return;
                  e.preventDefault();
                  handleAddLine();
                  e.target.select();
                }}
                slotProps={{ htmlInput: { "data-enter-ignore": "true" } }}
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

        <Stack sx={{ minHeight: 0, flex: 1, overflow: "hidden", borderRadius: "7px", border: "1px solid", borderColor: "divider", bgcolor: "background.paper", boxShadow: 1 }}>
          <Box sx={{ borderBottom: 1, borderColor: "divider", px: 2, py: 1.5 }}>
            <Typography component="h2" sx={{ fontSize: 12.25, fontWeight: 600, color: "text.secondary" }}>Added Products</Typography>
          </Box>
          <Box sx={{ minHeight: 0, flex: 1, overflow: "auto" }}>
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
                    <TableRow key={line.lineId} sx={{ "&:hover": { bgcolor: "action.hover" } }}>
                      <TableCell sx={{ overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap", border: 1, borderColor: "divider", px: 0.75, py: 0.75, fontFamily: "monospace", fontSize: TYPE.small }}>{line.barcode || "-"}</TableCell>
                      <TableCell sx={{ overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap", border: 1, borderColor: "divider", px: 0.75, py: 0.75, fontSize: TYPE.small }}>{line.productName}</TableCell>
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
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.75, py: 0.75, textAlign: "center", fontSize: TYPE.small }}>
                        <TextField
                          type="number"
                          slotProps={{ htmlInput: { min: 0, max: line.maxQty, "aria-label": `Quantity of ${line.productName}` } }}
                          value={line.qty}
                          onChange={(e) => handleQtyChange(line.lineId, e.target.value)}
                          size="small"
                          fullWidth
                          sx={{ "& .MuiInputBase-input": { textAlign: "center", fontSize: TYPE.small, px: 0.5, py: 0.25 } }}
                        />
                      </TableCell>
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.75, py: 0.75, textAlign: "right" }}>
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
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.75, py: 0.75, textAlign: "right" }}>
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
                      <TableCell sx={{ border: 1, borderColor: "divider", px: 0.75, py: 0.75, textAlign: "right" }}>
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
                          <Trash2 size={14} />
                        </IconButton>
                      </TableCell>
                    </TableRow>
                  ))
                )}
              </TableBody>
            </Table>
          </Box>
          <Box sx={{ flexShrink: 0, overflowX: "auto", borderTop: 1, borderColor: "divider", bgcolor: "action.hover" }}>
            <Table sx={{ minWidth: 1048, width: "100%", tableLayout: "fixed", fontSize: 12.25 }}>
              <TableBody>
                <TableRow sx={{ bgcolor: "action.hover", fontSize: 12.25, fontWeight: 700, color: "text.secondary" }}>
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
        columns={dealerInvoiceReturnSearchColumns}
        loading={searching}
        loadingText="Searching..."
        emptyText="No dealer invoice returns found"
        searchPlaceholder="Search in dealer invoice return fields..."
        showExport={false}
        tablePreferenceKey="sales.dealer_invoice_return.search"
        onRefresh={() => runDealerInvoiceReturnSearch(null, searchPage, searchLimit)}
        refreshDisabled={searching}
        onExportRows={() => loadAllDealerInvoiceReturnSearchRows()}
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
        onFetchGroupSummaries={fetchDealerInvoiceReturnGroupSummaries}
        onFetchGroupRows={fetchDealerInvoiceReturnGroupRows}
        paginationMode="server"
        enableVirtualization
      />
    </SearchGridPanel>
  );

  return (
    <Box sx={{ height: "100%", display: "flex", flexDirection: "column", overflow: "hidden", bgcolor: "background.default", color: "text.primary", ...(showSearchPage ? { height: "100%", minHeight: 0, display: "flex", flexDirection: "column", overflow: "hidden" } : {}) }}>
      <PageHeader
        onBack={showSearchPage ? () => setShowSearchPage(false) : () => navigate("/sales")}
        backLabel={showSearchPage ? "Back to dealer invoice return entry" : "Back to sales"}
        title={<>
          <Breadcrumbs
            items={[
              { label: "Sales", onClick: () => navigate("/sales") },
              { label: "Dealer Invoice Return" },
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

      <Box sx={showSearchPage ? masterSearchAreaSx : { flex: 1, minHeight: 0, overflow: { xs: "auto", xl: "hidden" }, p: 2 }}>
        {showSearchPage ? renderSearchPage() : renderEntryPage()}
        {loading && <Typography sx={{ fontSize: TYPE.small, color: "text.secondary", px: 0.5 }}>Loading master data...</Typography>}
      </Box>
      {approvalRequirement && (
        <ApprovalDialog
          requirement={approvalRequirement}
          onClose={() => setApprovalRequirement(null)}
          onApproved={(token) => {
            setApprovalRequirement(null);
            void handleSave(token);
          }}
        />
      )}
    </Box>
  );
};

export default DealerInvoiceReturn;
