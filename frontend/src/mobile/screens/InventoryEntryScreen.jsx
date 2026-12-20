import React, { useEffect, useMemo, useState } from "react";
import { Box, Typography } from "@mui/material";
import { Plus, Trash2 } from "lucide-react";
import api from "@/shared/api/apiClient";
import { canOpenMobileScreen, useMobileAccess } from "../utils/mobileAccessContext";
import { Field, TextInput, SelectInput, PrimaryButton, Notice } from "../components/FormBits";
import { apiError } from "../utils/apiError";
import ProductSearch from "../components/ProductSearch";
import LrPicker from "../components/LrPicker";

const round2 = (n) => Math.round(Number(n || 0) * 100) / 100;
const money = (n) => "₹ " + Number(n || 0).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
let rowKey = 0;
const newRow = (product) => ({
  key: ++rowKey, size: "", qty: "", cost: String(product?.cost_price || ""), mrp: String(product?.mrp || product?.selling_price || ""), sellingPrice: String(product?.selling_price || ""),
});

/**
 * Receiving an LR's goods from the phone, as on the web Inventory Entry: one product per entry with a row for each
 * size. Saving adds the rows to stock; barcodes are then printed from the web Barcode page.
 */
export default function InventoryEntryScreen({ record, onNavigate }) {
  const access = useMobileAccess();
  const [lr, setLr] = useState(record?.id ? record : null);
  const [invoices, setInvoices] = useState(record?.invoice?.id ? [record.invoice] : []);
  const [invoiceId, setInvoiceId] = useState(record?.invoice?.id ? String(record.invoice.id) : "");
  const [product, setProduct] = useState(null);
  const [rows, setRows] = useState([]);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [saved, setSaved] = useState("");

  // The invoices entered against the chosen LR; one invoice is chosen for the user.
  useEffect(() => {
    if (!lr?.id) return undefined;
    let live = true;
    api.get("/invoices", { params: { transport_entry_id: lr.id, limit: 50, per_page: 50 } })
      .then((res) => {
        if (!live) return;
        const data = res.data?.data;
        const list = Array.isArray(data) ? data : data?.data || [];
        setInvoices(list);
        setInvoiceId((current) => current || (list.length === 1 ? String(list[0].id) : ""));
      })
      .catch(() => {});
    return () => { live = false; };
  }, [lr?.id]);

  const pickLr = (entry) => {
    setLr(entry);
    setInvoices([]);
    setInvoiceId("");
  };
  const pickProduct = (picked) => {
    setProduct(picked);
    setRows([newRow(picked)]);
    setSaved("");
  };
  const setRow = (key, field) => (value) => setRows((list) => list.map((row) => (row.key === key ? { ...row, [field]: value } : row)));

  const totals = useMemo(() => rows.reduce((sum, row) => ({
    qty: sum.qty + Number(row.qty || 0), amount: sum.amount + Number(row.qty || 0) * Number(row.cost || 0),
  }), { qty: 0, amount: 0 }), [rows]);

  const save = async () => {
    setError("");
    setSaved("");
    if (!lr) return setError("Choose the LR the goods came with.");
    if (invoices.length > 0 && !invoiceId) return setError("Choose the invoice these goods are on.");
    if (!product) return setError("Choose the product.");
    if (rows.length === 0 || rows.some((row) => !(Number(row.qty) > 0))) return setError("Enter the quantity on every row.");
    if (rows.some((row) => row.cost === "" || !(Number(row.cost) >= 0))) return setError("Enter the cost on every row.");
    const invoice = invoices.find((inv) => String(inv.id) === String(invoiceId));
    setSaving(true);
    try {
      const items = rows.map((row, index) => {
        const qty = Number(row.qty);
        const cost = Number(row.cost);
        const selling = Number(row.sellingPrice) || 0;
        return {
          sNo: index + 1, size: row.size.trim() || null, qty, cost, mrp: Number(row.mrp) || selling, price: selling, sellingPrice: selling, finalPrice: selling, amount: round2(qty * cost),
        };
      });
      await api.post("/inventory-entries", {
        transportEntryId: lr.id, companyId: access?.store?.id, companyName: access?.store?.name,
        invoiceId: invoice?.id || null, supplierId: invoice?.supplier_id || lr.supplier?.id || lr.supplier_id || null,
        supplierName: invoice?.supplier?.name || lr.supplier?.name || "",
        productId: product.id, productName: product.name, hsnCode: product.hsn_code || null,
        brandId: product.brand_id || null, brandName: product.brand_name || "", taxId: product.tax_id || null, pTax: Number(product.taxRate || 0),
        buyingPrice: items[0].cost, itemValue: round2(totals.amount), total: round2(totals.amount), invoiceWorkflowStatus: "invoice_completed",
        items,
      });
      setSaved(`${totals.qty} of ${product.name} are in stock.`);
      setProduct(null);
      setRows([]);
    } catch (err) {
      setError(apiError(err, "The goods could not be saved. Try again."));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Box sx={{ p: 2, pb: 12 }}>
      <Notice>{error}</Notice>
      <Notice tone="success">{saved ? `${saved} Pick the next product to receive more from this LR.` : ""}</Notice>
      {saved && canOpenMobileScreen(access?.screens, "barcodes") ? (
        <Box component="button" type="button" onClick={() => onNavigate?.("barcodes", { kind: "lr", id: lr.id })}
          sx={{ width: "100%", mb: 1.5, border: "1px solid #c7d2fe", bgcolor: "#fff", color: "#4f46e5", borderRadius: "14px", py: 1.25, fontWeight: 700, fontSize: 13 }}>
          Make this LR's barcodes
        </Box>
      ) : null}
      <Field label="LR" required><LrPicker value={lr} onChange={pickLr} /></Field>
      {lr ? (
        <Field label="Invoice" required={invoices.length > 0} hint={invoices.length === 0 ? "No invoice is entered for this LR yet." : undefined}>
          <SelectInput value={invoiceId} onChange={setInvoiceId} aria-label="Invoice">
            <option value="">Choose invoice</option>
            {invoices.map((inv) => <option key={inv.id} value={inv.id}>{[inv.invoice_no, inv.invoice_date?.slice(0, 10)].filter(Boolean).join(" · ")}</option>)}
          </SelectInput>
        </Field>
      ) : null}
      <Field label="Product" required>
        {product ? (
          <Box sx={{ display: "flex", alignItems: "center", gap: 1, bgcolor: "#eef2ff", borderRadius: "12px", p: 1.25 }}>
            <Typography sx={{ flex: 1, fontSize: 13, fontWeight: 700, color: "#1e293b" }}>{product.name}</Typography>
            <Box component="button" type="button" onClick={() => { setProduct(null); setRows([]); }} sx={{ border: 0, bgcolor: "transparent", color: "#4f46e5", fontWeight: 700, fontSize: 12 }}>Change</Box>
          </Box>
        ) : <ProductSearch onPick={pickProduct} />}
      </Field>

      {rows.map((row, index) => (
        <Box key={row.key} sx={{ border: "1px solid #e2e8f0", borderRadius: "14px", p: 1.25, mb: 1 }}>
          <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr 1fr", gap: 1 }}>
            <Field label="Size"><TextInput value={row.size} onChange={setRow(row.key, "size")} aria-label={`Size ${index + 1}`} /></Field>
            <Field label="Qty" required><TextInput inputMode="decimal" value={row.qty} onChange={setRow(row.key, "qty")} aria-label={`Qty ${index + 1}`} /></Field>
            <Field label="Cost" required><TextInput inputMode="decimal" value={row.cost} onChange={setRow(row.key, "cost")} aria-label={`Cost ${index + 1}`} /></Field>
            <Field label="MRP"><TextInput inputMode="decimal" value={row.mrp} onChange={setRow(row.key, "mrp")} aria-label={`MRP ${index + 1}`} /></Field>
            <Field label="Selling"><TextInput inputMode="decimal" value={row.sellingPrice} onChange={setRow(row.key, "sellingPrice")} aria-label={`Selling price ${index + 1}`} /></Field>
            <Box sx={{ display: "flex", alignItems: "flex-end", justifyContent: "flex-end", pb: 1.5 }}>
              {rows.length > 1 ? (
                <Box component="button" type="button" aria-label={`Remove row ${index + 1}`} onClick={() => setRows((list) => list.filter((r) => r.key !== row.key))} sx={{ border: 0, bgcolor: "transparent", color: "#dc2626" }}><Trash2 size={16} /></Box>
              ) : null}
            </Box>
          </Box>
        </Box>
      ))}
      {product ? (
        <Box component="button" type="button" onClick={() => setRows((list) => [...list, newRow(product)])}
          sx={{ display: "flex", alignItems: "center", gap: 0.5, border: 0, bgcolor: "transparent", color: "#4f46e5", fontWeight: 700, fontSize: 12.5, mb: 1.5 }}>
          <Plus size={16} /> Add another size
        </Box>
      ) : null}
      {rows.length > 0 ? (
        <Box sx={{ display: "flex", justifyContent: "space-between", bgcolor: "#f8fafc", borderRadius: "14px", p: 1.5, mb: 1.5, fontSize: 13.5, fontWeight: 800, color: "#0f172a" }}>
          <span>{totals.qty} pcs</span><span>{money(totals.amount)}</span>
        </Box>
      ) : null}
      <PrimaryButton busy={saving} onClick={save}>Save to stock</PrimaryButton>
    </Box>
  );
}
