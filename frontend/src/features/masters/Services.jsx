import React, { useCallback, useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import { toast } from "react-toastify";
import { PlusCircle, Pencil, Trash2 } from "lucide-react";
import {
  Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, IconButton, MenuItem, Stack,
  Table, TableBody, TableCell, TableHead, TableRow, TextField, Typography,
} from "@mui/material";
import api from "@/shared/api/apiClient";
import PageHeader from "@/shared/components/PageHeader";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import ConfirmDialog from "@/shared/components/ConfirmDialog";
import InfoHint from "@/shared/components/InfoHint";

const EMPTY = { name: "", code: "", selling_price: "", tax_id: "", hsn_code: "", description: "" };
const money = (value) => Number(value || 0).toFixed(2);
const errorText = (err, fallback) => {
  const errors = err.response?.data?.errors;
  return (errors && Object.values(errors).flat()[0]) || err.response?.data?.message || fallback;
};

/** Services: work a shop charges for, like stitching or alteration. Billed like items, with no stock. */
export default function Services() {
  const navigate = useNavigate();
  const [rows, setRows] = useState([]);
  const [loading, setLoading] = useState(true);
  const [taxes, setTaxes] = useState([]);
  const [form, setForm] = useState(null);
  const [saving, setSaving] = useState(false);
  const [removing, setRemoving] = useState(null);

  const load = useCallback(async () => {
    try {
      const res = await api.get("/services", { params: { include_inactive: 1 } });
      setRows(res.data?.data || []);
    } catch (err) {
      toast.error(errorText(err, "Could not load services."));
    } finally {
      setLoading(false);
    }
  }, []);
  useEffect(() => {
    const timer = setTimeout(load, 0);
    api.get("/taxes", { params: { limit: 200 } }).then((res) => setTaxes(res.data?.data || [])).catch(() => {});
    return () => clearTimeout(timer);
  }, [load]);

  const save = async () => {
    setSaving(true);
    const body = { ...form, selling_price: Number(form.selling_price || 0), tax_id: form.tax_id || null };
    try {
      if (form.id) await api.put(`/services/${form.id}`, body);
      else await api.post("/services", body);
      toast.success(form.id ? "Service saved." : "Service added.");
      setForm(null);
      await load();
    } catch (err) {
      toast.error(errorText(err, "Could not save the service."));
    } finally {
      setSaving(false);
    }
  };

  const remove = async () => {
    const row = removing;
    setRemoving(null);
    try {
      const res = await api.delete(`/services/${row.id}`);
      toast.success(res.data?.message || "Service deleted.");
      await load();
    } catch (err) {
      toast.error(errorText(err, "Could not delete the service."));
    }
  };

  const set = (key) => (event) => setForm((prev) => ({ ...prev, [key]: event.target.value }));

  return (
    <Box sx={{ p: 2 }}>
      <PageHeader
        title={(
          <Box sx={{ display: "flex", alignItems: "center" }}>
            <Breadcrumbs items={[{ label: "Master", onClick: () => navigate("/masters") }, { label: "Product", onClick: () => navigate("/masters/product") }, { label: "Services" }]} />
            <InfoHint label="About Services">
              Services are work you charge for, such as stitching, alteration or repair. They are billed on POS Sales, Touch Sales, POS Old and the mobile app like any item, but have no stock: selling or returning one never changes stock. Enter the SAC code where an item would have an HSN code.
            </InfoHint>
          </Box>
        )}
        onBack={() => navigate(-1)}
        actions={<Button onClick={() => setForm(EMPTY)} className="topbar-action-btn topbar-action-new" startIcon={<PlusCircle size={12} />} size="small">New</Button>}
      />
      <Table size="small" sx={{ bgcolor: "background.paper", mt: 1.5 }}>
        <TableHead>
          <TableRow>
            <TableCell>Code</TableCell><TableCell>Service</TableCell><TableCell align="right">Price</TableCell>
            <TableCell>Tax</TableCell><TableCell>SAC</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell>
          </TableRow>
        </TableHead>
        <TableBody>
          {!loading && rows.length === 0 && (
            <TableRow><TableCell colSpan={7} sx={{ textAlign: "center", color: "text.secondary", py: 4 }}>No services yet. Add one with New.</TableCell></TableRow>
          )}
          {rows.map((row) => (
            <TableRow key={row.id}>
              <TableCell>{row.code}</TableCell>
              <TableCell>{row.name}</TableCell>
              <TableCell align="right">{money(row.selling_price)}</TableCell>
              <TableCell>{row.tax_name || "—"}</TableCell>
              <TableCell>{row.hsn_code || "—"}</TableCell>
              <TableCell>{row.is_active ? "Active" : "Off"}</TableCell>
              <TableCell align="right">
                <IconButton size="small" aria-label={`Edit ${row.name}`} onClick={() => setForm({ ...EMPTY, ...row, tax_id: row.tax_id || "", hsn_code: row.hsn_code || "", description: row.description || "" })}><Pencil size={14} /></IconButton>
                <IconButton size="small" aria-label={`Delete ${row.name}`} onClick={() => setRemoving(row)}><Trash2 size={14} /></IconButton>
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>

      <Dialog open={Boolean(form)} onClose={() => !saving && setForm(null)} fullWidth maxWidth="xs">
        <DialogTitle>{form?.id ? "Edit service" : "New service"}</DialogTitle>
        <DialogContent>
          {form && (
            <Stack spacing={1.5} sx={{ mt: 1 }}>
              <TextField label="Service name" value={form.name} onChange={set("name")} required autoFocus size="small" />
              <TextField label="Code" value={form.code} onChange={set("code")} size="small" helperText={form.id ? "" : "Leave blank to number it automatically (SRV-0001)."} />
              <TextField label="Price" type="number" value={form.selling_price} onChange={set("selling_price")} required size="small" slotProps={{ htmlInput: { min: 0, step: "0.01" } }} />
              <TextField select label="Tax" value={form.tax_id} onChange={set("tax_id")} size="small">
                <MenuItem value="">No tax</MenuItem>
                {taxes.map((tax) => <MenuItem key={tax.id} value={tax.id}>{tax.name}</MenuItem>)}
              </TextField>
              <TextField label="SAC code" value={form.hsn_code} onChange={set("hsn_code")} size="small" />
              <TextField label="Description" value={form.description} onChange={set("description")} size="small" multiline minRows={2} />
              {form.id && (
                <TextField select label="Status" value={form.is_active === false ? "0" : "1"} onChange={(e) => setForm((prev) => ({ ...prev, is_active: e.target.value === "1" }))} size="small">
                  <MenuItem value="1">Active</MenuItem>
                  <MenuItem value="0">Off (not offered on bills)</MenuItem>
                </TextField>
              )}
            </Stack>
          )}
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setForm(null)} disabled={saving}>Cancel</Button>
          <Button variant="contained" onClick={save} disabled={saving || !form?.name?.trim() || form?.selling_price === ""}>Save</Button>
        </DialogActions>
      </Dialog>

      <ConfirmDialog
        open={Boolean(removing)}
        message={`Delete ${removing?.name || "this service"}? A service already on bills is switched off instead, so old bills keep it.`}
        onConfirm={remove}
        onCancel={() => setRemoving(null)}
      />
    </Box>
  );
}
