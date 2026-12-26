import { TYPE } from "@/shared/theme/typeScale";
import { useUiScale } from "@/shared/theme/uiScale";
import PageHeader from "@/shared/components/PageHeader";
import React, { useState, useEffect, useMemo, useCallback as _useCallback, useRef } from "react";
import { useNavigate } from "react-router-dom";
import { CheckCircle2, FileText, Image as ImageIcon, Loader2, Monitor, Package, Plus, Printer, Receipt, RotateCcw, Smartphone, Sparkles, Tag, Truck, UploadCloud, X } from "lucide-react";
import {
  Box,
  Stack,
  Typography,
  Card,
  CardContent,
  Button,
  IconButton,
  TextField,
  ToggleButton,
  ToggleButtonGroup,
  ListItemIcon,
  Menu,
  MenuItem,
  Table,
  TableHead,
  TableBody,
  TableRow,
  TableCell,
  Chip,
  Tabs,
  Tab,
  Alert,
  Divider,
  Switch,
  FormControlLabel,
  InputAdornment,
  LinearProgress,
  CircularProgress,
  alpha,
  useMediaQuery,
} from "@mui/material";
import api from "@/shared/api/apiClient";
import AsyncSearchSelect from "@/shared/components/AsyncSearchSelect";
import PhoneUploadDialog from "./components/PhoneUploadDialog";
import InfoHint from "@/shared/components/InfoHint";
import BillPhotos from "@/shared/components/BillPhotos";
import EngineSettingsDialog from "./components/EngineSettingsDialog";
import { MAX_BILL_PHOTOS, beforeGst, compareWithBill, lineAmounts, ratesIncludeGst, repeatedNames, taxIdFor, taxRateOptions, taxesFor, taxLabel, withMargin } from "@/shared/utils/invoiceLines";
import { shrinkPhoto } from "@/shared/utils/shrinkPhoto";
import { ENGINES } from "./utils/engines";
import { SAMPLE_PHOTO, SAMPLE_READING } from "./utils/sampleInvoice";

const MAX_FILE_SIZE = 15 * 1024 * 1024; // 15 MB
const INDIGO = "#6366f1";
const INDIGO_HOVER = "#4f46e5";
const DEFAULT_MARGINS = { selling_percent: 25, mrp_percent: 35 };

const productOption = (p) => ({
  value: String(p.id),
  label: `${p.name}${p.code ? ` (${p.code})` : ""}`,
  selling_price: Number(p.selling_price || 0),
  mrp: Number(p.mrp || 0),
});
const money = (value) => `₹${Number(value || 0).toLocaleString("en-IN", { maximumFractionDigits: 2 })}`;
const today = () => new Date().toISOString().split("T")[0];
// The AI service's keys are for admins only (InvoiceAiController::ensureAdmin).
const isAdmin = () => {
  try { return ["admin", "super_admin"].includes(String(JSON.parse(localStorage.getItem("user") || "null")?.role || "").toLowerCase()); } catch { return false; }
};

