import React, { useMemo, useState } from "react";
import { Box, Typography } from "@mui/material";
import { Plus, Trash2 } from "lucide-react";
import api from "@/shared/api/apiClient";
import { calculatePurchaseInvoiceTotals, withoutIncludedTax } from "@/features/warehouse/purchase-invoice/utils/purchaseInvoiceTotals";
import { canOpenMobileScreen, useMobileAccess } from "../utils/mobileAccessContext";
import { Field, TextInput, SelectInput, PrimaryButton, Notice } from "../components/FormBits";
import { apiError } from "../utils/apiError";
import SupplierPicker from "../components/SupplierPicker";
import LrPicker from "../components/LrPicker";
import useOptions, { taxRate } from "../hooks/useOptions";

const today = () => new Date().toISOString().slice(0, 10);
const round2 = (n) => Math.round(Number(n || 0) * 100) / 100;
const money = (n) => "₹ " + Number(n || 0).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
let lineKey = 0;
const newLine = () => ({ key: ++lineKey, amountOn: "", disPerc: "", taxId: "" });

// The LR's bundle and piece counts start the invoice's, as the web form does.
const lrCounts = (entry) => ({
  bundles: String(entry?.packages_count || entry?.master_details?.no_of_bundles || ""), pieces: String(entry?.master_details?.no_of_pieces || entry?.no_of_pieces || ""),
});

const supplierOf = (entry) => {
  const id = entry?.supplier?.id || entry?.supplier_id || entry?.master_details?.supplier_id;
  return id ? { id, name: entry?.supplier?.name || entry?.supplier_name || entry?.master_details?.supplier_name || "" } : null;
};

/**
 * The supplier's invoice for an LR, as on the web Invoice Entry: the bill's amounts with discount and tax. It adds no
 * stock; the goods are received in Inventory Entry.
 */
