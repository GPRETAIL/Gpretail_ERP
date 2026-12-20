import React, { useCallback, useEffect, useState } from "react";
import { Box, Typography } from "@mui/material";
import { Phone, Briefcase, MapPin, Settings2, Store as StoreIcon, Copy, Pencil, Lock, X } from "lucide-react";
import api from "@/shared/api/apiClient";
import { canOpenMobileScreen, useMobileAccess } from "../utils/mobileAccessContext";
import { Field, TextInput, PrimaryButton, Notice } from "../components/FormBits";
import { apiError } from "../utils/apiError";

// The fields this screen shows and can edit, in the order of the edit sheet. Which ones a store may change comes from
// the server (locked_fields): a store set up in Vynerix Admin keeps its name, GSTIN, phone and address there.
const FIELDS = [
  { key: "name", label: "Business name" },
  { key: "reg_name", label: "Registered name" },
  { key: "contact_person", label: "Owner / contact person" },
  { key: "phone", label: "Mobile number", inputMode: "tel" },
  { key: "email", label: "Email", inputMode: "email" },
  { key: "gstin", label: "GSTIN" },
  { key: "tan_pan", label: "PAN number" },
  { key: "address", label: "Address" },
  { key: "city", label: "City" },
  { key: "pincode", label: "Pincode", inputMode: "numeric" },
  { key: "state", label: "State" },
  { key: "country", label: "Country" },
];

const initials = (name) => String(name || "").split(/\s+/).filter(Boolean).slice(0, 2).map((word) => word[0].toUpperCase()).join("") || "—";

function Section({ icon: Icon, title, children }) {
  return (
    <Box className="vx-card">
      <Box sx={{ display: "flex", alignItems: "center", gap: 1, pb: 1, mb: 1.25, borderBottom: "1px solid #f1f5f9" }}>
        <Icon size={18} color="#4f46e5" />
        <Typography sx={{ fontSize: 14, fontWeight: 800, color: "#0f172a" }}>{title}</Typography>
      </Box>
      <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1.5 }}>{children}</Box>
    </Box>
  );
}

function Item({ label, value, wide, editable, locked, onAdd }) {
  return (
    <Box sx={{ gridColumn: wide ? "1 / -1" : undefined, minWidth: 0 }}>
      <Typography sx={{ fontSize: 10.5, fontWeight: 700, color: "#94a3b8", textTransform: "uppercase", letterSpacing: 0.3 }}>{label}</Typography>
      <Box sx={{ display: "flex", alignItems: "center", gap: 0.75, mt: 0.25, flexWrap: "wrap" }}>
        <Typography sx={{ fontSize: 13.5, fontWeight: 700, color: value ? "#0f172a" : "#94a3b8", wordBreak: "break-word" }}>{value || "N/A"}</Typography>
        {!value && editable ? (
          <Box component="button" type="button" onClick={onAdd} aria-label={`Add ${label}`}
            sx={{ border: 0, bgcolor: "#eef2ff", color: "#4f46e5", borderRadius: "8px", px: 1, py: 0.25, fontSize: 11.5, fontWeight: 700 }}>Add</Box>
        ) : null}
        {locked ? <Lock size={12} color="#94a3b8" aria-label="Set by your Vynerix provider" /> : null}
      </Box>
    </Box>
  );
}