export default function PurchaseInvoiceImport() {
  const navigate = useNavigate();
  const fileInputRef = useRef(null);

  // Step 1: Upload state
  const [files, setFiles] = useState([]); // Every photo (or PDF) of one bill, in reading order.
  const [shown, setShown] = useState(0);
  const file = files[Math.min(shown, files.length - 1)] || null;
  const [dragging, setDragging] = useState(false);
  const [extracting, setExtracting] = useState(false);
  const [seconds, setSeconds] = useState(0);
  const [extractStep, setExtractStep] = useState("");
  const [error, setError] = useState("");
  // Upload from phone: a QR code the phone scans to send the invoice here; it is read as soon as it arrives.
  const [phoneOpen, setPhoneOpen] = useState(false);
  const [addPageFrom, setAddPageFrom] = useState(null); // The Add page button, while its "This PC or phone" menu is open.
  const [engine, setEngine] = useState(null); // Which AI service reads the bills; admins only.
  const [engineOpen, setEngineOpen] = useState(false);
  const loadEngine = _useCallback(async () => {
    if (!isAdmin()) return;
    const res = await api.get("/v1/invoice-ai/engine-config").catch(() => null);
    if (res?.data?.gemini) setEngine(res.data);
  }, []);

  // Step 2: Extracted & Reviewed Form State
  const [activeTab, setActiveTab] = useState("invoice");
  const [rawExtraction, setRawExtraction] = useState(null);

  // Supplier & Invoice Header
  const [supplier, setSupplier] = useState({ id: "", name: "", gstin: "", phone: "", address: "" });
  const [supplierList, setSupplierList] = useState([]);
  const [invoice, setInvoice] = useState({
    invoice_no: "",
    supplier_invoice_no: "",
    invoice_date: new Date().toISOString().split("T")[0],
    due_date: "",
    subtotal: 0,
    tax_amount: 0,
    cgst: 0,
    sgst: 0,
    igst: 0,
    round_off: 0,
    discount_amount: 0,
    other_charges: 0,
    grand_total: 0,
    notes: "Auto-inwarded via Invoice AI",
  });

  // Transport Details
  const [transport, setTransport] = useState({
    transport_id: "",
    transport_name: "",
    lr_no: "",
    lr_date: new Date().toISOString().split("T")[0],
    vehicle_no: "",
    eway_bill_no: "",
    packages_count: 1,
    weight_kg: 0,
    freight_charges: 0,
  });
  const [transportList, setTransportList] = useState([]);

  // Products & Line Items
  const [items, setItems] = useState([]);
  const [gstIncluded, setGstIncluded] = useState(false); // The rates on this bill already have GST in them.
  const [categories, setCategories] = useState([]);
  const [taxes, setTaxes] = useState([]);
  // Selling price and MRP for lines without printed prices: purchase rate + these %, remembered per store.
  const [margins, setMargins] = useState(DEFAULT_MARGINS);
  const [onePrice, setOnePrice] = useState("");
  // Existing products offered in each line's picker, with their current prices.
  const [productOptions, setProductOptions] = useState([]);
  // The line table needs ~1000px beside the document preview; below a very wide screen each line is a card.
  const compactLines = useMediaQuery(`(max-width:${1680 * useUiScale() - 0.05}px)`);

  // Barcode Generation Options
  const [generateBarcodes, setGenerateBarcodes] = useState(true);
  const [barcodeCodeType, setBarcodeCodeType] = useState("barcode");

  // Step 3: Execution State
  const [executing, setExecuting] = useState(false);
  const [executionResult, setExecutionResult] = useState(null);

  // Document preview URL
  const previewUrl = useMemo(() => {
    if (!file) return "";
    return URL.createObjectURL(file);
  }, [file]);

  useEffect(() => {
    return () => {
      if (previewUrl) URL.revokeObjectURL(previewUrl);
    };
  }, [previewUrl]);

  // Preload initial lookups (Suppliers, Transports, Categories, Taxes)
  useEffect(() => {
    const loadLookups = async () => {
      try {
        const [supRes, trpRes, catRes, taxRes] = await Promise.allSettled([
          api.get("/suppliers", { params: { limit: 100, active_only: 1 } }),
          api.get("/transports", { params: { limit: 100, active_only: 1 } }),
          api.get("/categories", { params: { limit: 100 } }),
          api.get("/taxes", { params: { limit: 100 } }),
        ]);
        api.get("/v1/invoice-ai/margins").then((res) => {
          if (res.data?.data) setMargins({ ...DEFAULT_MARGINS, ...res.data.data });
        }).catch(() => {});
        loadEngine();

        if (supRes.status === "fulfilled") {
          setSupplierList(supRes.value.data?.data || []);
        }
        if (trpRes.status === "fulfilled") {
          setTransportList(trpRes.value.data?.data || []);
        }
        if (catRes.status === "fulfilled") {
          setCategories(catRes.value.data?.data || []);
        }
        if (taxRes.status === "fulfilled") {
          setTaxes(taxRes.value.data?.data || []);
        }
      } catch (err) {
        console.warn("Could not pre-load some master lookups:", err);
      }
    };
    loadLookups();
  }, [loadEngine]);

  // Adds photos to the bill on the page. After a reading, new photos join it and the bill is read again.
  const handleFileSelect = async (list) => {
    const picked = [...(list || [])];
    if (!picked.length) return;
    setError("");
    if (picked.some((f) => !/\.(pdf|jpe?g|png|webp)$/i.test(f.name || "") && !f.type.startsWith("image/") && f.type !== "application/pdf")) {
      setError("Choose PDF, JPG, PNG or WEBP files.");
      return;
    }
    const ready = await Promise.all(picked.map(shrinkPhoto));
    if (ready.some((f) => f.size > MAX_FILE_SIZE)) {
      setError("A file is larger than 15 MB. Choose a smaller one.");
      return;
    }
    if (files.length + ready.length > MAX_BILL_PHOTOS) {
      setError(`Up to ${MAX_BILL_PHOTOS} photos of one bill can be read together. Remove one first.`);
      return;
    }
    setRawExtraction(null);
    setExecutionResult(null);
    setShown(files.length);
    setFiles([...files, ...ready]);
  };

  const removeFile = (index) => {
    setFiles((prev) => prev.filter((_, i) => i !== index));
    setShown(0);
  };

  // Fills the review with what was read from the bill (or the sample).
  const applyReading = (reading) => {
    const bill = reading.invoice || {};
    const from = bill.supplier || {};
    const same = (a, b) => Boolean(a && b) && a.trim().toLowerCase() === b.trim().toLowerCase();
    const known = supplierList.find((s) => same(s.gstin, from.gstin)) || supplierList.find((s) => same(s.name, from.name));
    setSupplier({
      id: known?.id || "",
      name: from.name || known?.name || "",
      gstin: from.gstin || "",
      phone: from.phone || "",
      address: from.address || "",
    });

    const head = bill.invoice || {};
    const totals = bill.totals || {};
    const tax = bill.tax || {};
    const taxTotal = Number(totals.total_tax ?? (Number(tax.cgst || 0) + Number(tax.sgst || 0) + Number(tax.igst || 0)));
    const read = {
      invoice_no: head.number || "",
      supplier_invoice_no: head.number || "",
      invoice_date: head.date || today(),
      due_date: head.due_date || "",
      subtotal: Number(totals.subtotal || 0),
      tax_amount: taxTotal,
      cgst: Number(tax.cgst || 0),
      sgst: Number(tax.sgst || 0),
      igst: Number(tax.igst || 0),
      round_off: Number(tax.round_off || 0),
      discount_amount: Number(totals.total_discount || 0),
      other_charges: Number(totals.other_charges || 0),
      grand_total: Number(totals.grand_total || Number(totals.subtotal || 0) + taxTotal + Number(tax.round_off || 0)),
      notes: "Auto-inwarded via Invoice AI Extraction",
    };
    setInvoice(read);

    const via = bill.transport || {};
    setTransport({
      transport_id: transportList.find((t) => same(t.name, via.name))?.id || "",
      transport_name: via.name || "",
      lr_no: via.lr_no || "",
      lr_date: via.lr_date || head.date || today(),
      vehicle_no: via.vehicle_no || "",
      eway_bill_no: via.eway_bill_no || "",
      packages_count: via.packages_count || 1,
      weight_kg: via.weight_kg || 0,
      freight_charges: via.freight_charges || 0,
    });

    // The server takes GST out of rates that include it; here the rates stay as printed on the bill.
    const rows = (Array.isArray(bill.items) ? bill.items : []).map((item) => (item.rate_with_gst == null ? item
      : { ...item, rate: item.rate_with_gst, discount: item.discount_with_gst }));
    const included = rows.some((item) => item.rate_with_gst != null) || ratesIncludeGst(rows, read, taxes);
    setGstIncluded(included);
    const lines = rows.map((item, idx) => newLine(item, `line-${idx}`, included));
    const matched = lines.filter((line) => line.product_id);
    setProductOptions(matched.map((line) => line.matched).filter((p, i, all) => all.findIndex((o) => o.id === p.id) === i).map(productOption));
    setItems(lines);
    setRawExtraction(reading);
  };

  // A review line from a line of the bill, or an empty one. The server has already matched it to the store's product.
  const newLine = (item, id, included = gstIncluded) => {
    const product = item.product || null;
    const sizes = product?.sizes || [];
    const line = { quantity: Number(item.quantity ?? 1), rate: Number(item.rate || 0), tax_percent: Number(item.tax_percent ?? 0), discount: Number(item.discount || 0), gst_included: included };
    const cost = beforeGst(line).rate;
    // Prices printed on the invoice win; otherwise the store's margins.
    const printed = Number(item.selling_price || 0) > 0 || Number(item.mrp || 0) > 0;
    const selling = Number(item.selling_price || 0) || withMargin(cost, margins.selling_percent);
    const mrp = Number(item.mrp || 0) || withMargin(cost, margins.mrp_percent);
    return {
      id,
      sr_no: item.sr_no ?? null,
      check: item.check || null,
      description: String(item.description || "").trim(),
      hsn: item.hsn || "",
      unit: item.unit || "Pcs",
      ...line,
      ...lineAmounts(line),
      selling_price: selling,
      mrp,
      price_source: printed ? "invoice" : "margin",
      matched: product,
      current_selling: product ? Number(product.selling_price || 0) : null,
      current_mrp: product ? Number(product.mrp || 0) : null,
      product_id: product ? String(product.id) : "",
      variant_options: sizes,
      variant_id: sizes.length === 1 ? String(sizes[0].id) : "",
      is_new_product: !product,
      new_product_data: {
        name: String(item.description || "").trim(),
        code: "",
        sku: "",
        category_id: categories[0]?.id || "",
        brand_id: "",
        tax_id: taxIdFor(line.tax_percent, taxes),
        unit: item.unit || "Pcs",
        hsn_code: item.hsn || "",
      },
    };
  };

  // Reads the bill. With photos given (Upload from phone) those are read at once; otherwise the ones on the page.
  const handleExtract = async (chosen) => {
    const pages = Array.isArray(chosen) ? chosen : files;
    if (!pages.length || extracting) return;
    const startedAt = Date.now();
    const what = pages.length === 1 ? (pages[0].type === "application/pdf" ? "the PDF" : "the photo") : `${pages.length} pages`;
    setExtracting(true);
    setSeconds(0);
    setExtractStep(`Sending ${what}...`);
    setError("");
    setRawExtraction(null);
    setExecutionResult(null);
    const timer = setInterval(() => setSeconds(Math.round((Date.now() - startedAt) / 1000)), 1000);
    try {
      const form = new FormData();
      pages.forEach((page) => form.append("files[]", page));
      const response = await api.post("/v1/invoice-ai/extract", form, {
        headers: { "Content-Type": "multipart/form-data" },
        timeout: 180000,
        onUploadProgress: ({ loaded, total }) => { if (loaded >= total) setExtractStep(`Reading ${what}. A long bill can take a minute or two.`); },
      });
      if (!response.data?.success) throw new Error(response.data?.message || "The bill could not be read.");
      applyReading(response.data);
    } catch (err) {
      const timedOut = err.code === "ECONNABORTED";
      setError(timedOut ? "Reading took too long. Try again, or read fewer photos at once." : err.response?.data?.message || err.message || "The bill could not be read.");
    } finally {
      clearInterval(timer);
      setExtracting(false);
    }
  };

  const handlePhoneFiles = (picked) => {
    setPhoneOpen(false);
    // Add page: they join the bill already here, as pages chosen on this PC do.
    if (files.length) {
      handleFileSelect(picked);
      return;
    }
    setShown(0);
    setFiles(picked);
    handleExtract(picked);
  };

  // Selling price and MRP from the margins, on the purchase rate before GST.
  const marginPrices = (line) => {
    const cost = beforeGst(line).rate;
    return { selling_price: withMargin(cost, margins.selling_percent), mrp: withMargin(cost, margins.mrp_percent) };
  };

  // Rates on this bill: before GST, or with GST in them. Prices typed by hand or printed on the bill stay.
  const changeGstIncluded = (included) => {
    setGstIncluded(included);
    setItems((prev) => prev.map((it) => {
      const line = { ...it, gst_included: included };
      return { ...line, ...lineAmounts(line), ...(it.price_source === "margin" ? marginPrices(line) : {}) };
    }));
  };

  // Line items updater
  const updateItem = (index, field, value) => {
    setItems((prev) => {
      const copy = [...prev];
      const target = { ...copy[index], [field]: value };

      if (["rate", "quantity", "tax_percent", "discount"].includes(field)) {
        Object.assign(target, lineAmounts(target), { check: null });
        if (field === "tax_percent") target.new_product_data = { ...target.new_product_data, tax_id: taxIdFor(value, taxes) };
        if ((field === "rate" || (field === "tax_percent" && target.gst_included)) && target.price_source === "margin") {
          Object.assign(target, marginPrices(target));
        }
      }
      if (field === "selling_price" || field === "mrp") {
        target.price_source = "manual";
      }

      copy[index] = target;
      return copy;
    });
  };

  // A row the AI missed is added by hand; one that is not an item is removed.
  const addLine = () => setItems((prev) => [...prev, newLine({}, `added-${Date.now()}`)]);
  const removeLine = (id) => setItems((prev) => prev.filter((it) => it.id !== id));

  // Every line's selling price and MRP from its purchase rate and the margins.
  const applyMarginsToAll = () => {
    setItems((prev) => prev.map((it) => ({
      ...it,
      ...marginPrices(it),
      price_source: "margin",
    })));
  };

  // One selling price on every line, whatever its purchase rate. An MRP below it is raised to it.
  const applyOnePriceToAll = () => {
    const price = Math.round(Number(onePrice) * 100) / 100;
    if (!(price > 0)) return;
    setItems((prev) => prev.map((it) => ({ ...it, selling_price: price, mrp: Math.max(Number(it.mrp || 0), price), price_source: "manual" })));
  };
  const belowRate = items.filter((it) => Number(it.selling_price) > 0 && Number(it.selling_price) < beforeGst(it).rate).length;

  const searchProducts = _useCallback(async (query) => {
    try {
      const res = await api.get("/products", { params: { search: query, dropdown: true, limit: 20, active_only: 1 } });
      const found = (res.data?.data || []).map(productOption);
      setProductOptions((prev) => [...prev, ...found.filter((o) => !prev.some((p) => p.value === o.value))]);
      return found;
    } catch {
      return [];
    }
  }, []);

  // Stock is kept per size: an existing product's sizes, for the line's Size picker (one size is picked for you).
  const loadSizes = async (lineId, productId) => {
    if (!productId) return;
    const sizes = await api.get(`/v1/invoice-ai/product-variants/${productId}`).then((res) => res.data?.data || [], () => []);
    setItems((prev) => prev.map((it) => (it.id === lineId && String(it.product_id) === String(productId)
      ? { ...it, variant_options: sizes, variant_id: sizes.length === 1 ? String(sizes[0].id) : "" }
      : it)));
  };

  const selectProduct = (index, productId) => {
    const option = productOptions.find((o) => o.value === String(productId));
    setItems((prev) => {
      const copy = [...prev];
      copy[index] = {
        ...copy[index],
        product_id: String(productId || ""),
        current_selling: option ? option.selling_price : null,
        current_mrp: option ? option.mrp : null,
        variant_options: [],
        variant_id: "",
      };
      return copy;
    });
    loadSizes(items[index]?.id, productId);
  };

  // Toggle New Product vs Existing Product for a line item
  const toggleNewProduct = (index, isNew) => {
    setItems((prev) => {
      const copy = [...prev];
      copy[index] = {
        ...copy[index],
        is_new_product: isNew,
        product_id: isNew ? "" : copy[index].product_id,
      };
      return copy;
    });
  };

  // Update nested new_product_data
  const updateNewProductField = (index, field, value) => {
    setItems((prev) => {
      const copy = [...prev];
      copy[index] = {
        ...copy[index],
        new_product_data: {
          ...copy[index].new_product_data,
          [field]: value,
        },
      };
      return copy;
    });
  };

  // Recalculate invoice totals based on item rows
  const recalculateTotalsFromItems = () => {
    const { net: sub, tax } = compareWithBill(items, invoice);
    const round = Number(invoice.round_off || 0);
    setInvoice((prev) => ({
      ...prev,
      subtotal: Number(sub.toFixed(2)),
      tax_amount: Number(tax.toFixed(2)),
      grand_total: Number((sub - Number(prev.discount_amount || 0) + tax + Number(prev.other_charges || 0) + round).toFixed(2)),
    }));
  };

  // GST inside the rates that the bill does not print: its split comes from the lines, and the bill total stays.
  const comparison = compareWithBill(items, invoice);
  const gstFromLines = gstIncluded && comparison.tax > 0 && !(Number(invoice.cgst) || Number(invoice.sgst) || Number(invoice.igst));
  const billHead = gstFromLines ? { subtotal: comparison.net, tax_amount: comparison.tax } : invoice;

  // Execute complete Purchase Inwarding Flow
  const handleExecutePurchaseFlow = async () => {
    setError("");

    if (!supplier.name && !supplier.id) {
      setError("Please specify or select a supplier.");
      setActiveTab("invoice");
      return;
    }
    if (!items.length) {
      setError("At least one invoice line item is required.");
      setActiveTab("items");
      return;
    }

    const unnamed = items.findIndex((it) => !String(it.description || it.new_product_data?.name || "").trim());
    if (unnamed >= 0) {
      setError(`Line ${unnamed + 1} has no description. Enter it, or remove the line.`);
      setActiveTab("items");
      return;
    }

    // Verify all items have either a product_id or is_new_product
    const unresolvedIndex = items.findIndex((it) => !it.is_new_product && !it.product_id);
    if (unresolvedIndex >= 0) {
      setError(
        `Line ${unresolvedIndex + 1} ("${items[unresolvedIndex].description}") has no product assigned. Choose an existing product or mark as New Product.`
      );
      setActiveTab("items");
      return;
    }

    const sizeMissing = items.findIndex((it) => !it.is_new_product && it.variant_options?.length > 0 && !it.variant_id);
    if (sizeMissing >= 0) {
      setError(`Line ${sizeMissing + 1} ("${items[sizeMissing].description}"): choose its size - this product keeps stock per size.`);
      setActiveTab("items");
      return;
    }

    setExecuting(true);
    try {
      const payload = {
        supplier: {
          id: supplier.id || undefined,
          name: supplier.name,
          gstin: supplier.gstin,
          phone: supplier.phone,
          address: supplier.address,
        },
        invoice: {
          invoice_no: invoice.invoice_no,
          supplier_invoice_no: invoice.supplier_invoice_no || invoice.invoice_no,
          invoice_date: invoice.invoice_date,
          due_date: invoice.due_date || undefined,
          subtotal: Number(billHead.subtotal),
          tax_amount: Number(billHead.tax_amount),
          cgst: Number(invoice.cgst),
          sgst: Number(invoice.sgst),
          igst: Number(invoice.igst),
          round_off: Number(invoice.round_off),
          discount_amount: Number(invoice.discount_amount || 0),
          other_charges: Number(invoice.other_charges || 0),
          grand_total: Number(invoice.grand_total),
          notes: invoice.notes,
        },
        transport: {
          transport_id: transport.transport_id || undefined,
          transport_name: transport.transport_name,
          lr_no: transport.lr_no,
          lr_date: transport.lr_date,
          vehicle_no: transport.vehicle_no,
          eway_bill_no: transport.eway_bill_no,
          packages_count: Number(transport.packages_count || 1),
          weight_kg: Number(transport.weight_kg || 0),
          freight_charges: Number(transport.freight_charges || 0),
        },
        items: items.map((it) => ({
          description: it.description,
          product_id: it.is_new_product ? undefined : Number(it.product_id),
          variant_id: !it.is_new_product && it.variant_id ? Number(it.variant_id) : undefined,
          is_new_product: Boolean(it.is_new_product),
          new_product_data: it.is_new_product
            ? {
                name: it.new_product_data?.name || it.description,
                code: it.new_product_data?.code || undefined,
                sku: it.new_product_data?.sku || undefined,
                category_id: it.new_product_data?.category_id || undefined,
                brand_id: it.new_product_data?.brand_id || undefined,
                tax_id: it.new_product_data?.tax_id || undefined,
                unit: it.new_product_data?.unit || it.unit || "Pcs",
                hsn_code: it.new_product_data?.hsn_code || it.hsn || undefined,
                cost_price: beforeGst(it).rate,
                selling_price: Number(it.selling_price || marginPrices(it).selling_price),
                mrp: Number(it.mrp || marginPrices(it).mrp),
              }
            : undefined,
          quantity: Number(it.quantity),
          rate: beforeGst(it).rate,
          unit: it.unit || "Pcs",
          hsn: it.hsn,
          tax_percent: Number(it.tax_percent || 0),
          tax_amount: Number(it.tax_amount || 0),
          discount: beforeGst(it).discount,
          amount: Number(it.amount),
          selling_price: Number(it.selling_price),
          mrp: Number(it.mrp),
        })),
        generate_barcodes: Boolean(generateBarcodes),
        code_type: barcodeCodeType,
        margins: { selling_percent: Number(margins.selling_percent || 0), mrp_percent: Number(margins.mrp_percent || 0) },
      };

      const response = await api.post("/v1/invoice-ai/process-flow", payload);
      if (!response.data?.success) {
        throw new Error(response.data?.message || "Purchase flow execution failed.");
      }

      setExecutionResult(response.data.data);
    } catch (err) {
      console.error("Execution error:", err);
      setError(err.response?.data?.message || err.message || "Failed to create purchase entry flow.");
    } finally {
      setExecuting(false);
    }
  };

  const handleLoadSample = async () => {
    setError("");
    setExecutionResult(null);
    try {
      const response = await fetch(SAMPLE_PHOTO);
      if (response.ok) setFiles([new File([await response.blob()], "sample_invoice.jpg", { type: "image/jpeg" })]);
    } catch {
      // The sample's figures are filled in without its picture.
    }
    applyReading(SAMPLE_READING);
  };

  const handleReset = () => {
    setFiles([]);
    setShown(0);
    setRawExtraction(null);
    setExecutionResult(null);
    setError("");
    setSupplier({ id: "", name: "", gstin: "", phone: "", address: "" });
    setInvoice({
      invoice_no: "",
      supplier_invoice_no: "",
      invoice_date: new Date().toISOString().split("T")[0],
      due_date: "",
      subtotal: 0,
      tax_amount: 0,
      cgst: 0,
      sgst: 0,
      igst: 0,
      round_off: 0,
      discount_amount: 0,
      other_charges: 0,
      grand_total: 0,
      notes: "Auto-inwarded via Invoice AI",
    });
    setTransport({
      transport_id: "",
      transport_name: "",
      lr_no: "",
      lr_date: new Date().toISOString().split("T")[0],
      vehicle_no: "",
      eway_bill_no: "",
      packages_count: 1,
      weight_kg: 0,
      freight_charges: 0,
    });
    setItems([]);
    setGstIncluded(false);
    setProductOptions([]);
  };

  const fieldSx = { "& .MuiInputBase-input": { fontSize: TYPE.small, py: 0.6 } };

  const renderDescription = (item, index) => (
    <>
      <TextField
        size="small"
        fullWidth
        value={item.description}
        onChange={(e) => updateItem(index, "description", e.target.value)}
        slotProps={{ htmlInput: { "aria-label": `Line ${index + 1} description` } }}
        sx={fieldSx}
      />
      <Typography variant="caption" sx={{ color: "text.secondary", fontSize: TYPE.small, display: "block" }}>
        {[item.sr_no && item.sr_no !== index + 1 && `No. ${item.sr_no} on the bill`, item.hsn && `HSN: ${item.hsn}`, item.discount > 0 && `Discount ${money(item.discount)}`].filter(Boolean).join(" · ")}
      </Typography>
      {item.check && <Typography variant="caption" sx={{ color: "warning.dark", fontSize: TYPE.small, display: "block", lineHeight: 1.35 }}>Check: {item.check}</Typography>}
    </>
  );
  const renderRemove = (item, index) => (
    <IconButton size="small" onClick={() => removeLine(item.id)} aria-label={`Remove line ${index + 1}`}><X size={14} /></IconButton>
  );
  const lineSx = (item) => (item.check ? { bgcolor: (t) => alpha(t.palette.warning.main, 0.08) } : {});

  const NUMBER_LABELS = { quantity: "Qty", rate: "Rate", selling_price: "Selling price", mrp: "MRP" };
  const renderNumber = (item, index, field, label) => (
    <TextField
      type="number"
      size="small"
      fullWidth
      label={label}
      value={item[field]}
      onChange={(e) => updateItem(index, field, e.target.value)}
      slotProps={{ htmlInput: { min: 0, "aria-label": `Line ${index + 1} ${NUMBER_LABELS[field]}` } }}
      sx={fieldSx}
    />
  );

  // The purchase tax rates of Master > Tax. A rate read from the bill that is not there stays, marked, so it is never changed unseen.
  const taxRates = taxRateOptions(taxes);
  const salesTaxes = taxesFor(taxes, "sales");
  const renderTax = (item, index, label) => {
    const rate = Number(item.tax_percent || 0);
    const known = taxRates.some((option) => option.rate === rate);
    return (
      <TextField
        select
        size="small"
        fullWidth
        label={label}
        value={rate}
        error={!known}
        helperText={known ? undefined : "Not in Master > Tax"}
        onChange={(e) => updateItem(index, "tax_percent", Number(e.target.value))}
        slotProps={{ select: { renderValue: (value) => `${value}%`, SelectDisplayProps: { "aria-label": `Line ${index + 1} Purchase Tax` } } }}
        sx={fieldSx}
      >
        {(known ? taxRates : [...taxRates, { rate, name: "Not in Master > Tax" }]).map((option) => (
          <MenuItem key={option.rate} value={option.rate}>{option.rate}%{option.name ? ` (${option.name})` : ""}</MenuItem>
        ))}
      </TextField>
    );
  };

  const renderProduct = (item, index) => {
    const priceChanges = !item.is_new_product && item.product_id && item.current_selling !== null
      && (Math.abs(Number(item.selling_price || 0) - Number(item.current_selling || 0)) >= 0.01
        || Math.abs(Number(item.mrp || 0) - Number(item.current_mrp || 0)) >= 0.01);
    return (
      <Stack spacing={1}>
        <Stack direction="row" spacing={1} sx={{ alignItems: "center", flexWrap: "wrap", rowGap: 0.5 }}>
          <Chip
            size="small"
            label={item.is_new_product ? "New Product" : "Existing"}
            color={item.is_new_product ? "warning" : "success"}
            variant={item.is_new_product ? "filled" : "outlined"}
            sx={{ fontSize: TYPE.small, height: 20 }}
          />
          <FormControlLabel
            control={<Switch size="small" checked={item.is_new_product} onChange={(e) => toggleNewProduct(index, e.target.checked)} />}
            label={<Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>Create as New</Typography>}
            sx={{ m: 0 }}
          />
        </Stack>

        {!item.is_new_product ? (
          <>
            <AsyncSearchSelect
              name={`line-${index}-product`}
              value={item.product_id || ""}
              onChange={(e) => selectProduct(index, e.target.value)}
              options={productOptions}
              onAsyncSearch={searchProducts}
              placeholder="Search existing product"
              searchPlaceholder="Name, code or barcode"
            />
            {item.variant_options?.length > 0 && (
              <TextField
                select
                label="Size"
                size="small"
                required
                value={item.variant_id || ""}
                onChange={(e) => updateItem(index, "variant_id", e.target.value)}
                error={!item.variant_id}
                helperText={!item.variant_id ? "Stock is kept per size" : undefined}
                slotProps={{ htmlInput: { "aria-label": `Line ${index + 1} size` } }}
                sx={fieldSx}
              >
                {item.variant_options.map((v) => (
                  <MenuItem key={v.id} value={String(v.id)}>{v.label}</MenuItem>
                ))}
              </TextField>
            )}
            {priceChanges && (
              <Typography variant="caption" sx={{ color: "warning.dark", lineHeight: 1.35 }}>
                Now {money(item.current_selling)} / MRP {money(item.current_mrp)} → will be {money(item.selling_price)} / MRP {money(item.mrp)}
              </Typography>
            )}
          </>
        ) : (
          <Box sx={{ p: 1.25, bgcolor: (t) => alpha(t.palette.warning.main, 0.08), borderRadius: "6px", border: "1px dashed", borderColor: "warning.main" }}>
            <Stack spacing={1}>
              <TextField
                label="New Product Name"
                size="small"
                value={item.new_product_data?.name || ""}
                onChange={(e) => updateNewProductField(index, "name", e.target.value)}
                sx={fieldSx}
              />
              <TextField
                select
                label="Category"
                size="small"
                value={item.new_product_data?.category_id || ""}
                onChange={(e) => updateNewProductField(index, "category_id", e.target.value)}
                sx={fieldSx}
              >
                <MenuItem value="">No category</MenuItem>
                {categories.map((c) => (
                  <MenuItem key={c.id} value={c.id}>{c.name}</MenuItem>
                ))}
              </TextField>
              {salesTaxes.length > 0 && (
                <TextField
                  select
                  label="Sales Tax"
                  size="small"
                  value={item.new_product_data?.tax_id || ""}
                  onChange={(e) => updateNewProductField(index, "tax_id", e.target.value)}
                  sx={fieldSx}
                >
                  {salesTaxes.map((t) => (
                    <MenuItem key={t.id} value={t.id}>{taxLabel(t)}</MenuItem>
                  ))}
                </TextField>
              )}
            </Stack>
          </Box>
        )}
      </Stack>
    );
  };

  const isImage = Boolean(file?.type?.startsWith("image/"));
  const hasExtracted = Boolean(rawExtraction);
  const wrongLines = items.filter((it) => it.check).length;
  // Kept up to date while the lines are corrected: these two are counted here, not taken from the reading.
  const notices = hasExtracted ? [
    ...(wrongLines ? [`${wrongLines === 1 ? "1 line does" : `${wrongLines} lines do`} not add up. ${wrongLines === 1 ? "It is" : "They are"} marked under Line Items: check against the bill.`] : []),
    ...(items.length && !comparison.matches ? [`The lines come to ${money(comparison.total)}, but the bill total is ${money(invoice.grand_total)}. Check the lines before you save.`] : []),
    ...(rawExtraction.warnings || []).filter((w) => !["rows", "total", "gst_included"].includes(w.code)).map((w) => w.message),
    ...repeatedNames(items).map(({ name, rates }) => `${name} is on the bill at ${rates.map(money).join(" and ")}. It is one product, sold at the first line's price. If they are different, give one another description or product.`),
  ] : [];

  return (
    <Box
      component="section"
      sx={{
        minHeight: "100%",
        bgcolor: "background.default",
        p: { xs: 1.5, sm: 2, md: 3 },
        pb: { xs: 5, md: 6 },
      }}
    >
      {/* Top Navigation Bar */}
      <PageHeader
        onBack={() => navigate("/warehouse")}
        backLabel="Back to Warehouse"
        title={<>
          <Box sx={{ minWidth: 0 }}>
            <Stack direction="row" spacing={1} sx={{ alignItems: "center" }}>
              <Sparkles size={18} style={{ color: INDIGO, flexShrink: 0 }} />
              <Typography
                component="span"
                sx={{
  color: "text.primary",
  lineHeight: 1.25
}}
              >
                AI Purchase Invoice Inwarding
              </Typography>
            </Stack>
            <Typography component="span"
              sx={{
  display: "block",
  mt: 0.25,
  color: "text.secondary",
  overflow: "hidden",
  textOverflow: "ellipsis",
  whiteSpace: "normal"
}}
            >
              Extract invoice → Manual review & product check → Automated Transport, Invoice & Inventory Entry → Barcode Generation
            </Typography>
          </Box>
        </>}
        actions={<>
          <Stack
          direction="row"
          spacing={1}
          sx={{
            alignItems: "center",
            alignSelf: { xs: "flex-end", sm: "center" },
            flexShrink: 0,
          }}
        >
          {hasExtracted && (
            <Button
              onClick={handleReset}
              variant="outlined"
              color="inherit"
              size="small"
              startIcon={<RotateCcw size={14} />}
              sx={{ borderRadius: "8px", textTransform: "none", fontSize: { xs: 11, sm: 12 } }}
            >
              Start Over
            </Button>
          )}
          {hasExtracted && (
            <Chip
              icon={<CheckCircle2 size={14} />}
              label="Extracted & Ready for Review"
              color="success"
              variant="outlined"
              size="small"
              sx={{ fontWeight: 600, fontSize: { xs: 10.5, sm: 11 } }}
            />
          )}
          {engine && (
            <Button size="small" variant="outlined" color={engine.active_engine ? "inherit" : "warning"} startIcon={<Sparkles size={14} />} onClick={() => setEngineOpen(true)}
              sx={{ borderRadius: "8px", textTransform: "none", fontSize: { xs: 11, sm: 12 } }}>
              AI service: {ENGINES.find((e) => e.id === engine.active_engine)?.name || "not set up"}
            </Button>
          )}
        </Stack>
        </>}
      />

      <PhoneUploadDialog open={phoneOpen} onClose={() => setPhoneOpen(false)} onFiles={handlePhoneFiles} />
      {engineOpen && <EngineSettingsDialog config={engine} onClose={() => setEngineOpen(false)} onSaved={loadEngine} />}

      {/* Error Banner */}
      {error && (
        <Alert severity="error" onClose={() => setError("")} sx={{ mb: 2.5, borderRadius: "8px" }}>
          {error}
        </Alert>
      )}

      {/* SUCCESS SCREEN (Phase 4: Complete Inwarding Hub) */}
      {executionResult && (
        <Card variant="outlined" sx={{ mb: 3, borderRadius: "12px", borderColor: "success.main", boxShadow: 2, overflow: "hidden" }}>
          <Box sx={{ bgcolor: (theme) => alpha(theme.palette.success.main, 0.1), p: { xs: 2, sm: 3 }, borderBottom: "1px solid", borderColor: "divider" }}>
            <Stack direction="row" spacing={2} sx={{ alignItems: "center" }}>
              <CheckCircle2 size={32} style={{ color: "#10b981", flexShrink: 0 }} />
              <Box>
                <Typography variant="h6" sx={{ fontWeight: 700, color: "success.dark", fontSize: { xs: 15, sm: 18 } }}>
                  Purchase saved
                </Typography>
                <Typography variant="body2" sx={{ color: "text.secondary", mt: 0.5, fontSize: { xs: 12, sm: 13 } }}>
                  The transport entry, purchase invoice, products and stock are entered.
                </Typography>
              </Box>
            </Stack>
          </Box>

          <CardContent sx={{ p: { xs: 2, sm: 3 } }}>
            <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", sm: "repeat(2, 1fr)", md: "repeat(4, 1fr)" }, gap: 2, mb: 3 }}>
              <Box sx={{ p: 2, borderRadius: "8px", border: "1px solid", borderColor: "divider", bgcolor: "action.hover" }}>
                <Stack direction="row" spacing={1} sx={{ alignItems: "center", mb: 0.5 }}>
                  <Truck size={16} style={{ color: INDIGO }} />
                  <Typography variant="caption" sx={{ fontWeight: 600, textTransform: "uppercase", color: "text.secondary" }}>
                    Transport Entry
                  </Typography>
                </Stack>
                <Typography variant="subtitle1" sx={{ fontWeight: 700 }}>
                  LR #{executionResult.transport_entry?.lr_no || "—"}
                </Typography>
                <Typography variant="caption" sx={{ color: "text.secondary" }}>
                  ID: {executionResult.transport_entry?.id} · {executionResult.transport_entry?.packages_count} Pkgs
                </Typography>
              </Box>

              <Box sx={{ p: 2, borderRadius: "8px", border: "1px solid", borderColor: "divider", bgcolor: "action.hover" }}>
                <Stack direction="row" spacing={1} sx={{ alignItems: "center", mb: 0.5 }}>
                  <Receipt size={16} style={{ color: "#10b981" }} />
                  <Typography variant="caption" sx={{ fontWeight: 600, textTransform: "uppercase", color: "text.secondary" }}>
                    Purchase Invoice
                  </Typography>
                </Stack>
                <Typography variant="subtitle1" sx={{ fontWeight: 700 }}>
                  {executionResult.purchase_invoice?.invoice_no || "—"}
                </Typography>
                <Typography variant="caption" sx={{ color: "text.secondary" }}>
                  Total: ₹{Number(executionResult.purchase_invoice?.grand_total || 0).toLocaleString("en-IN")}
                </Typography>
              </Box>

              <Box sx={{ p: 2, borderRadius: "8px", border: "1px solid", borderColor: "divider", bgcolor: "action.hover" }}>
                <Stack direction="row" spacing={1} sx={{ alignItems: "center", mb: 0.5 }}>
                  <Package size={16} style={{ color: "#f59e0b" }} />
                  <Typography variant="caption" sx={{ fontWeight: 600, textTransform: "uppercase", color: "text.secondary" }}>
                    Inventory Entry
                  </Typography>
                </Stack>
                <Typography variant="subtitle1" sx={{ fontWeight: 700 }}>
                  {executionResult.inventory_entry?.entry_no || "—"}
                  {executionResult.inventory_entries_count > 1 ? ` and ${executionResult.inventory_entries_count - 1} more (one for each product)` : ""}
                </Typography>
                <Typography variant="caption" sx={{ color: "text.secondary" }}>
                  {executionResult.total_items_processed} Items Processed
                </Typography>
              </Box>

              <Box sx={{ p: 2, borderRadius: "8px", border: "1px solid", borderColor: "divider", bgcolor: "action.hover" }}>
                <Stack direction="row" spacing={1} sx={{ alignItems: "center", mb: 0.5 }}>
                  <Tag size={16} style={{ color: "#8b5cf6" }} />
                  <Typography variant="caption" sx={{ fontWeight: 600, textTransform: "uppercase", color: "text.secondary" }}>
                    Barcodes Ready
                  </Typography>
                </Stack>
                <Typography variant="subtitle1" sx={{ fontWeight: 700 }}>
                  {executionResult.barcodes_count} Barcodes
                </Typography>
                <Typography variant="caption" sx={{ color: "text.secondary" }}>
                  Labels generated
                </Typography>
              </Box>
            </Box>

            {executionResult.prices_updated?.length > 0 && (
              <Alert severity="info" sx={{ mb: 2.5, borderRadius: "8px" }}>
                Selling price / MRP updated for {executionResult.prices_updated.length} existing product
                {executionResult.prices_updated.length === 1 ? "" : "s"}:{" "}
                {executionResult.prices_updated.map((p) => `${p.name}${p.selling_price ? ` ${money(p.selling_price)}` : ""}${p.mrp ? ` (MRP ${money(p.mrp)})` : ""}`).join(", ")}
              </Alert>
            )}

            {/* Quick Action Navigation Buttons */}
            <Stack direction={{ xs: "column", sm: "row" }} spacing={1.5}>
              <Button
                variant="contained"
                onClick={() =>
                  // Barcode Search lists this entry's stickers and prints them (as barcode or QR).
                  navigate(`/warehouse/barcode/search?transport_entry_id=${executionResult.transport_entry?.id || ""}`
                    + `&label=${encodeURIComponent(`LR ${executionResult.transport_entry?.lr_no || ""}`)}`)
                }
                startIcon={<Printer size={16} />}
                sx={{
                  bgcolor: INDIGO,
                  "&:hover": { bgcolor: INDIGO_HOVER },
                  borderRadius: "8px",
                  fontWeight: 600,
                  textTransform: "none",
                  width: { xs: "100%", sm: "auto" },
                }}
              >
                Print Barcode Labels Now
              </Button>

              <Button
                variant="outlined"
                onClick={() =>
                  navigate(`/warehouse/invoice?invoice_id=${executionResult.purchase_invoice?.id || ""}`)
                }
                startIcon={<Receipt size={16} />}
                sx={{ borderRadius: "8px", textTransform: "none", fontWeight: 500, width: { xs: "100%", sm: "auto" } }}
              >
                View Purchase Invoice
              </Button>

              <Button
                variant="outlined"
                onClick={() =>
                  navigate(`/warehouse/inventory-entry?edit=${executionResult.inventory_entry?.id || ""}`)
                }
                startIcon={<Package size={16} />}
                sx={{ borderRadius: "8px", textTransform: "none", fontWeight: 500, width: { xs: "100%", sm: "auto" } }}
              >
                View Inventory Entry
              </Button>

              <Button
                variant="outlined"
                color="inherit"
                onClick={handleReset}
                startIcon={<UploadCloud size={16} />}
                sx={{ borderRadius: "8px", textTransform: "none", width: { xs: "100%", sm: "auto" } }}
              >
                Inward Another Invoice
              </Button>
            </Stack>
          </CardContent>
        </Card>
      )}

      {/* MAIN WORKSPACE */}
      {!executionResult && (
        <Box
          sx={{
            display: "grid",
            gridTemplateColumns: {
              xs: "1fr",
              // Side by side only where the review panel keeps a usable width (custom breakpoints: lg 1024, xl 1280).
              lg: hasExtracted ? "320px minmax(0, 1fr)" : "1fr",
              xl: hasExtracted ? "380px minmax(0, 1fr)" : "1fr",
            },
            gap: { xs: 2, md: 2.5 },
            alignItems: "start",
          }}
        >
          {/* LEFT PANEL: UPLOAD & DOCUMENT PREVIEW (below the review on narrower screens, once extracted) */}
          <Card variant="outlined" sx={{ borderRadius: "12px", overflow: "hidden", order: { xs: hasExtracted ? 2 : 1, lg: 1 } }}>
            <Box sx={{ borderBottom: 1, borderColor: "divider", px: 2.5, py: 1.75, display: "flex", alignItems: "center", justifyContent: "space-between" }}>
              <Stack direction="row" spacing={1} sx={{ alignItems: "center" }}>
                <FileText size={16} style={{ color: INDIGO }} />
                <Typography sx={{ fontWeight: 600, fontSize: 13.5 }}>Invoice Document</Typography>
              </Stack>
            </Box>

            <CardContent sx={{ p: { xs: 2, sm: 2.5 } }}>
              <input
                ref={fileInputRef}
                id="invoice-upload-input"
                type="file"
                accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/*"
                multiple
                onChange={(e) => {
                  handleFileSelect(e.target.files);
                  e.target.value = "";
                }}
                style={{ display: "none" }}
              />

              {!file && !hasExtracted ? (
                <Box>
                  <Box
                    role="button"
                    tabIndex={0}
                    onClick={() => fileInputRef.current?.click()}
                    onKeyDown={(e) => {
                      if (e.key === "Enter" || e.key === " ") {
                        e.preventDefault();
                        fileInputRef.current?.click();
                      }
                    }}
                    onDragOver={(e) => {
                      e.preventDefault();
                      setDragging(true);
                    }}
                    onDragLeave={() => setDragging(false)}
                    onDrop={(e) => {
                      e.preventDefault();
                      setDragging(false);
                      handleFileSelect(e.dataTransfer.files);
                    }}
                    sx={{
                      display: "flex",
                      minHeight: { xs: 200, sm: 260 },
                      cursor: "pointer",
                      flexDirection: "column",
                      alignItems: "center",
                      justifyContent: "center",
                      borderRadius: "10px",
                      border: "2px dashed",
                      borderColor: dragging ? INDIGO : "divider",
                      bgcolor: dragging ? alpha(INDIGO, 0.08) : "action.hover",
                      transition: "all 0.15s",
                      p: { xs: 2, sm: 3 },
                      textAlign: "center",
                      outline: "none",
                      "&:hover": { borderColor: INDIGO, bgcolor: alpha(INDIGO, 0.04) },
                    }}
                  >
                    <Box
                      sx={{
                        display: "flex",
                        height: { xs: 48, sm: 56 },
                        width: { xs: 48, sm: 56 },
                        alignItems: "center",
                        justifyContent: "center",
                        borderRadius: "12px",
                        bgcolor: (_theme) => alpha(INDIGO, 0.1),
                        mb: 2,
                      }}
                    >
                      <UploadCloud size={28} style={{ color: INDIGO }} />
                    </Box>
                    <Typography sx={{ fontSize: { xs: 13, sm: 14 }, fontWeight: 600, color: "text.primary" }}>
                      Drop purchase invoice here or browse
                    </Typography>
                    <Typography sx={{ mt: 0.5, fontSize: TYPE.small, color: "text.secondary" }}>
                      PDF, JPG, PNG or WEBP, up to 15 MB each. Add every page of the bill, both sides.
                    </Typography>

                    <Stack direction={{ xs: "column", sm: "row" }} spacing={1} sx={{ mt: 2, width: { xs: "100%", sm: "auto" } }}>
                      <Button
                        variant="contained"
                        size="small"
                        startIcon={<Monitor size={15} />}
                        onClick={(e) => {
                          e.stopPropagation();
                          fileInputRef.current?.click();
                        }}
                        sx={{ bgcolor: INDIGO, "&:hover": { bgcolor: INDIGO_HOVER }, textTransform: "none", fontWeight: 600, borderRadius: "8px" }}
                      >
                        From this PC
                      </Button>
                      <Button
                        variant="outlined"
                        size="small"
                        startIcon={<Smartphone size={15} />}
                        onClick={(e) => {
                          e.stopPropagation();
                          setPhoneOpen(true);
                        }}
                        sx={{ textTransform: "none", fontWeight: 600, borderRadius: "8px" }}
                      >
                        From phone
                      </Button>
                    </Stack>
                  </Box>

                  {/* Sample Verification Quick Loader */}
                  <Box sx={{ mt: 2, textAlign: "center" }}>
                    <Button
                      variant="text"
                      size="small"
                      onClick={handleLoadSample}
                      startIcon={<Sparkles size={14} />}
                      sx={{
                        textTransform: "none",
                        fontSize: 12,
                        color: INDIGO,
                        fontWeight: 600,
                        "&:hover": { bgcolor: alpha(INDIGO, 0.08) },
                      }}
                    >
                      Test with Sample Purchase Invoice Data
                    </Button>
                  </Box>
                </Box>
              ) : (
                <Box>
                  <Stack direction="row" spacing={1.5} sx={{ alignItems: "center", p: 1.5, border: "1px solid", borderColor: "divider", borderRadius: "8px", mb: 2 }}>
                    {isImage ? <ImageIcon size={20} style={{ color: INDIGO }} /> : <FileText size={20} style={{ color: INDIGO }} />}
                    <Box sx={{ minWidth: 0, flex: 1 }}>
                      <Typography sx={{ fontSize: 12.5, fontWeight: 600, overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>
                        {files.length > 1 ? `${files.length} pages of one bill` : file?.name || "Sample bill"}
                      </Typography>
                      <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>
                        {file ? `${(files.reduce((sum, f) => sum + f.size, 0) / 1024 / 1024).toFixed(2)} MB` : "Made-up figures for a try-out"}
                      </Typography>
                    </Box>
                    <Button
                      size="small"
                      variant="text"
                      startIcon={<Plus size={14} />}
                      disabled={extracting || files.length >= MAX_BILL_PHOTOS}
                      onClick={(e) => setAddPageFrom(e.currentTarget)}
                      aria-haspopup="menu"
                      sx={{ textTransform: "none", fontSize: TYPE.small, color: INDIGO, fontWeight: 600, flexShrink: 0 }}
                    >
                      Add page
                    </Button>
                    <Menu anchorEl={addPageFrom} open={Boolean(addPageFrom)} onClose={() => setAddPageFrom(null)}>
                      <MenuItem onClick={() => { setAddPageFrom(null); fileInputRef.current?.click(); }}>
                        <ListItemIcon><Monitor size={16} /></ListItemIcon>From this PC
                      </MenuItem>
                      <MenuItem onClick={() => { setAddPageFrom(null); setPhoneOpen(true); }}>
                        <ListItemIcon><Smartphone size={16} /></ListItemIcon>From phone
                      </MenuItem>
                    </Menu>
                  </Stack>
                  {files.length > 0 && (
                    <Box sx={{ mb: 2 }}>
                      <BillPhotos files={files} selected={files.indexOf(file)} onSelect={setShown} onRemove={extracting ? undefined : removeFile} />
                      {hasExtracted && rawExtraction.ocr_engine !== "sample" && (
                        <Button size="small" startIcon={<RotateCcw size={14} />} onClick={() => handleExtract()} sx={{ mt: 1, textTransform: "none", fontSize: TYPE.small }}>
                          Read the bill again
                        </Button>
                      )}
                    </Box>
                  )}

                  {/* PROMINENT TOP ACTION: Proceed to Extract Button */}
                  {!hasExtracted && !extracting && file && (
                    <Box
                      sx={{
                        p: 2,
                        mb: 2,
                        borderRadius: "10px",
                        bgcolor: (_theme) => alpha(INDIGO, 0.08),
                        border: "1px solid",
                        borderColor: alpha(INDIGO, 0.3),
                        display: "flex",
                        flexDirection: { xs: "column", sm: "row" },
                        alignItems: { sm: "center" },
                        justifyContent: "space-between",
                        gap: 1.5,
                      }}
                    >
                      <Box>
                        <Box sx={{ display: "flex", alignItems: "center" }}>
                          <Typography sx={{ fontSize: 13.5, fontWeight: 700, color: "text.primary" }}>
                          Invoice Ready for Analysis
                        </Typography>
                          <InfoHint label="About Invoice Ready for Analysis">Reads the supplier, bill number, transport, items and GST, then checks each line and the total. Add the other side or more pages first, with Add page.</InfoHint>
                        </Box>
                      </Box>
                      <Button
                        variant="contained"
                        onClick={() => handleExtract()}
                        startIcon={<Sparkles size={16} />}
                        sx={{
                          bgcolor: INDIGO,
                          "&:hover": { bgcolor: INDIGO_HOVER },
                          fontWeight: 700,
                          textTransform: "none",
                          borderRadius: "8px",
                          px: 2.5,
                          py: 1,
                          boxShadow: "0 4px 14px rgba(99, 102, 241, 0.35)",
                          flexShrink: 0,
                          width: { xs: "100%", sm: "auto" },
                        }}
                      >
                        Proceed to Extract Invoice
                      </Button>
                    </Box>
                  )}

                  {/* LIVE EXTRACTION PROGRESS CARD */}
                  {extracting && (
                    <Card
                      variant="outlined"
                      sx={{
                        p: 2.5,
                        mb: 2,
                        borderRadius: "10px",
                        bgcolor: (_theme) => alpha(INDIGO, 0.06),
                        borderColor: alpha(INDIGO, 0.35),
                        boxShadow: "0 4px 12px rgba(99, 102, 241, 0.12)",
                      }}
                    >
                      <Stack direction="row" spacing={1.5} sx={{ alignItems: "center", justifyContent: "space-between", mb: 1.5 }}>
                        <Stack direction="row" spacing={1} sx={{ alignItems: "center" }}>
                          <CircularProgress size={18} sx={{ color: INDIGO }} />
                          <Typography role="status" sx={{ fontSize: 13.5, fontWeight: 700, color: "text.primary" }}>
                            Reading the bill
                          </Typography>
                        </Stack>
                        <Typography sx={{ fontSize: TYPE.small, fontWeight: 700, color: INDIGO }}>{seconds} s</Typography>
                      </Stack>

                      <LinearProgress sx={{ height: 8, borderRadius: 4, bgcolor: alpha(INDIGO, 0.15), "& .MuiLinearProgress-bar": { bgcolor: INDIGO }, mb: 1.5 }} />

                      <Typography sx={{ fontSize: 12, fontWeight: 500, color: "text.secondary" }}>
                        {extractStep}
                      </Typography>
                    </Card>
                  )}

                  {/* Document Viewer Preview */}
                  {file && isImage ? (
                    <Box
                      sx={{
                        display: "flex",
                        maxHeight: { xs: 260, sm: 380, md: 480 },
                        alignItems: "center",
                        justifyContent: "center",
                        bgcolor: "action.hover",
                        borderRadius: "8px",
                        overflow: "hidden",
                        p: 1.5,
                      }}
                    >
                      <Box
                        component="img"
                        src={previewUrl}
                        alt="Invoice Preview"
                        sx={{ maxHeight: { xs: 240, sm: 360, md: 440 }, maxWidth: "100%", objectFit: "contain", borderRadius: "4px" }}
                      />
                    </Box>
                  ) : file ? (
                    <Box
                      sx={{
                        minHeight: { xs: 280, sm: 360, md: 440 },
                        height: { xs: 300, sm: 380, md: 440 },
                        bgcolor: "action.hover",
                        borderRadius: "8px",
                        overflow: "hidden",
                        border: "1px solid",
                        borderColor: "divider",
                      }}
                    >
                      <iframe
                        src={previewUrl}
                        title="Invoice PDF Preview"
                        style={{ width: "100%", height: "100%", border: "none" }}
                      />
                    </Box>
                  ) : (
                    <Box
                      sx={{
                        minHeight: 240,
                        display: "flex",
                        flexDirection: "column",
                        alignItems: "center",
                        justifyContent: "center",
                        bgcolor: "action.hover",
                        borderRadius: "8px",
                        p: 3,
                      }}
                    >
                      <Receipt size={44} style={{ color: INDIGO, marginBottom: 8 }} />
                      <Typography sx={{ fontSize: 13, fontWeight: 600 }}>
                        Sample bill
                      </Typography>
                      <Typography sx={{ fontSize: TYPE.small, color: "text.secondary", mt: 0.5, textAlign: "center" }}>
                        The review shows the made-up figures of the sample bill.
                      </Typography>
                    </Box>
                  )}

                  {!hasExtracted && file && !extracting && (
                    <Button
                      fullWidth
                      variant="contained"
                      onClick={() => handleExtract()}
                      disabled={extracting}
                      startIcon={<Sparkles size={16} />}
                      sx={{
                        mt: 2,
                        py: 1.25,
                        bgcolor: INDIGO,
                        "&:hover": { bgcolor: INDIGO_HOVER },
                        fontWeight: 600,
                        textTransform: "none",
                      }}
                    >
                      Extract Invoice Details
                    </Button>
                  )}
                </Box>
              )}
            </CardContent>
          </Card>

          {/* RIGHT PANEL: INTERACTIVE REVIEW & VERIFICATION TABS */}
          {hasExtracted && (
            <Card variant="outlined" sx={{ borderRadius: "12px", overflow: "hidden", order: { xs: 1, lg: 2 }, minWidth: 0 }}>
              <Box sx={{ borderBottom: 1, borderColor: "divider", bgcolor: "background.paper" }}>
                <Tabs
                  value={activeTab}
                  onChange={(e, val) => setActiveTab(val)}
                  variant="scrollable"
                  scrollButtons="auto"
                  allowScrollButtonsMobile
                  sx={{ "& .MuiTab-root": { textTransform: "none", fontWeight: 600, fontSize: 12.5, minHeight: 48 } }}
                >
                  <Tab
                    value="invoice"
                    icon={<Receipt size={16} />}
                    iconPosition="start"
                    label="1. Supplier & Invoice"
                  />
                  <Tab
                    value="transport"
                    icon={<Truck size={16} />}
                    iconPosition="start"
                    label="2. Transport & Logistics"
                  />
                  <Tab
                    value="items"
                    icon={<Package size={16} />}
                    iconPosition="start"
                    label={`3. Line Items (${items.length})`}
                  />
                  <Tab
                    value="barcode"
                    icon={<Tag size={16} />}
                    iconPosition="start"
                    label="4. Barcode Setup"
                  />
                </Tabs>
              </Box>

              <CardContent sx={{ p: { xs: 2, sm: 2.5 } }}>
                {notices.length > 0 && (
                  <Alert severity="warning" sx={{ mb: 2, borderRadius: "8px" }}>
                    <Box component="ul" sx={{ m: 0, pl: notices.length > 1 ? 2 : 0, listStyle: notices.length > 1 ? "disc" : "none" }}>
                      {notices.map((notice) => <li key={notice}>{notice}</li>)}
                    </Box>
                  </Alert>
                )}
                {/* TAB 1: SUPPLIER & INVOICE DETAILS */}
                {activeTab === "invoice" && (
                  <Stack spacing={2.5}>
                    <Typography variant="subtitle2" sx={{ fontWeight: 700, color: "text.primary" }}>
                      Supplier Information
                    </Typography>

                    <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", sm: "repeat(2, 1fr)" }, gap: 2 }}>
                      <Box>
                        <Typography variant="caption" sx={{ fontWeight: 600, color: "text.secondary" }}>
                          Select Existing Supplier (or type new)
                        </Typography>
                        <TextField
                          select
                          size="small"
                          fullWidth
                          value={supplier.id}
                          onChange={(e) => {
                            const val = e.target.value;
                            const found = supplierList.find((s) => String(s.id) === String(val));
                            if (found) {
                              setSupplier({
                                id: found.id,
                                name: found.name,
                                gstin: found.gstin || "",
                                phone: found.phone || "",
                                address: found.address || "",
                              });
                            } else {
                              setSupplier((prev) => ({ ...prev, id: "" }));
                            }
                          }}
                          sx={{ mt: 0.5 }}
                        >
                          <MenuItem value="">-- Pick from Master Database --</MenuItem>
                          {supplierList.map((sup) => (
                            <MenuItem key={sup.id} value={sup.id}>
                              {sup.name} {sup.gstin ? `(${sup.gstin})` : ""}
                            </MenuItem>
                          ))}
                        </TextField>
                      </Box>

                      <TextField
                        label="Supplier Name"
                        size="small"
                        value={supplier.name}
                        onChange={(e) => setSupplier((prev) => ({ ...prev, name: e.target.value }))}
                        fullWidth
                      />

                      <TextField
                        label="GSTIN"
                        size="small"
                        value={supplier.gstin}
                        onChange={(e) => setSupplier((prev) => ({ ...prev, gstin: e.target.value }))}
                        fullWidth
                      />

                      <TextField
                        label="Phone"
                        size="small"
                        value={supplier.phone}
                        onChange={(e) => setSupplier((prev) => ({ ...prev, phone: e.target.value }))}
                        fullWidth
                      />

                      <TextField
                        label="Supplier Address"
                        size="small"
                        value={supplier.address}
                        onChange={(e) => setSupplier((prev) => ({ ...prev, address: e.target.value }))}
                        fullWidth
                        sx={{ gridColumn: { sm: "span 2" } }}
                      />
                    </Box>

                    <Divider sx={{ my: 1 }} />

                    <Typography variant="subtitle2" sx={{ fontWeight: 700, color: "text.primary" }}>
                      Invoice Header & Financial Totals
                    </Typography>

                    <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", sm: "repeat(2, 1fr)", md: "repeat(3, 1fr)" }, gap: 2 }}>
                      <TextField
                        label="Invoice No."
                        size="small"
                        value={invoice.invoice_no}
                        onChange={(e) => setInvoice((prev) => ({ ...prev, invoice_no: e.target.value }))}
                        placeholder="Leave blank to number it for you"
                        fullWidth
                      />

                      <TextField
                        label="Supplier Ref/Invoice No."
                        size="small"
                        value={invoice.supplier_invoice_no}
                        onChange={(e) =>
                          setInvoice((prev) => ({ ...prev, supplier_invoice_no: e.target.value }))
                        }
                        fullWidth
                      />

                      <TextField
                        label="Invoice Date"
                        type="date"
                        size="small"
                        value={invoice.invoice_date}
                        onChange={(e) => setInvoice((prev) => ({ ...prev, invoice_date: e.target.value }))}
                        slotProps={{ inputLabel: { shrink: true } }}
                        fullWidth
                      />

                      <TextField
                        label="Subtotal (₹)"
                        type="number"
                        size="small"
                        value={billHead.subtotal}
                        disabled={gstFromLines}
                        onChange={(e) => setInvoice((prev) => ({ ...prev, subtotal: Number(e.target.value) }))}
                        fullWidth
                      />

                      <TextField
                        label="Tax Amount (₹)"
                        type="number"
                        size="small"
                        value={billHead.tax_amount}
                        disabled={gstFromLines}
                        helperText={gstFromLines ? "Taken out of the lines" : undefined}
                        onChange={(e) => setInvoice((prev) => ({ ...prev, tax_amount: Number(e.target.value) }))}
                        fullWidth
                      />

                      <TextField
                        label="Grand Total (₹)"
                        type="number"
                        size="small"
                        value={invoice.grand_total}
                        onChange={(e) => setInvoice((prev) => ({ ...prev, grand_total: Number(e.target.value) }))}
                        fullWidth
                        sx={{ fontWeight: 700 }}
                      />

                      <TextField
                        label="CGST (₹)"
                        type="number"
                        size="small"
                        value={invoice.cgst}
                        onChange={(e) => setInvoice((prev) => ({ ...prev, cgst: Number(e.target.value) }))}
                        fullWidth
                      />

                      <TextField
                        label="SGST (₹)"
                        type="number"
                        size="small"
                        value={invoice.sgst}
                        onChange={(e) => setInvoice((prev) => ({ ...prev, sgst: Number(e.target.value) }))}
                        fullWidth
                      />

                      <TextField
                        label="IGST (₹)"
                        type="number"
                        size="small"
                        value={invoice.igst}
                        onChange={(e) => setInvoice((prev) => ({ ...prev, igst: Number(e.target.value) }))}
                        fullWidth
                      />
                    </Box>
                  </Stack>
                )}

                {/* TAB 2: TRANSPORT & LOGISTICS */}
                {activeTab === "transport" && (
                  <Stack spacing={2.5}>
                    <Typography variant="subtitle2" sx={{ fontWeight: 700, color: "text.primary" }}>
                      Transport & Logistics Details (Feeds into Transport Entry)
                    </Typography>

                    <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", sm: "repeat(2, 1fr)" }, gap: 2 }}>
                      <Box>
                        <Typography variant="caption" sx={{ fontWeight: 600, color: "text.secondary" }}>
                          Transporter Master (or type new name)
                        </Typography>
                        <TextField
                          select
                          size="small"
                          fullWidth
                          value={transport.transport_id}
                          onChange={(e) => {
                            const val = e.target.value;
                            const found = transportList.find((t) => String(t.id) === String(val));
                            if (found) {
                              setTransport((prev) => ({
                                ...prev,
                                transport_id: found.id,
                                transport_name: found.name,
                              }));
                            } else {
                              setTransport((prev) => ({ ...prev, transport_id: "" }));
                            }
                          }}
                          sx={{ mt: 0.5 }}
                        >
                          <MenuItem value="">-- Select from Master Database --</MenuItem>
                          {transportList.map((t) => (
                            <MenuItem key={t.id} value={t.id}>
                              {t.name}
                            </MenuItem>
                          ))}
                        </TextField>
                      </Box>

                      <TextField
                        label="Transporter Name"
                        size="small"
                        value={transport.transport_name}
                        onChange={(e) => setTransport((prev) => ({ ...prev, transport_name: e.target.value }))}
                        fullWidth
                      />

                      <TextField
                        label="LR / Docket / Bilty No."
                        size="small"
                        value={transport.lr_no}
                        onChange={(e) => setTransport((prev) => ({ ...prev, lr_no: e.target.value }))}
                        fullWidth
                        placeholder="Leave blank to auto-generate"
                      />

                      <TextField
                        label="LR Date"
                        type="date"
                        size="small"
                        value={transport.lr_date}
                        onChange={(e) => setTransport((prev) => ({ ...prev, lr_date: e.target.value }))}
                        slotProps={{ inputLabel: { shrink: true } }}
                        fullWidth
                      />

                      <TextField
                        label="Vehicle Number"
                        size="small"
                        value={transport.vehicle_no}
                        onChange={(e) => setTransport((prev) => ({ ...prev, vehicle_no: e.target.value }))}
                        placeholder="e.g. TN-01-AB-1234"
                        fullWidth
                      />

                      <TextField
                        label="E-Way Bill Number"
                        size="small"
                        value={transport.eway_bill_no}
                        onChange={(e) => setTransport((prev) => ({ ...prev, eway_bill_no: e.target.value }))}
                        placeholder="12 digit number"
                        fullWidth
                      />

                      <TextField
                        label="No. of Packages / Bundles"
                        type="number"
                        size="small"
                        value={transport.packages_count}
                        onChange={(e) =>
                          setTransport((prev) => ({ ...prev, packages_count: Number(e.target.value) }))
                        }
                        fullWidth
                      />

                      <TextField
                        label="Weight (Kg)"
                        type="number"
                        size="small"
                        value={transport.weight_kg}
                        onChange={(e) => setTransport((prev) => ({ ...prev, weight_kg: Number(e.target.value) }))}
                        fullWidth
                      />

                      <TextField
                        label="Freight Charges (₹)"
                        type="number"
                        size="small"
                        value={transport.freight_charges}
                        onChange={(e) =>
                          setTransport((prev) => ({ ...prev, freight_charges: Number(e.target.value) }))
                        }
                        fullWidth
                      />
                    </Box>
                  </Stack>
                )}

                {/* TAB 3: PRODUCTS & INVENTORY ITEMS (CORE MATCHING WORKSPACE) */}
                {activeTab === "items" && (
                  <Stack spacing={2}>
                    <Stack
                      direction={{ xs: "column", sm: "row" }}
                      spacing={1.5}
                      sx={{
                        alignItems: { xs: "flex-start", sm: "center" },
                        justifyContent: "space-between",
                      }}
                    >
                      <Box>
                        <Box sx={{ display: "flex", alignItems: "center" }}>
                          <Typography variant="subtitle2" sx={{ fontWeight: 700, color: "text.primary" }}>
                          Extracted Line Items & Product Mapping
                        </Typography>
                          <InfoHint label="About Extracted Line Items & Product Mapping">Verify matched products or toggle "New Product" to register them in the master catalog.</InfoHint>
                        </Box>
                      </Box>
                      <Stack direction="row" spacing={1} sx={{ flexShrink: 0 }}>
                        <Button size="small" variant="outlined" onClick={addLine} startIcon={<Plus size={14} />} sx={{ textTransform: "none", fontSize: TYPE.small }}>
                          Add line
                        </Button>
                        <Button
                          size="small"
                          variant="outlined"
                          onClick={recalculateTotalsFromItems}
                          startIcon={<RotateCcw size={14} />}
                          sx={{ textTransform: "none", fontSize: TYPE.small }}
                        >
                          Recalculate Totals
                        </Button>
                      </Stack>
                    </Stack>

                    <Stack direction={{ xs: "column", sm: "row" }} spacing={1.5} sx={{ alignItems: { xs: "flex-start", sm: "center" } }}>
                      <Typography id="bill-rates-label" sx={{ fontSize: TYPE.small, fontWeight: 700, flexShrink: 0 }}>Rates on this bill</Typography>
                      <ToggleButtonGroup exclusive size="small" color="primary" aria-labelledby="bill-rates-label" value={gstIncluded}
                        onChange={(_, value) => value !== null && changeGstIncluded(value)} sx={{ flexShrink: 0 }}>
                        <ToggleButton value={false} sx={{ textTransform: "none", px: 1.5, py: 0.5, fontSize: TYPE.small }}>Before GST</ToggleButton>
                        <ToggleButton value sx={{ textTransform: "none", px: 1.5, py: 0.5, fontSize: TYPE.small }}>Includes GST</ToggleButton>
                      </ToggleButtonGroup>
                      <Typography variant="caption" sx={{ color: "text.secondary" }}>
                        {gstIncluded ? "The purchase tax is already in each rate. Stock is saved at the cost before GST." : "The purchase tax is added on top of each rate."}
                      </Typography>
                    </Stack>

                    {/* Margin on the purchase rate for selling price and MRP; remembered for this store. */}
                    <Box sx={{ p: 1.5, border: "1px solid", borderColor: "divider", borderRadius: "8px", bgcolor: "action.hover" }}>
                      <Stack direction={{ xs: "column", sm: "row" }} spacing={1.5} sx={{ alignItems: { xs: "stretch", sm: "center" } }}>
                        <TextField
                          label="Selling margin %"
                          type="number"
                          size="small"
                          value={margins.selling_percent}
                          onChange={(e) => setMargins((prev) => ({ ...prev, selling_percent: e.target.value }))}
                          slotProps={{ htmlInput: { min: 0, step: "0.5" } }}
                          sx={{ width: { xs: "100%", sm: 170 }, flexShrink: 0 }}
                        />
                        <TextField
                          label="MRP margin %"
                          type="number"
                          size="small"
                          value={margins.mrp_percent}
                          onChange={(e) => setMargins((prev) => ({ ...prev, mrp_percent: e.target.value }))}
                          slotProps={{ htmlInput: { min: 0, step: "0.5" } }}
                          sx={{ width: { xs: "100%", sm: 170 }, flexShrink: 0 }}
                        />
                        <Button size="small" variant="contained" onClick={applyMarginsToAll} disabled={!items.length}
                          sx={{ textTransform: "none", flexShrink: 0 }}>
                          Apply to all lines
                        </Button>
                        <Typography variant="caption" sx={{ color: "text.secondary" }}>
                          On the purchase rate before GST. Lines without printed prices use it; existing products take the new prices when you approve.
                        </Typography>
                      </Stack>
                      <Stack direction={{ xs: "column", sm: "row" }} spacing={1.5} sx={{ alignItems: { xs: "stretch", sm: "center" }, mt: 1.5 }}>
                        <TextField
                          label="One selling price ₹"
                          type="number"
                          size="small"
                          value={onePrice}
                          onChange={(e) => setOnePrice(e.target.value)}
                          slotProps={{ htmlInput: { min: 0, step: "any" } }}
                          sx={{ width: { xs: "100%", sm: 170 }, flexShrink: 0 }}
                        />
                        <Button size="small" variant="contained" onClick={applyOnePriceToAll} disabled={!items.length || !(Number(onePrice) > 0)}
                          sx={{ textTransform: "none", flexShrink: 0 }}>
                          Same price on all lines
                        </Button>
                        <Typography variant="caption" sx={{ color: "text.secondary" }}>
                          Sells every item at this price, such as 140. An MRP below it is raised to match. You can still change a line afterwards.
                        </Typography>
                      </Stack>
                      {belowRate > 0 && (
                        <Alert severity="warning" sx={{ mt: 1.5, py: 0 }}>{belowRate} line(s) sell below their purchase rate.</Alert>
                      )}
                    </Box>

                    {compactLines ? (
                      <Stack spacing={1.5}>
                        {items.map((item, index) => (
                          <Box key={item.id} data-testid="invoice-line" sx={{ p: 1.5, border: "1px solid", borderColor: "divider", borderRadius: "8px",
                            display: "grid", gridTemplateColumns: { xs: "minmax(0, 1fr)", lg: "minmax(0, 1.15fr) minmax(0, 1fr)" }, gap: 1.5, ...lineSx(item) }}>
                            <Stack spacing={1.25} sx={{ minWidth: 0 }}>
                              <Stack direction="row" spacing={1} sx={{ alignItems: "flex-start" }}>
                                <Typography sx={{ fontSize: TYPE.small, fontWeight: 700, pt: 0.75 }}>{index + 1}.</Typography>
                                <Box sx={{ flex: 1, minWidth: 0 }}>{renderDescription(item, index)}</Box>
                                {renderRemove(item, index)}
                              </Stack>
                              <Box sx={{ display: "grid", gap: 1,
                                gridTemplateColumns: { xs: "repeat(3, minmax(0, 1fr))", sm: "repeat(6, minmax(0, 1fr))", md: "repeat(3, minmax(0, 1fr))" } }}>
                                {renderNumber(item, index, "quantity", "Qty")}
                                {renderNumber(item, index, "rate", "Rate ₹")}
                                {renderTax(item, index, "Purchase Tax")}
                                {renderNumber(item, index, "selling_price", "Selling ₹")}
                                {renderNumber(item, index, "mrp", "MRP ₹")}
                                <Box sx={{ alignSelf: "center" }}>
                                  <Typography variant="caption" sx={{ color: "text.secondary", display: "block" }}>Total</Typography>
                                  <Typography sx={{ fontSize: 12.5, fontWeight: 700 }}>{money(item.amount)}</Typography>
                                </Box>
                              </Box>
                            </Stack>
                            <Box sx={{ minWidth: 0 }}>{renderProduct(item, index)}</Box>
                          </Box>
                        ))}
                      </Stack>
                    ) : (
                      <Box sx={{ overflowX: "auto", border: "1px solid", borderColor: "divider", borderRadius: "8px", WebkitOverflowScrolling: "touch" }}>
                        <Table size="small" sx={{ minWidth: 1060 }}>
                          <TableHead sx={{ bgcolor: "action.hover" }}>
                            <TableRow>
                              <TableCell sx={{ fontSize: TYPE.small, fontWeight: 700, width: 36 }}>#</TableCell>
                              <TableCell sx={{ fontSize: TYPE.small, fontWeight: 700, minWidth: 190 }}>Description (OCR)</TableCell>
                              <TableCell sx={{ fontSize: TYPE.small, fontWeight: 700, minWidth: 92, width: 92 }}>Qty</TableCell>
                              <TableCell sx={{ fontSize: TYPE.small, fontWeight: 700, minWidth: 112, width: 112 }}>Rate (₹)</TableCell>
                              <TableCell sx={{ fontSize: TYPE.small, fontWeight: 700, minWidth: 112, width: 112 }}>Purchase Tax</TableCell>
                              <TableCell sx={{ fontSize: TYPE.small, fontWeight: 700, minWidth: 112, width: 112 }}>Selling (₹)</TableCell>
                              <TableCell sx={{ fontSize: TYPE.small, fontWeight: 700, minWidth: 112, width: 112 }}>MRP (₹)</TableCell>
                              <TableCell sx={{ fontSize: TYPE.small, fontWeight: 700, width: 96 }}>Total (₹)</TableCell>
                              <TableCell sx={{ fontSize: TYPE.small, fontWeight: 700, minWidth: 260 }}>Product (Existing or New)</TableCell>
                              <TableCell sx={{ width: 36 }} />
                            </TableRow>
                          </TableHead>
                          <TableBody>
                            {items.map((item, index) => (
                              <TableRow key={item.id} hover data-testid="invoice-line" sx={{ verticalAlign: "top", ...lineSx(item) }}>
                                <TableCell sx={{ fontSize: TYPE.small }}>{index + 1}</TableCell>
                                <TableCell>{renderDescription(item, index)}</TableCell>
                                <TableCell sx={{ px: 0.75, "& input": { px: 1 } }}>{renderNumber(item, index, "quantity")}</TableCell>
                                <TableCell sx={{ px: 0.75, "& input": { px: 1 } }}>{renderNumber(item, index, "rate")}</TableCell>
                                <TableCell sx={{ px: 0.75, "& input": { px: 1 } }}>{renderTax(item, index)}</TableCell>
                                <TableCell sx={{ px: 0.75, "& input": { px: 1 } }}>{renderNumber(item, index, "selling_price")}</TableCell>
                                <TableCell sx={{ px: 0.75, "& input": { px: 1 } }}>{renderNumber(item, index, "mrp")}</TableCell>
                                <TableCell sx={{ fontSize: 12, fontWeight: 600 }}>{money(item.amount)}</TableCell>
                                <TableCell>{renderProduct(item, index)}</TableCell>
                                <TableCell sx={{ px: 0.5 }}>{renderRemove(item, index)}</TableCell>
                              </TableRow>
                            ))}
                          </TableBody>
                        </Table>
                      </Box>
                    )}
                  </Stack>
                )}

                {/* TAB 4: BARCODE CONFIGURATION */}
                {activeTab === "barcode" && (
                  <Stack spacing={2.5}>
                    <Typography variant="subtitle2" sx={{ fontWeight: 700, color: "text.primary" }}>
                      Barcode Generation Parameters
                    </Typography>

                    <Box sx={{ p: 2, border: "1px solid", borderColor: "divider", borderRadius: "8px", bgcolor: "action.hover" }}>
                      <FormControlLabel
                        control={
                          <Switch
                            checked={generateBarcodes}
                            onChange={(e) => setGenerateBarcodes(e.target.checked)}
                            color="primary"
                          />
                        }
                        label={
                          <Box>
                            <Box sx={{ display: "flex", alignItems: "center" }}>
                              <Typography sx={{ fontWeight: 600, fontSize: 13 }}>
                              Generate Barcodes Automatically
                            </Typography>
                              <InfoHint label="About Generate Barcodes Automatically">Makes one barcode for each product and size when you approve the invoice.</InfoHint>
                            </Box>
                          </Box>
                        }
                      />

                      {generateBarcodes && (
                        <Box sx={{ mt: 2, pt: 2, borderTop: "1px solid", borderColor: "divider" }}>
                          <Typography variant="caption" sx={{ fontWeight: 600, color: "text.secondary", mb: 1, display: "block" }}>
                            Barcode Type
                          </Typography>
                          <TextField
                            select
                            size="small"
                            value={barcodeCodeType}
                            onChange={(e) => setBarcodeCodeType(e.target.value)}
                            sx={{ width: { xs: "100%", sm: 220 } }}
                          >
                            <MenuItem value="barcode">Barcode</MenuItem>
                            <MenuItem value="code">QR code</MenuItem>
                          </TextField>
                        </Box>
                      )}
                    </Box>
                  </Stack>
                )}

                {/* Action Footer */}
                <Divider sx={{ my: 3 }} />

                <Stack
                  direction={{ xs: "column", sm: "row" }}
                  spacing={2}
                  sx={{
                    alignItems: { xs: "stretch", sm: "center" },
                    justifyContent: "space-between",
                  }}
                >
                  <Box>
                    <Typography variant="caption" sx={{ color: "text.secondary" }}>
                      Review Summary:
                    </Typography>
                    <Typography variant="subtitle2" sx={{ fontWeight: 700, color: "text.primary" }}>
                      {items.length} Items · Grand Total: ₹{Number(invoice.grand_total || 0).toLocaleString("en-IN")}
                    </Typography>
                    {items.length > 0 && (
                      <Typography variant="caption" sx={{ color: comparison.matches ? "success.dark" : "warning.dark", fontWeight: 600 }}>
                        {comparison.matches ? "The lines add up to the bill total." : `The lines come to ${money(comparison.total)}: ${money(Math.abs(comparison.gap))} ${comparison.gap > 0 ? "less" : "more"} than the bill.`}
                      </Typography>
                    )}
                  </Box>

                  <Button
                    variant="contained"
                    size="large"
                    onClick={handleExecutePurchaseFlow}
                    disabled={executing}
                    startIcon={executing ? <CircularProgress size={18} color="inherit" /> : <CheckCircle2 size={18} />}
                    sx={{
                      bgcolor: "success.main",
                      "&:hover": { bgcolor: "success.dark" },
                      fontWeight: 700,
                      px: 3,
                      py: 1.25,
                      borderRadius: "8px",
                      textTransform: "none",
                      fontSize: 13.5,
                      boxShadow: 2,
                      width: { xs: "100%", sm: "auto" },
                    }}
                  >
                    {executing ? "Processing Purchase Flow..." : "Approve & Create Purchase Entry Flow"}
                  </Button>
                </Stack>
              </CardContent>
            </Card>
          )}
        </Box>
      )}
    </Box>
  );
}
