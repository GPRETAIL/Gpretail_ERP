import React, { useMemo, useState } from "react";
import { Box, Typography } from "@mui/material";
import { Trash2 } from "lucide-react";
import api from "@/shared/api/apiClient";
import { splitIncludedTax } from "@/shared/utils/includedTax";
import { canOpenMobileScreen, useMobileAccess } from "../utils/mobileAccessContext";
import { Field, TextInput, PrimaryButton, Notice } from "../components/FormBits";
import { apiError } from "../utils/apiError";
import ProductSearch from "../components/ProductSearch";
import SupplierPicker from "../components/SupplierPicker";

const today = () => new Date().toISOString().slice(0, 10);
const round2 = (n) => Math.round(Number(n || 0) * 100) / 100;
const money = (n) => "₹ " + Number(n || 0).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** The product's saved cost is without tax; it is shown with the tax when that is how this cost is typed. */
const costFor = (product, tax) => {
  const cost = Number(product.cost_price || 0);
  return cost ? String(tax?.purchase_cost_includes_tax ? round2(cost * (1 + Number(tax.rate || 0) / 100)) : product.cost_price) : "";
};

const lineFrom = (product) => {
  const tax = product.purchaseTax ?? product.purchase_tax ?? product.tax;
  return {
  key: `${product.id}-${Date.now()}`, productId: product.id, productName: product.name, hsnCode: product.hsn_code || "",
  taxRate: Number(tax?.rate || 0), costWithTax: Boolean(tax?.purchase_cost_includes_tax), size: "", qty: "1", cost: costFor(product, tax), price: String(product.selling_price || ""),
  };
};

/** What a line comes to without tax, and its tax: taken out of the typed cost when that has the tax in it. */
const lineMoney = (line) => {
  const typed = round2(Number(line.qty || 0) * Number(line.cost || 0));
  if (line.costWithTax) return splitIncludedTax(typed, line.taxRate);
  return { net: typed, tax: round2((typed * line.taxRate) / 100) };
};

/**
 * A direct purchase from the phone: supplier, bill number and date, and the items bought. It is saved like one
 * entered on the web, so its goods go into stock once their barcodes are generated on the Barcode page.
 */
