import React, { useState } from "react";
import { Box, Typography } from "@mui/material";
import { Camera } from "lucide-react";
import api from "@/shared/api/apiClient";
import { canOpenMobileScreen, useMobileAccess } from "../utils/mobileAccessContext";
import { Field, TextInput, SelectInput, PrimaryButton, Notice } from "../components/FormBits";
import { apiError } from "../utils/apiError";
import SupplierPicker from "../components/SupplierPicker";
import useOptions from "../hooks/useOptions";

const today = () => new Date().toISOString().slice(0, 10);
const EMPTY = { lrNo: "", lrDate: today(), receivedDate: today(), transportId: "", noOfBundles: "", noOfPieces: "", goodsValue: "", actualWgt: "", freight: "", invoiceNo: "", remark: "" };
const number = (value) => (value === "" ? 0 : Number(value));

/**
 * The first step of the LR workflow from the phone: the lorry receipt for goods on their way. Saved like the web
 * LR Entry; a blank LR number is numbered by the server. A photo of the LR copy is attached when one is taken.
 */
export default function LrEntryScreen({ onNavigate }) {
  const access = useMobileAccess();
  const transports = useOptions("/transports", { all: 1 });
  const [form, setForm] = useState(EMPTY);
  const [supplier, setSupplier] = useState(null);
  const [photo, setPhoto] = useState(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [saved, setSaved] = useState(null);
  const set = (field) => (value) => setForm((f) => ({ ...f, [field]: value }));

  const save = async () => {
    setError("");
    if (!supplier) return setError("Choose the supplier.");
    if (!(number(form.noOfBundles) > 0)) return setError("Enter the number of bundles.");
    setSaving(true);
    try {
      const transport = transports.find((t) => String(t.id) === String(form.transportId));
      const res = await api.post("/transport-entries", {
        companyId: access?.store?.id, companyName: access?.store?.name,
        supplierId: supplier.id, supplierName: supplier.name, transportId: form.transportId || null, transportName: transport?.name || "",
        lrNo: form.lrNo.trim() || null, lrDate: form.lrDate, receivedDate: form.receivedDate,
        noOfBundles: number(form.noOfBundles), noOfPieces: number(form.noOfPieces), goodsValue: number(form.goodsValue), actualWgt: number(form.actualWgt),
        freightCharge: number(form.freight) > 0, freightChargeAmount: number(form.freight), invoiceNo: form.invoiceNo.trim() || null, remark: form.remark.trim() || null,
      });
      const entry = res.data?.data || {};
      let photoNote = "";
      if (photo && entry.id) {
        const fd = new FormData();
        fd.append("files", photo);
        fd.append("file_type", "Other");
        try {
          await api.post(`/transport-entries/${entry.id}/attachments`, fd, { headers: { "Content-Type": "multipart/form-data" } });
        } catch {
          photoNote = " The photo was not attached. Add it from the web LR Entry.";
        }
      }
      setSaved({ entry: { ...entry, supplier: entry.supplier || supplier }, note: photoNote });
      setForm({ ...EMPTY, lrDate: today(), receivedDate: today() });
      setSupplier(null);
      setPhoto(null);
    } catch (err) {
      setError(apiError(err, "The LR could not be saved. Try again."));
    } finally {
      setSaving(false);
    }
  };

  if (saved) {
    const canInvoice = canOpenMobileScreen(access?.screens, "invoice_entry");
    return (
      <Box sx={{ p: 2 }}>
        <Notice tone="success">LR {saved.entry.lr_no} is saved.{saved.note}</Notice>
        {canInvoice ? <PrimaryButton onClick={() => onNavigate?.("invoice_entry", saved.entry)}>Enter its invoice</PrimaryButton> : null}
        <Box component="button" type="button" onClick={() => setSaved(null)} sx={{ width: "100%", mt: 1, border: "1px solid #c7d2fe", bgcolor: "#fff", color: "#4f46e5", borderRadius: "14px", py: 1.25, fontWeight: 700, fontSize: 13 }}>
          Add another LR
        </Box>
      </Box>
    );
  }

  return (
    <Box sx={{ p: 2, pb: 12 }}>
      <Notice>{error}</Notice>
      <Field label="Supplier" required><SupplierPicker value={supplier} onChange={setSupplier} /></Field>
      <Field label="LR number" hint="Leave blank to number it automatically."><TextInput value={form.lrNo} onChange={set("lrNo")} aria-label="LR number" /></Field>
      <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1 }}>
        <Field label="LR date"><TextInput type="date" value={form.lrDate} onChange={set("lrDate")} aria-label="LR date" /></Field>
        <Field label="Received on"><TextInput type="date" value={form.receivedDate} onChange={set("receivedDate")} aria-label="Received on" /></Field>
      </Box>
      <Field label="Transport">
        <SelectInput value={form.transportId} onChange={set("transportId")} aria-label="Transport">
          <option value="">Choose transport</option>
          {transports.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </SelectInput>
      </Field>
      <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1 }}>
        <Field label="Bundles" required><TextInput inputMode="numeric" value={form.noOfBundles} onChange={set("noOfBundles")} aria-label="Bundles" /></Field>
        <Field label="Pieces"><TextInput inputMode="numeric" value={form.noOfPieces} onChange={set("noOfPieces")} aria-label="Pieces" /></Field>
        <Field label="Goods value (₹)"><TextInput inputMode="decimal" value={form.goodsValue} onChange={set("goodsValue")} aria-label="Goods value" /></Field>
        <Field label="Weight (kg)"><TextInput inputMode="decimal" value={form.actualWgt} onChange={set("actualWgt")} aria-label="Weight" /></Field>
        <Field label="Freight paid (₹)"><TextInput inputMode="decimal" value={form.freight} onChange={set("freight")} aria-label="Freight paid" /></Field>
        <Field label="Supplier bill no."><TextInput value={form.invoiceNo} onChange={set("invoiceNo")} aria-label="Supplier bill no." /></Field>
      </Box>
      <Field label="Remark"><TextInput value={form.remark} onChange={set("remark")} aria-label="Remark" /></Field>
      <Box component="label" sx={{ display: "flex", alignItems: "center", gap: 1, border: "1px dashed #a5b4fc", borderRadius: "12px", p: 1.25, mb: 1.5, color: "#4f46e5", fontSize: 13, fontWeight: 700 }}>
        <Camera size={18} />
        <Typography component="span" sx={{ fontSize: 13, fontWeight: 700, flex: 1 }}>{photo ? photo.name : "Photo of the LR copy (optional)"}</Typography>
        <input data-testid="lr-photo" type="file" accept="image/*,application/pdf" capture="environment" hidden onChange={(e) => setPhoto(e.target.files?.[0] || null)} />
      </Box>
      <PrimaryButton busy={saving} onClick={save}>Save LR</PrimaryButton>
    </Box>
  );
}