export default function InvoiceEntryScreen({ record, onNavigate }) {
  const access = useMobileAccess();
  const taxes = useOptions("/taxes", { limit: 100 });
  const [lr, setLr] = useState(record?.id ? record : null);
  const [supplier, setSupplier] = useState(supplierOf(record));
  const [form, setForm] = useState({ invoiceNo: record?.master_details?.invoice_no || record?.invoice_no || "", invoiceDate: today(), entryDate: today(), billValue: "", ...lrCounts(record?.id ? record : null) });
  const [lines, setLines] = useState([newLine()]);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [saved, setSaved] = useState(null);
  const set = (field) => (value) => setForm((f) => ({ ...f, [field]: value }));
  const setLine = (key, field) => (value) => setLines((rows) => rows.map((row) => (row.key === key ? { ...row, [field]: value } : row)));

  const pickLr = (entry) => {
    setLr(entry);
    if (entry) {
      if (!supplier) setSupplier(supplierOf(entry));
      const counts = lrCounts(entry);
      setForm((f) => ({ ...f, bundles: f.bundles || counts.bundles, pieces: f.pieces || counts.pieces }));
    }
  };

  // Each line's discount and tax, worked out as the web form does.
  const items = useMemo(() => lines.map((line) => {
    const amountOn = Number(line.amountOn || 0);
    const disPerc = Number(line.disPerc || 0);
    const discount = round2(amountOn * (disPerc / 100));
    const tax = taxes.find((t) => String(t.id) === String(line.taxId));
    const taxPerc = tax ? taxRate(tax) : 0;
    const afterDiscount = Math.max(0, amountOn - discount);
    const taxInPrice = Boolean(tax?.purchase_cost_includes_tax);
    return withoutIncludedTax({ ...line, type: "Amount", amountOn, disPerc, discount, taxPerc, taxInPrice, netAmount: round2(afterDiscount + (afterDiscount * taxPerc) / 100) });
  }), [lines, taxes]);
  const totals = useMemo(() => calculatePurchaseInvoiceTotals(items, 0, 0), [items]);

  const save = async () => {
    setError("");
    if (!lr) return setError("Choose the LR this invoice came with.");
    if (!supplier) return setError("Choose the supplier.");
    if (!form.invoiceNo.trim()) return setError("Enter the invoice number.");
    if (!items.some((item) => item.amountOn > 0)) return setError("Enter the invoice amount.");
    setSaving(true);
    try {
      const res = await api.post("/invoices", {
        transportEntryId: lr.id, companyId: access?.store?.id, companyName: access?.store?.name,
        supplierId: supplier.id, supplierName: supplier.name, invoiceNo: form.invoiceNo.trim(), invoiceDate: form.invoiceDate, entryDate: form.entryDate,
        lrNo: lr.lr_no || null, lrEntryNo: lr.master_details?.lr_entry_no || null,
        billValue: Number(form.billValue || totals.netAmount), pieces: Number(form.pieces || 0), bundles: Number(form.bundles || 0),
        baseAmount: totals.baseAmount, discount: totals.discount, pcsDiscount: 0, taxCharges: totals.taxCharges, grossAmount: totals.grossAmount, rounding: 0, netAmount: totals.netAmount,
        items: items.filter((item) => item.amountOn > 0).map((item) => ({
          type: item.type, amountOn: item.amountOn, disPerc: item.disPerc, discount: item.discount, taxId: item.taxId || null, taxPerc: item.taxPerc, taxInPrice: item.taxInPrice, netAmount: item.netAmount,
        })),
      });
      setSaved({ invoice: res.data?.data || {}, lr });
    } catch (err) {
      setError(apiError(err, "The invoice could not be saved. Try again."));
    } finally {
      setSaving(false);
    }
  };

  if (saved) {
    const canReceive = canOpenMobileScreen(access?.screens, "inventory_entry");
    return (
      <Box sx={{ p: 2 }}>
        <Notice tone="success">Invoice {saved.invoice.invoice_no || form.invoiceNo} is saved against LR {saved.lr.lr_no}. Its goods go into stock in Inventory Entry.</Notice>
        {canReceive ? <PrimaryButton onClick={() => onNavigate?.("inventory_entry", { ...saved.lr, invoice: saved.invoice })}>Receive its goods</PrimaryButton> : null}
      </Box>
    );
  }

  return (
    <Box sx={{ p: 2, pb: 12 }}>
      <Notice>{error}</Notice>
      <Field label="LR" required><LrPicker value={lr} onChange={pickLr} /></Field>
      <Field label="Supplier" required><SupplierPicker value={supplier} onChange={setSupplier} /></Field>
      <Field label="Invoice number" required><TextInput value={form.invoiceNo} onChange={set("invoiceNo")} aria-label="Invoice number" /></Field>
      <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1 }}>
        <Field label="Invoice date"><TextInput type="date" value={form.invoiceDate} onChange={set("invoiceDate")} aria-label="Invoice date" /></Field>
        <Field label="Entry date"><TextInput type="date" value={form.entryDate} onChange={set("entryDate")} aria-label="Entry date" /></Field>
        <Field label="Pieces"><TextInput inputMode="numeric" value={form.pieces} onChange={set("pieces")} aria-label="Pieces" /></Field>
        <Field label="Bundles"><TextInput inputMode="numeric" value={form.bundles} onChange={set("bundles")} aria-label="Bundles" /></Field>
      </Box>

      <Typography sx={{ fontSize: 13, fontWeight: 800, color: "#0f172a", mt: 1, mb: 1 }}>Amounts</Typography>
      {lines.map((line, index) => (
        <Box key={line.key} sx={{ border: "1px solid #e2e8f0", borderRadius: "14px", p: 1.25, mb: 1 }}>
          <Box sx={{ display: "grid", gridTemplateColumns: "1.3fr 0.7fr", gap: 1 }}>
            <Field label={items[index]?.taxInPrice ? "Amount with tax (₹)" : "Amount before tax (₹)"}><TextInput inputMode="decimal" value={line.amountOn} onChange={setLine(line.key, "amountOn")} aria-label={`Amount ${index + 1}`} /></Field>
            <Field label="Discount %"><TextInput inputMode="decimal" value={line.disPerc} onChange={setLine(line.key, "disPerc")} aria-label={`Discount ${index + 1}`} /></Field>
          </Box>
          <Field label="Tax">
            <SelectInput value={line.taxId} onChange={setLine(line.key, "taxId")} aria-label={`Tax ${index + 1}`}>
              <option value="">No tax</option>
              {taxes.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
            </SelectInput>
          </Field>
          <Box sx={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>
            <Typography sx={{ fontSize: 12, color: "#475569" }}>Line total {money(items[index].netAmount)}</Typography>
            {lines.length > 1 ? (
              <Box component="button" type="button" aria-label={`Remove amount ${index + 1}`} onClick={() => setLines((rows) => rows.filter((row) => row.key !== line.key))} sx={{ border: 0, bgcolor: "transparent", color: "#dc2626" }}><Trash2 size={16} /></Box>
            ) : null}
          </Box>
        </Box>
      ))}
      <Box component="button" type="button" onClick={() => setLines((rows) => [...rows, newLine()])}
        sx={{ display: "flex", alignItems: "center", gap: 0.5, border: 0, bgcolor: "transparent", color: "#4f46e5", fontWeight: 700, fontSize: 12.5, mb: 1.5 }}>
        <Plus size={16} /> Add an amount at another tax rate
      </Box>

      <Box sx={{ bgcolor: "#f8fafc", borderRadius: "14px", p: 1.5, mb: 1.5 }}>
        {[["Amount", totals.baseAmount], ["Discount", totals.discount], ["Tax", totals.taxCharges]].map(([label, value]) => (
          <Box key={label} sx={{ display: "flex", justifyContent: "space-between", fontSize: 12.5, color: "#475569", mb: 0.5 }}><span>{label}</span><span>{money(value)}</span></Box>
        ))}
        <Box sx={{ display: "flex", justifyContent: "space-between", fontSize: 14, fontWeight: 800, color: "#0f172a" }}><span>Invoice total</span><span>{money(totals.netAmount)}</span></Box>
      </Box>
      <Field label="Bill value on the invoice (₹)" hint="Leave blank to use the total above."><TextInput inputMode="decimal" value={form.billValue} onChange={set("billValue")} aria-label="Bill value" /></Field>
      <PrimaryButton busy={saving} onClick={save}>Save invoice</PrimaryButton>
    </Box>
  );
}
