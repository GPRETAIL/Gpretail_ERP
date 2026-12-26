import React, { useEffect, useRef, useState } from "react";
import { Box, Typography } from "@mui/material";
import { Camera, FileUp, Plus, X } from "lucide-react";
import api from "@/shared/api/apiClient";
import { Field, TextInput, SelectInput, PrimaryButton, Notice } from "../components/FormBits";
import { apiError } from "../utils/apiError";
import ProductSearch from "../components/ProductSearch";
import BillPhotos from "@/shared/components/BillPhotos";
import { MAX_BILL_PHOTOS, compareWithBill, lineAmounts, repeatedNames, taxIdFor, withMargin } from "@/shared/utils/invoiceLines";
import { shrinkPhoto } from "@/shared/utils/shrinkPhoto";

const money = (n) => "₹ " + Number(n || 0).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const secondarySx = { border: "1px solid #c7d2fe", bgcolor: "#eef2ff", color: "#4f46e5", borderRadius: "14px", py: 1.4, fontWeight: 800, fontSize: 14, display: "inline-flex", justifyContent: "center", gap: 1, alignItems: "center" };

async function sizesOf(productId) {
  try {
    const res = await api.get(`/v1/invoice-ai/product-variants/${productId}`);
    return res.data?.data || [];
  } catch {
    return [];
  }
}

/**
 * Photograph a supplier's bill, every side and sheet of it; Invoice AI reads it, matches each line to a product (or adds it as new), and saving
 * records the purchase the same way as the web Invoice AI page: the goods go into stock and their barcodes are made,
 * ready to print on the web.
 */
