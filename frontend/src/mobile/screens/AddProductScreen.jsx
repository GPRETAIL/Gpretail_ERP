import React, { useEffect, useState } from "react";
import { Box } from "@mui/material";
import api from "@/shared/api/apiClient";
import { Field, TextInput, SelectInput, PrimaryButton, Notice } from "../components/FormBits";
import { apiError } from "../utils/apiError";

const EMPTY = { name: "", hsn_code: "", tax_id: "", selling_price: "", mrp: "", cost_price: "", unit: "PCS", barcode: "" };

/**
 * Add a product from the phone. Name, HSN and tax are required, as on the web form; the code is numbered by the
 * server, and the tax is used for both sales and purchase.
 */
export default function AddProductScreen({ onDone }) {
  const [form, setForm] = useState(EMPTY);
  const [taxes, setTaxes] = useState([]);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [saved, setSaved] = useState("");

  useEffect(() => {
    let live = true;
    api.get("/taxes", { params: { limit: 100 } }).then((res) => {
      const rows = res.data?.data;
      if (live) setTaxes(Array.isArray(rows) ? rows : rows?.data || []);
    }).catch(() => {});
    return () => { live = false; };
  }, []);

  const set = (key) => (value) => setForm((current) => ({ ...current, [key]: value }));

  const save = async () => {
    setError("");
    setSaved("");
    if (!form.name.trim()) return setError("Enter the product name.");
    if (!form.hsn_code.trim()) return setError("Enter the HSN code.");
    if (!form.tax_id) return setError("Choose the tax.");
    if (!(Number(form.selling_price) > 0)) return setError("Enter the selling price.");
    setSaving(true);
    try {
      const selling = Number(form.selling_price);
      const res = await api.post("/products", {
        name: form.name.trim(), hsn_code: form.hsn_code.trim(), sales_tax_id: form.tax_id, purchase_tax_id: form.tax_id,
        selling_price: selling, mrp: Number(form.mrp) || selling, cost_price: Number(form.cost_price) || 0,
        unit: form.unit.trim() || "PCS", ...(form.barcode.trim() ? { barcode: form.barcode.trim() } : {}),
      });
      const product = res.data?.data;
      setSaved(`${form.name.trim()} is saved${product?.code ? ` as ${product.code}` : ""}.`);
      setForm(EMPTY);
    } catch (err) {
      setError(apiError(err, "The product could not be saved. Check your connection and try again."));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Box className="vx-card">
      <Notice>{error}</Notice>
      <Notice tone="success">{saved}</Notice>
      <Field label="Product name" required><TextInput value={form.name} onChange={set("name")} placeholder="e.g. Cotton saree" /></Field>
      <Field label="HSN code" required><TextInput value={form.hsn_code} onChange={set("hsn_code")} inputMode="numeric" /></Field>
      <Field label="Tax" required hint="Used for both selling and buying this product.">
        <SelectInput value={form.tax_id} onChange={set("tax_id")} aria-label="Tax">
          <option value="">Choose tax</option>
          {taxes.map((tax) => <option key={tax.id} value={tax.id}>{tax.name}</option>)}
        </SelectInput>
      </Field>
      <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1 }}>
        <Field label="Selling price" required><TextInput value={form.selling_price} onChange={set("selling_price")} inputMode="decimal" /></Field>
        <Field label="MRP" hint="Blank uses the selling price."><TextInput value={form.mrp} onChange={set("mrp")} inputMode="decimal" /></Field>
        <Field label="Cost price"><TextInput value={form.cost_price} onChange={set("cost_price")} inputMode="decimal" /></Field>
        <Field label="Unit"><TextInput value={form.unit} onChange={set("unit")} /></Field>
      </Box>
      <Field label="Barcode" hint="Leave blank to use the product code."><TextInput value={form.barcode} onChange={set("barcode")} /></Field>
      <PrimaryButton busy={saving} onClick={save}>Save product</PrimaryButton>
      {saved && onDone ? <Box component="button" type="button" onClick={onDone} sx={{ mt: 1, width: "100%", border: 0, bgcolor: "transparent", color: "#4f46e5", fontWeight: 700, fontSize: 13, py: 1 }}>Back to products</Box> : null}
    </Box>
  );
}
