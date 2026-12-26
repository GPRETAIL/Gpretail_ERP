import { useState } from "react";
import { Box, Button, Stack, TextField, Typography } from "@mui/material";
import SearchableSelect from "@/shared/components/SearchableSelect";
import AsyncSearchSelect from "@/shared/components/AsyncSearchSelect";
import { muiFieldSx } from "@/shared/theme/formControlSizes";
import { TYPE } from "@/shared/theme/typeScale";
import { CHARGE_TYPE_DIALOG_OPTIONS } from "@/shared/utils/chargeTypes";

const Field = ({ label, children }) => (
  <Box sx={{ minWidth: 0 }}>
    <Typography component="div" sx={{ mb: 0.5, fontSize: TYPE.label, fontWeight: 600, color: "text.secondary" }}>{label}</Typography>
    {children}
  </Box>
);

/**
 * Changes a tax line that is already on the bill: its tax, value, discount and charge type.
 * Mount it for one line. `rowOf` is the page's own calculation, so the dialog shows the tax the bill will get.
 */
export default function TaxLineDialog({ line, taxOptions, onTaxSearch, rowOf, withDiscount = false, onClose, onSave }) {
  const [draft, setDraft] = useState(line);
  const row = rowOf(draft);
  const set = (key, value) => setDraft((prev) => ({ ...prev, [key]: value }));
  // Another tax brings its own rule for "cost already includes it"; the line keeps its rule while the tax stays.
  const setTax = (value) => setDraft((prev) => (String(prev.taxTypeId) === String(value) ? prev
    : { ...prev, taxTypeId: value, taxInclusive: undefined }));

  const missing = !draft.taxTypeId ? "Select a tax type." : (parseFloat(draft.taxValue) || 0) <= 0 ? "Enter a value greater than 0." : "";
  const save = () => { if (!missing) onSave({ ...draft, taxInclusive: row.taxInclusive }); };
  const saveOnEnter = (event) => {
    if (event.key !== "Enter") return;
    event.preventDefault();
    event.stopPropagation();
    save();
  };

  const taxSelect = { name: "editTaxTypeId", value: draft.taxTypeId, options: taxOptions, placeholder: "Select tax...",
    onChange: (event) => setTax(event.target.value) };

  return (
    <Box sx={{ position: "fixed", inset: 0, zIndex: 50, display: "flex", alignItems: "center", justifyContent: "center", p: 1.5, bgcolor: "rgba(0,0,0,0.4)" }} onClick={onClose}>
      <Box role="dialog" aria-modal="true" aria-label="Edit tax line" onClick={(event) => event.stopPropagation()}
        onKeyDown={(event) => { if (event.key === "Escape") onClose(); }}
        sx={{ width: "100%", maxWidth: 448, borderRadius: "7px", border: "1px solid", borderColor: "divider", bgcolor: "background.paper", boxShadow: 8 }}>
        <Box sx={{ borderBottom: 1, borderColor: "divider", px: 2, py: 1.5 }}>
          <Typography component="h2" sx={{ fontSize: 14, fontWeight: 600, color: "text.primary" }}>Edit tax line</Typography>
        </Box>
        <Box sx={{ p: 2, display: "grid", gridTemplateColumns: { xs: "minmax(0, 1fr)", sm: "repeat(2, minmax(0, 1fr))" }, gap: 1.5 }}>
          <Field label="Tax type">
            {onTaxSearch ? <AsyncSearchSelect {...taxSelect} onAsyncSearch={onTaxSearch} searchPlaceholder="Search tax..." /> : <SearchableSelect {...taxSelect} />}
          </Field>
          <Field label={row.taxInclusive ? "Value (with tax)" : "Value (before tax)"}>
            <TextField type="number" size="small" fullWidth autoFocus sx={muiFieldSx} value={draft.taxValue} onChange={(event) => set("taxValue", event.target.value)}
              onFocus={(event) => event.target.select()} onKeyDown={saveOnEnter} slotProps={{ htmlInput: { min: 0, "aria-label": "Value" } }} />
          </Field>
          {withDiscount && (
            <Field label="Discount">
              <TextField type="number" size="small" fullWidth sx={muiFieldSx} value={draft.taxDiscount} onChange={(event) => set("taxDiscount", event.target.value)}
                onKeyDown={saveOnEnter} slotProps={{ htmlInput: { min: 0, "aria-label": "Discount" } }} />
            </Field>
          )}
          <Field label={`Tax${row.taxPerc ? ` (${row.taxPerc.toFixed(2)}%)` : ""}`}>
            <TextField size="small" fullWidth sx={[muiFieldSx, { "& .MuiInputBase-root": { bgcolor: "action.hover" } }]} value={row.taxAmount.toFixed(2)}
              slotProps={{ htmlInput: { readOnly: true, tabIndex: -1, "aria-label": "Tax" } }} />
          </Field>
          <Box sx={{ gridColumn: "1 / -1" }}>
            <Field label="Charge type (optional label, does not change the amounts)">
              <SearchableSelect name="chargeType" options={CHARGE_TYPE_DIALOG_OPTIONS} value={draft.chargeTypeValue || ""}
                onChange={(event) => set("chargeTypeValue", event.target.value || "")} placeholder="Select type" />
            </Field>
          </Box>
          {missing && <Typography role="status" sx={{ gridColumn: "1 / -1", fontSize: TYPE.small, color: "error.main" }}>{missing}</Typography>}
        </Box>
        <Stack direction="row" spacing={1} sx={{ justifyContent: "flex-end", borderTop: 1, borderColor: "divider", bgcolor: "action.hover", px: 2, py: 1.5 }}>
          <Button type="button" onClick={onClose} className="glass-btn glass-btn-secondary">Cancel</Button>
          <Button type="button" onClick={save} disabled={Boolean(missing)} className="glass-btn glass-btn-primary">Save</Button>
        </Stack>
      </Box>
    </Box>
  );
}