export default function ScanInvoiceScreen({ onDone }) {
  const cameraRef = useRef(null);
  const fileRef = useRef(null);
  const [stage, setStage] = useState("pick"); // pick -> reading -> review -> done
  const [error, setError] = useState("");
  const [margins, setMargins] = useState({ selling_percent: 0, mrp_percent: 0 });
  // The store's margins price new products; a bill picked before they load waits for them.
  const marginsLoad = useRef(null);
  const [taxes, setTaxes] = useState([]);
  const [supplier, setSupplier] = useState({});
  const [invoice, setInvoice] = useState({});
  const [transport, setTransport] = useState({});
  const [items, setItems] = useState([]);
  const [pages, setPages] = useState([]);
  const [warnings, setWarnings] = useState([]);
  const [saving, setSaving] = useState(false);
  const [result, setResult] = useState(null);

  useEffect(() => {
    marginsLoad.current = api.get("/v1/invoice-ai/margins")
      .then((res) => ({ selling_percent: 0, mrp_percent: 0, ...(res.data?.data || {}) }))
      .catch(() => ({ selling_percent: 0, mrp_percent: 0 }));
    marginsLoad.current.then(setMargins);
    api.get("/taxes", { params: { limit: 100 } }).then((res) => {
      const rows = res.data?.data;
      setTaxes(Array.isArray(rows) ? rows : rows?.data || []);
    }).catch(() => {});
  }, []);

  const setItem = (id, patch) => setItems((rows) => rows.map((row) => (row.id === id ? { ...row, ...patch } : row)));

  const pickProduct = async (id, product) => {
    setItem(id, { product, isNew: false, variantId: "", sizes: [] });
    const sizes = await sizesOf(product.id);
    setItem(id, { sizes, variantId: sizes.length === 1 ? String(sizes[0].id) : "" });
  };

  const addPages = async (event) => {
    const picked = [...(event.target.files || [])];
    event.target.value = "";
    if (!picked.length) return;
    setError(pages.length + picked.length > MAX_BILL_PHOTOS ? `Up to ${MAX_BILL_PHOTOS} photos of one bill can be read together. The first ${MAX_BILL_PHOTOS} are kept.` : "");
    const ready = await Promise.all(picked.map(shrinkPhoto));
    setPages((prev) => [...prev, ...ready].slice(0, MAX_BILL_PHOTOS));
  };

  // A line from the bill (the server has matched it to the store's product), or an empty one added by hand.
  const newLine = (item, id, prices) => {
    const rate = Number(item.rate || 0);
    const sizes = item.product?.sizes || [];
    return {
      id, description: String(item.description || "").trim(), hsn: item.hsn || "", unit: item.unit || "Pcs", check: item.check || "",
      quantity: String(Number(item.quantity ?? 1)), rate: String(rate), tax_percent: Number(item.tax_percent || 0), discount: Number(item.discount || 0),
      selling_price: String(Number(item.selling_price || 0) || withMargin(rate, prices.selling_percent)),
      mrp: String(Number(item.mrp || 0) || withMargin(rate, prices.mrp_percent)),
      product: item.product || null, isNew: !item.product, sizes, variantId: sizes.length === 1 ? String(sizes[0].id) : "",
    };
  };

  const read = async () => {
    if (!pages.length) return;
    setError("");
    setStage("reading");
    try {
      const form = new FormData();
      pages.forEach((page) => form.append("files[]", page));
      const [res, storeMargins] = await Promise.all([
        api.post("/v1/invoice-ai/extract", form, { headers: { "Content-Type": "multipart/form-data" }, timeout: 180000 }),
        marginsLoad.current || margins,
      ]);
      if (!res.data?.success) throw new Error(res.data?.message || "The bill could not be read.");
      const data = res.data.invoice || {};
      const ext = data.invoice || {};
      const totals = data.totals || {};
      const tax = data.tax || {};
      setSupplier({ name: data.supplier?.name || "", gstin: data.supplier?.gstin || "", phone: data.supplier?.phone || "", address: data.supplier?.address || "" });
      const taxTotal = Number(totals.total_tax ?? (Number(tax.cgst || 0) + Number(tax.sgst || 0) + Number(tax.igst || 0)));
      setInvoice({
        invoice_no: ext.number || "", invoice_date: ext.date || new Date().toISOString().slice(0, 10), due_date: ext.due_date || "",
        subtotal: Number(totals.subtotal || 0), tax_amount: taxTotal, cgst: Number(tax.cgst || 0), sgst: Number(tax.sgst || 0), igst: Number(tax.igst || 0),
        round_off: Number(tax.round_off || 0), discount_amount: Number(totals.total_discount || 0), other_charges: Number(totals.other_charges || 0), grand_total: Number(totals.grand_total || 0),
      });
      setTransport(data.transport || {});
      const raw = Array.isArray(data.items) ? data.items : [];
      setItems(raw.map((item, index) => newLine(item, `line-${index}`, storeMargins)));
      setWarnings(res.data.warnings || []);
      setStage("review");
    } catch (err) {
      setError(apiError(err, err.message || "The bill could not be read. Try a clearer photo."));
      setStage("pick");
    }
  };

  const save = async () => {
    setError("");
    if (items.length === 0) return setError("The bill has no items to save.");
    if (!String(supplier.name || "").trim()) return setError("Enter the supplier's name.");
    const unnamed = items.findIndex((item) => !item.description.trim());
    if (unnamed >= 0) return setError(`Item ${unnamed + 1} has no name. Enter it, or remove the item.`);
    const needsSize = items.find((item) => !item.isNew && item.sizes.length > 1 && !item.variantId);
    if (needsSize) return setError(`Choose the size for ${needsSize.description}.`);
    setSaving(true);
    try {
      const payload = {
        supplier, invoice: { ...invoice, supplier_invoice_no: invoice.invoice_no, notes: "Entered from the mobile app with Invoice AI" },
        transport: { transport_name: transport.name || "", lr_no: transport.lr_no || "", lr_date: transport.lr_date || invoice.invoice_date, vehicle_no: transport.vehicle_no || "",
          eway_bill_no: transport.eway_bill_no || "", packages_count: Number(transport.packages_count || 1), weight_kg: Number(transport.weight_kg || 0), freight_charges: Number(transport.freight_charges || 0) },
        items: items.map((item) => {
          const qty = Number(item.quantity || 0);
          const rate = Number(item.rate || 0);
          return {
            description: item.description, product_id: item.isNew ? undefined : Number(item.product.id),
            variant_id: !item.isNew && item.variantId ? Number(item.variantId) : undefined, is_new_product: item.isNew,
            new_product_data: item.isNew ? { name: item.description, tax_id: taxIdFor(item.tax_percent, taxes), unit: item.unit, hsn_code: item.hsn || undefined,
              cost_price: rate, selling_price: Number(item.selling_price), mrp: Number(item.mrp) } : undefined,
            quantity: qty, rate, unit: item.unit, hsn: item.hsn, tax_percent: item.tax_percent, discount: item.discount,
            ...lineAmounts(item), selling_price: Number(item.selling_price), mrp: Number(item.mrp),
          };
        }),
        generate_barcodes: true, code_type: "barcode", margins,
      };
      const res = await api.post("/v1/invoice-ai/process-flow", payload, { timeout: 120000 });
      if (!res.data?.success) throw new Error(res.data?.message || "The purchase could not be saved.");
      setResult(res.data.data);
      setStage("done");
    } catch (err) {
      setError(apiError(err, err.message || "The purchase could not be saved. Check your connection and try again."));
    } finally {
      setSaving(false);
    }
  };

  const restart = () => { setStage("pick"); setItems([]); setPages([]); setWarnings([]); setResult(null); setError(""); };

  if (stage === "pick" || stage === "reading") {
    return (
      <Box className="vx-card" sx={{ textAlign: "center" }}>
        <Notice>{error}</Notice>
        <Typography sx={{ fontSize: 14, fontWeight: 800, color: "#0f172a", mb: 0.5 }}>Scan a supplier bill</Typography>
        <Typography sx={{ fontSize: 12, color: "#64748b", mb: 2 }}>Take a clear photo of every side of the bill. Invoice AI reads the supplier, bill number and items, and you check them before saving.</Typography>
        <Box component="input" ref={cameraRef} type="file" accept="image/*" capture="environment" hidden onChange={addPages} data-testid="camera-input" />
        <Box component="input" ref={fileRef} type="file" accept="image/*,application/pdf" multiple hidden onChange={addPages} data-testid="file-input" />
        {stage === "reading" ? (
          <Typography role="status" sx={{ fontSize: 13, fontWeight: 700, color: "#4f46e5", py: 2 }}>Reading the bill. A long bill can take a minute or two...</Typography>
        ) : (
          <Box sx={{ display: "grid", gap: 1 }}>
            {pages.length > 0 && (
              <>
                <BillPhotos files={pages} onRemove={(index) => setPages((prev) => prev.filter((_, i) => i !== index))} />
                <PrimaryButton onClick={read}>Read this bill ({pages.length} {pages.length === 1 ? "page" : "pages"})</PrimaryButton>
              </>
            )}
            {pages.length < MAX_BILL_PHOTOS && (pages.length
              ? <Box component="button" type="button" onClick={() => cameraRef.current?.click()} sx={secondarySx}><Camera size={18} /> Photograph the next page</Box>
              : <PrimaryButton onClick={() => cameraRef.current?.click()}><Box component="span" sx={{ display: "inline-flex", gap: 1, alignItems: "center" }}><Camera size={18} /> Take photo</Box></PrimaryButton>)}
            {pages.length < MAX_BILL_PHOTOS && <Box component="button" type="button" onClick={() => fileRef.current?.click()} sx={secondarySx}><FileUp size={18} /> Choose photos or PDF</Box>}
          </Box>
        )}
      </Box>
    );
  }

  if (stage === "done") {
    return (
      <Box className="vx-card">
        <Notice tone="success">
          The purchase is saved: {result?.total_items_processed ?? items.length} items{result?.new_products_created?.length ? `, ${result.new_products_created.length} new products` : ""}. The goods are in stock
          {result?.barcodes_count ? `, and ${result.barcodes_count} barcodes are ready to print on the web Barcode page` : ""}.
        </Notice>
        <PrimaryButton onClick={restart}>Scan another bill</PrimaryButton>
        {onDone ? <Box component="button" type="button" onClick={onDone} sx={{ mt: 1, width: "100%", border: 0, bgcolor: "transparent", color: "#4f46e5", fontWeight: 700, fontSize: 13, py: 1 }}>Back to purchases</Box> : null}
      </Box>
    );
  }

  const billCheck = compareWithBill(items, invoice);
  const notices = [
    ...(items.length && !billCheck.matches ? [`The items come to ${money(billCheck.total)}, but the bill total is ${money(invoice.grand_total)}. Check them before you save.`] : []),
    ...warnings.filter((w) => !["rows", "total"].includes(w.code)).map((w) => w.message),
    ...repeatedNames(items).map(({ name, rates }) => `${name} is on the bill at ${rates.map(money).join(" and ")}. It is one product, sold at the first item's price. If they are different, give one another name or product.`),
  ];

  return (
    <Box>
      {notices.length > 0 && (
        <Box role="note" sx={{ bgcolor: "#fffbeb", color: "#92400e", borderRadius: "12px", p: 1.25, fontSize: 12.5, fontWeight: 600, mb: 1.25, display: "grid", gap: 0.75 }}>
          {notices.map((notice) => <span key={notice}>{notice}</span>)}
        </Box>
      )}
      <Box className="vx-card">
        <Typography sx={{ fontSize: 13, fontWeight: 800, color: "#0f172a", mb: 1 }}>Bill</Typography>
        <Field label="Supplier" required hint="Matched by GSTIN or name. A supplier not found is added."><TextInput value={supplier.name} onChange={(name) => setSupplier((s) => ({ ...s, name }))} /></Field>
        <Field label="Supplier GSTIN"><TextInput value={supplier.gstin} onChange={(gstin) => setSupplier((s) => ({ ...s, gstin }))} /></Field>
        <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1 }}>
          <Field label="Bill no." hint="Blank: numbered for you."><TextInput value={invoice.invoice_no} onChange={(invoice_no) => setInvoice((v) => ({ ...v, invoice_no }))} /></Field>
          <Field label="Bill date"><TextInput type="date" value={invoice.invoice_date} onChange={(invoice_date) => setInvoice((v) => ({ ...v, invoice_date }))} /></Field>
        </Box>
        <Typography sx={{ fontSize: 13, fontWeight: 700 }}>Bill total: {money(invoice.grand_total)}</Typography>
      </Box>

      {items.map((item, index) => (
        <Box key={item.id} className="vx-card">
          <Box sx={{ display: "flex", gap: 1, alignItems: "center" }}>
            <Typography sx={{ fontSize: 12, fontWeight: 800, color: "#64748b" }}>{index + 1}.</Typography>
            <Box sx={{ flex: 1 }}><TextInput value={item.description} onChange={(description) => setItem(item.id, { description })} aria-label={`Item ${index + 1} name`} /></Box>
            <Box component="button" type="button" aria-label={`Remove item ${index + 1}`} onClick={() => setItems((rows) => rows.filter((row) => row.id !== item.id))}
              sx={{ border: 0, bgcolor: "transparent", color: "#94a3b8", p: 0.5, display: "inline-flex" }}><X size={16} /></Box>
          </Box>
          {item.check && <Typography sx={{ fontSize: 11.5, fontWeight: 700, color: "#b45309", mt: 0.5 }}>Check: {item.check}</Typography>}
          <Box sx={{ my: 1, p: 1, borderRadius: "10px", bgcolor: item.isNew ? "#fffbeb" : "#ecfdf5", fontSize: 12 }}>
            {item.isNew ? "Will be added as a new product." : <>Product: <strong>{item.product.name}</strong></>}
            <Box sx={{ mt: 0.75 }}><ProductSearch placeholder={item.isNew ? "Match to an existing product" : "Change product"} onPick={(product) => pickProduct(item.id, product)} /></Box>
            {!item.isNew && (
              <Box component="button" type="button" onClick={() => setItem(item.id, { isNew: true, product: null, sizes: [], variantId: "" })}
                sx={{ mt: 0.5, border: 0, bgcolor: "transparent", color: "#b45309", fontWeight: 700, fontSize: 12, p: 0 }}>Add as a new product instead</Box>
            )}
          </Box>
          {!item.isNew && item.sizes.length > 1 && (
            <Field label="Size" required>
              <SelectInput value={item.variantId} onChange={(variantId) => setItem(item.id, { variantId })} aria-label={`Size for ${item.description}`}>
                <option value="">Choose size</option>
                {item.sizes.map((size) => <option key={size.id} value={size.id}>{size.label}</option>)}
              </SelectInput>
            </Field>
          )}
          <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1 }}>
            <Field label="Quantity"><TextInput value={item.quantity} onChange={(quantity) => setItem(item.id, { quantity, check: "" })} inputMode="decimal" /></Field>
            <Field label="Rate"><TextInput value={item.rate} onChange={(rate) => setItem(item.id, { rate, check: "" })} inputMode="decimal" /></Field>
            <Field label="Selling price"><TextInput value={item.selling_price} onChange={(selling_price) => setItem(item.id, { selling_price })} inputMode="decimal" /></Field>
            <Field label="MRP"><TextInput value={item.mrp} onChange={(mrp) => setItem(item.id, { mrp })} inputMode="decimal" /></Field>
          </Box>
          <Typography sx={{ fontSize: 11, color: "#64748b" }}>Purchase Tax {item.tax_percent}% · HSN {item.hsn || "not read"}</Typography>
        </Box>
      ))}

      <Box component="button" type="button" onClick={() => setItems((rows) => [...rows, newLine({}, `added-${Date.now()}`, margins)])} sx={{ ...secondarySx, width: "100%", mb: 1.25 }}>
        <Plus size={18} /> Add an item
      </Box>
      {/* By the button: at the top it would be out of sight on a long bill. */}
      <Notice>{error}</Notice>
      <PrimaryButton busy={saving} onClick={save}>Save purchase</PrimaryButton>
      <Box component="button" type="button" onClick={restart} sx={{ mt: 1, width: "100%", border: 0, bgcolor: "transparent", color: "#64748b", fontWeight: 700, fontSize: 13, py: 1 }}>Scan a different bill</Box>
    </Box>
  );
}