export default function NewPurchaseScreen({ onDone, onNavigate }) {
  const access = useMobileAccess();
  const [supplier, setSupplier] = useState(null);
  const [invoiceNo, setInvoiceNo] = useState("");
  const [invoiceDate, setInvoiceDate] = useState(today());
  const [lines, setLines] = useState([]);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [saved, setSaved] = useState("");
  const [savedId, setSavedId] = useState(null);

  const setLine = (key, field) => (value) => setLines((rows) => rows.map((row) => (row.key === key ? { ...row, [field]: value } : row)));

  const totals = useMemo(() => lines.reduce((sum, line) => {
    const { net, tax } = lineMoney(line);
    return { qty: sum.qty + Number(line.qty || 0), value: sum.value + net, tax: sum.tax + tax };
  }, { qty: 0, value: 0, tax: 0 }), [lines]);

  const save = async () => {
    setError("");
    setSaved("");
    setSavedId(null);
    if (!supplier) return setError("Choose the supplier.");
    if (lines.length === 0) return setError("Add at least one item.");
    const bad = lines.find((line) => !(Number(line.qty) > 0) || !(Number(line.cost) >= 0) || line.cost === "");
    if (bad) return setError(`Enter the quantity and cost for ${bad.productName}.`);
    setSaving(true);
    try {
      const items = lines.map((line, index) => {
        const { net: amount, tax } = lineMoney(line);
        const cost = line.costWithTax ? splitIncludedTax(line.cost, line.taxRate).net : Number(line.cost);
        return {
          sNo: index + 1, productId: line.productId, productName: line.productName, hsnCode: line.hsnCode, size: line.size.trim() || null,
          qty: Number(line.qty), cost, ...(line.costWithTax ? { enteredCost: Number(line.cost) } : {}), price: Number(line.price) || 0, amount, taxAmount: tax,
        };
      });
      const res = await api.post("/direct-purchases", {
        companyId: access?.store?.id, companyName: access?.store?.name, supplierId: supplier.id, supplierName: supplier.name,
        invoiceNo: invoiceNo.trim() || null, invoiceDate,
        billValue: round2(totals.value), taxAmount: round2(totals.tax), total: round2(totals.value + totals.tax), items,
      });
      const purchase = res.data?.data;
      setSaved(`${purchase?.purchase_no ? `Purchase ${purchase.purchase_no}` : "The purchase"} is saved. Its goods go into stock once their barcodes are made.`);
      setSavedId(purchase?.id || null);
      setSupplier(null);
      setInvoiceNo("");
      setLines([]);
    } catch (err) {
      setError(apiError(err, "The purchase could not be saved. Check your connection and try again."));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Box>
      <Notice>{error}</Notice>
      <Notice tone="success">{saved}</Notice>
      <Box className="vx-card">
        <Field label="Supplier" required><SupplierPicker value={supplier} onChange={setSupplier} /></Field>
        <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1 }}>
          <Field label="Supplier bill no." hint="Blank uses the purchase number."><TextInput value={invoiceNo} onChange={setInvoiceNo} /></Field>
          <Field label="Bill date"><TextInput type="date" value={invoiceDate} onChange={setInvoiceDate} /></Field>
        </Box>
      </Box>

      <Box className="vx-card">
        <Typography sx={{ fontSize: 13, fontWeight: 800, color: "#0f172a", mb: 1 }}>Items</Typography>
        <ProductSearch onPick={(product) => setLines((rows) => [...rows, lineFrom(product)])} />
        {lines.map((line) => (
          <Box key={line.key} sx={{ borderTop: "1px solid #f1f5f9", mt: 1.25, pt: 1.25 }}>
            <Box sx={{ display: "flex", justifyContent: "space-between", alignItems: "center", mb: 0.75 }}>
              <Typography sx={{ fontSize: 13, fontWeight: 700, color: "#0f172a" }}>{line.productName}</Typography>
              <Box component="button" type="button" aria-label={`Remove ${line.productName}`} onClick={() => setLines((rows) => rows.filter((row) => row.key !== line.key))}
                sx={{ border: 0, bgcolor: "transparent", color: "#ef4444", p: 0.5 }}><Trash2 size={16} /></Box>
            </Box>
            <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1 }}>
              <Field label="Quantity" required><TextInput value={line.qty} onChange={setLine(line.key, "qty")} inputMode="decimal" /></Field>
              <Field label={line.costWithTax ? "Cost price with GST" : "Cost price"} required><TextInput value={line.cost} onChange={setLine(line.key, "cost")} inputMode="decimal" /></Field>
              <Field label="Selling price"><TextInput value={line.price} onChange={setLine(line.key, "price")} inputMode="decimal" /></Field>
              <Field label="Size" hint="Only for products kept by size."><TextInput value={line.size} onChange={setLine(line.key, "size")} /></Field>
            </Box>
          </Box>
        ))}
      </Box>

      {lines.length > 0 && (
        <Box className="vx-card" sx={{ fontSize: 13 }}>
          <Box sx={{ display: "flex", justifyContent: "space-between" }}><span>Quantity</span><strong>{totals.qty}</strong></Box>
          <Box sx={{ display: "flex", justifyContent: "space-between" }}><span>Value</span><strong>{money(totals.value)}</strong></Box>
          <Box sx={{ display: "flex", justifyContent: "space-between" }}><span>GST</span><strong>{money(totals.tax)}</strong></Box>
          <Box sx={{ display: "flex", justifyContent: "space-between", mt: 0.5, fontSize: 15 }}><span>Total</span><strong>{money(totals.value + totals.tax)}</strong></Box>
        </Box>
      )}

      <PrimaryButton busy={saving} onClick={save}>Save purchase</PrimaryButton>
      {saved && savedId && canOpenMobileScreen(access?.screens, "barcodes") ? (
        <Box component="button" type="button" onClick={() => onNavigate?.("barcodes", { kind: "direct", id: savedId })}
          sx={{ mt: 1, width: "100%", border: "1px solid #c7d2fe", bgcolor: "#fff", color: "#4f46e5", borderRadius: "14px", py: 1.25, fontWeight: 700, fontSize: 13 }}>
          Make its barcodes now
        </Box>
      ) : null}
      {saved && onDone ? <Box component="button" type="button" onClick={onDone} sx={{ mt: 1, width: "100%", border: 0, bgcolor: "transparent", color: "#4f46e5", fontWeight: 700, fontSize: 13, py: 1 }}>Back to purchases</Box> : null}
    </Box>
  );
}
