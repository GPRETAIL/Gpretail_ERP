import { useState } from "react";
import { Alert, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, Stack, TextField, Typography } from "@mui/material";
import api from "@/shared/api/apiClient";
import { ENGINES } from "../utils/engines";

/** AI Purchase Invoice > AI service (admins): the keys of the services that read the bills. Saved keys are never shown again. */
export default function EngineSettingsDialog({ config, onClose, onSaved }) {
  const [keys, setKeys] = useState({});
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  const save = async (changes) => {
    setSaving(true);
    setError("");
    try {
      await api.post("/v1/invoice-ai/engine-config", changes);
      setKeys({});
      await onSaved();
    } catch (err) {
      setError(err.response?.data?.message || "The key was not saved. Try again.");
    } finally {
      setSaving(false);
    }
  };
  const typed = Object.fromEntries(Object.entries(keys).filter(([, key]) => key.trim()));

  return (
    <Dialog open onClose={onClose} maxWidth="sm" fullWidth aria-labelledby="engine-title">
      <DialogTitle id="engine-title">AI service that reads the bills</DialogTitle>
      <DialogContent>
        <Typography sx={{ fontSize: 13, color: "text.secondary", mb: 2 }}>
          One key is enough. With more than one, the first in this list reads the bill, and the next takes over when it cannot. The photo of the bill is sent to that service. The keys are used for every store on this server.
        </Typography>
        {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
        <Stack spacing={2}>
          {ENGINES.map(({ id, name, field, hint }) => {
            const saved = config?.[id]?.configured;
            return (
              <Box key={id}>
                <Stack direction="row" spacing={1} sx={{ alignItems: "center", mb: 0.75 }}>
                  <Typography sx={{ fontSize: 13.5, fontWeight: 700 }}>{name}</Typography>
                  {saved && <Chip size="small" color="success" variant="outlined" label={config.active_engine === id ? "Reads the bills" : "Key saved"} />}
                </Stack>
                <Stack direction="row" spacing={1} sx={{ alignItems: "flex-start" }}>
                  <TextField size="small" fullWidth type="password" autoComplete="new-password" label={`${name} key`} value={keys[field] || ""} helperText={hint}
                    placeholder={saved ? config[id].masked_key : "Not set"} onChange={(e) => setKeys((prev) => ({ ...prev, [field]: e.target.value }))} />
                  {saved && <Button color="error" disabled={saving} onClick={() => save({ [field]: "" })} aria-label={`Remove the ${name} key`}>Remove</Button>}
                </Stack>
              </Box>
            );
          })}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose}>Close</Button>
        <Button variant="contained" disabled={saving || !Object.keys(typed).length} onClick={() => save(typed)}>{saving ? "Saving…" : "Save key"}</Button>
      </DialogActions>
    </Dialog>
  );
}