/** The store's business profile. Fields the web lets this user change can be edited here; locked ones show a lock. */
export default function BusinessProfileScreen() {
  const access = useMobileAccess();
  const storeId = access?.store?.id;
  const canEdit = canOpenMobileScreen(access?.screens, "business_profile_edit");
  const [store, setStore] = useState(null);
  const [error, setError] = useState("");
  const [editing, setEditing] = useState(false);
  const [form, setForm] = useState({});
  const [saving, setSaving] = useState(false);
  const [copied, setCopied] = useState(false);

  const load = useCallback(() => {
    if (!storeId) return;
    api.get(`/companies/${storeId}`).then((res) => setStore(res.data?.data || null))
      .catch((err) => setError(apiError(err, "The business profile could not be loaded.")));
  }, [storeId]);
  useEffect(load, [load]);

  const locked = new Set(store?.locked_fields || []);
  const editable = (key) => canEdit && !locked.has(key);
  const editableFields = FIELDS.filter((field) => editable(field.key));

  const openEdit = () => {
    setError("");
    setForm(Object.fromEntries(editableFields.map((field) => [field.key, store?.[field.key] ?? ""])));
    setEditing(true);
  };

  const save = async () => {
    setError("");
    if ("name" in form && !String(form.name).trim()) return setError("Enter the business name.");
    setSaving(true);
    try {
      const res = await api.put(`/companies/${storeId}`, form);
      setStore(res.data?.data || store);
      setEditing(false);
    } catch (err) {
      setError(apiError(err, "The changes could not be saved. Check your connection and try again."));
    } finally {
      setSaving(false);
    }
  };

  const copyCode = async () => {
    try {
      await navigator.clipboard?.writeText(store?.code || "");
      setCopied(true);
      setTimeout(() => setCopied(false), 1500);
    } catch { /* copying is a convenience; nothing to report */ }
  };

  if (!store) {
    return <Box className="vx-card"><Notice>{error}</Notice>{error ? null : <Typography sx={{ fontSize: 13, color: "#94a3b8" }}>Loading...</Typography>}</Box>;
  }

  const item = (key, label, wide) => <Item key={key} label={label} wide={wide} value={store[key]} editable={editable(key)} locked={canEdit && locked.has(key)} onAdd={openEdit} />;

  return (
    <Box sx={{ display: "flex", flexDirection: "column", gap: 0 }}>
      <Notice>{error}</Notice>
      <Box className="vx-card" sx={{ display: "flex", gap: 1.5, alignItems: "center" }}>
        <Box sx={{ width: 64, height: 64, borderRadius: "50%", bgcolor: "#4f46e5", color: "#fff", display: "grid", placeItems: "center", fontSize: 22, fontWeight: 900, flexShrink: 0 }}>{initials(store.name)}</Box>
        <Box sx={{ minWidth: 0, flex: 1 }}>
          <Typography sx={{ fontSize: 17, fontWeight: 900, color: "#0f172a", lineHeight: 1.2 }}>{store.name}</Typography>
          {store.contact_person ? <Typography sx={{ fontSize: 12.5, color: "#475569", mt: 0.25 }}>{store.contact_person}</Typography> : null}
          <Typography sx={{ fontSize: 11.5, fontWeight: 700, color: store.is_active ? "#047857" : "#b91c1c", mt: 0.25 }}>{store.is_active ? "Active" : "Inactive"}</Typography>
        </Box>
        {canEdit && editableFields.length > 0 ? (
          <Box component="button" type="button" onClick={openEdit}
            sx={{ border: 0, bgcolor: "#4f46e5", color: "#fff", borderRadius: "12px", px: 1.5, py: 1, fontSize: 12.5, fontWeight: 800, display: "inline-flex", gap: 0.75, alignItems: "center", flexShrink: 0 }}>
            <Pencil size={15} /> Edit
          </Box>
        ) : null}
      </Box>

      <Box className="vx-card" sx={{ display: "flex", alignItems: "center", gap: 1.5, bgcolor: "#eef2ff !important", border: "1px solid #c7d2fe" }}>
        <StoreIcon size={22} color="#4f46e5" />
        <Box sx={{ flex: 1 }}>
          <Typography sx={{ fontSize: 10.5, fontWeight: 700, color: "#6366f1", textTransform: "uppercase" }}>Store code</Typography>
          <Typography sx={{ fontSize: 20, fontWeight: 900, color: "#4338ca", letterSpacing: 1 }}>{store.code || "—"}</Typography>
        </Box>
        <Box component="button" type="button" onClick={copyCode} sx={{ border: "1px solid #c7d2fe", bgcolor: "#fff", color: "#4f46e5", borderRadius: "12px", px: 1.25, py: 0.75, fontSize: 12.5, fontWeight: 800, display: "inline-flex", gap: 0.5, alignItems: "center" }}>
          <Copy size={14} /> {copied ? "Copied" : "Copy"}
        </Box>
      </Box>

      <Section icon={Phone} title="Contact details">{item("phone", "Mobile number")}{item("email", "Email")}{item("contact_person", "Owner / contact person", true)}</Section>
      <Section icon={Briefcase} title="Business details">{item("gstin", "GSTIN")}{item("tan_pan", "PAN number")}{item("reg_name", "Registered name", true)}</Section>
      <Section icon={MapPin} title="Address">{item("address", "Address", true)}{item("city", "City")}{item("pincode", "Pincode")}{item("state", "State")}{item("country", "Country")}</Section>
      <Section icon={Settings2} title="Other">
        <Item label="Currency" value="INR" />
        <Item label="Status" value={store.is_active ? "Active" : "Inactive"} />
      </Section>
      {canEdit && locked.size > 0 ? (
        <Typography sx={{ fontSize: 11.5, color: "#64748b", px: 0.5, display: "flex", gap: 0.5, alignItems: "center" }}>
          <Lock size={12} /> Fields with a lock are set by your Vynerix provider. Ask them to change these.
        </Typography>
      ) : null}

      {editing && (
        <Box role="dialog" aria-label="Edit business profile" sx={{ position: "fixed", inset: 0, zIndex: 1300, bgcolor: "rgba(15,23,42,0.45)", display: "flex", alignItems: "flex-end" }}>
          <Box sx={{ width: "100%", maxHeight: "88vh", overflowY: "auto", bgcolor: "#fff", borderRadius: "20px 20px 0 0", p: 2, pb: 3 }}>
            <Box sx={{ display: "flex", justifyContent: "space-between", alignItems: "center", mb: 1.5 }}>
              <Typography sx={{ fontSize: 15, fontWeight: 800 }}>Edit business profile</Typography>
              <Box component="button" type="button" aria-label="Close" onClick={() => setEditing(false)} sx={{ border: 0, bgcolor: "transparent" }}><X size={20} /></Box>
            </Box>
            <Notice>{error}</Notice>
            {editableFields.map((field) => (
              <Field key={field.key} label={field.label}>
                <TextInput value={form[field.key]} inputMode={field.inputMode} aria-label={field.label} onChange={(value) => setForm((f) => ({ ...f, [field.key]: value }))} />
              </Field>
            ))}
            <PrimaryButton busy={saving} onClick={save}>Save changes</PrimaryButton>
          </Box>
        </Box>
      )}
    </Box>
  );
}
