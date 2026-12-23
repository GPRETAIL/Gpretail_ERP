import { useState } from "react";
import { toast } from "react-toastify";
import { Alert, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Stack, TextField } from "@mui/material";
import api from "@/shared/api/apiClient";
import { messageOf } from "../utils/analyser";

const FIELDS = [
  ["new_days", "New: days since the first bill"],
  ["attention_days", "Needs attention: days without a bill"],
  ["risk_days", "At risk: days without a bill"],
  ["lost_days", "Lost: days without a bill"],
  ["loyal_bills", "Loyal: bills or more"],
  ["champion_bills", "Champions: bills or more"],
  ["champion_spend", "Champions: total spent (₹) or more, 0 for any"],
];

/** This store's own days and bills for the customer groups. */
export default function GroupRulesDialog({ rules, defaults, onClose, onSaved }) {
  const [form, setForm] = useState(rules);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const save = async () => {
    setBusy(true);
    try {
      const { data } = await api.put("/crm/analyser/rules", form);
      toast.success(data.message);
      onSaved();
    } catch (failure) {
      setError(messageOf(failure, "Could not save the rules."));
      setBusy(false);
    }
  };
  return (
    <Dialog open onClose={busy ? undefined : onClose} fullWidth maxWidth="sm">
      <DialogTitle>Group rules for this store</DialogTitle>
      <DialogContent>
        <Stack spacing={2} sx={{ pt: 1 }}>
          <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", sm: "1fr 1fr" }, gap: 2 }}>
            {FIELDS.map(([key, label]) => (
              <TextField key={key} label={label} type="number" value={form[key]} onChange={(event) => setForm((current) => ({ ...current, [key]: event.target.value }))}
                slotProps={{ htmlInput: { min: 0, inputMode: "numeric" } }} />
            ))}
          </Box>
          {error && <Alert severity="error">{error}</Alert>}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button color="inherit" disabled={busy} onClick={() => { setForm(defaults); setError(""); }} sx={{ mr: "auto" }}>Use standard rules</Button>
        <Button color="inherit" disabled={busy} onClick={onClose}>Back</Button>
        <Button variant="contained" disabled={busy} onClick={save}>Save rules</Button>
      </DialogActions>
    </Dialog>
  );
}
