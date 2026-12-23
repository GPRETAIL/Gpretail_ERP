import { useCallback, useEffect, useRef, useState } from "react";
import { toast } from "react-toastify";
import { Alert, Box, Button, Chip, Dialog, DialogContent, DialogTitle, LinearProgress, Paper, Stack, TextField, Typography } from "@mui/material";
import { Camera, CheckCheck, Undo2 } from "lucide-react";
import api from "@/shared/api/apiClient";
import ConfirmDialog from "@/shared/components/ConfirmDialog";
import useCountQueue from "@/features/store/hooks/useCountQueue";
import { itemLabel, messageOf, qty } from "@/features/store/utils/stockAudit";
import CameraScan from "./CameraScan";

/** Scan, see the item and its count, scan the next. Nothing here changes stock. */
export default function StockAuditCount({ audit, onReload, onFinished }) {
  const [code, setCode] = useState("");
  const [quantity, setQuantity] = useState("1");
  const [last, setLast] = useState(null); // { ok, text, detail, warning }
  const [choice, setChoice] = useState(null);
  const [camera, setCamera] = useState(false);
  const [finishing, setFinishing] = useState(false);
  const input = useRef(null);
  const focus = useCallback(() => { if (!camera) input.current?.focus(); }, [camera]);

  const { add, waiting, offline } = useCountQueue(audit.id, {
    onCounted: (item, warning) => { setLast({ ok: true, item, warning }); onReload(); },
    onRefused: (text, entry) => setLast({ ok: false, text, code: entry.code }),
    onChoose: (data, entry) => setChoice({ ...data, quantity: entry.quantity }),
  });
  useEffect(() => { focus(); }, [focus]);

  const submit = (value) => {
    const scanned = String(value ?? "").trim();
    const amount = Number(quantity);
    if (!scanned) return;
    if (!(amount >= 0) || quantity === "") { setLast({ ok: false, text: "Enter how many you counted.", code: scanned }); return; }
    add({ code: scanned, quantity: amount });
    setCode("");
    setQuantity("1");
    focus();
  };
  const pick = (variantId) => {
    add({ product_id: choice.product_id, variant_id: variantId, quantity: choice.quantity });
    setChoice(null);
    focus();
  };
  const undo = async (count) => {
    try {
      await api.post(`/stock-audits/${audit.id}/counts/${count.id}/undo`);
      setLast(null);
      onReload();
    } catch (error) {
      toast.error(messageOf(error, "Could not take back this count."));
    }
    focus();
  };
  const finish = async () => {
    setFinishing(false);
    try {
      const { data } = await api.post(`/stock-audits/${audit.id}/submit`);
      toast.success(data.message);
      onFinished();
    } catch (error) {
      toast.error(messageOf(error, "Could not finish counting."));
    }
  };
  const progress = audit.expected_lines ? Math.min(100, (audit.counted_lines / audit.expected_lines) * 100) : 0;

  return (
    <Stack spacing={1.5} sx={{ width: "100%", maxWidth: 760, mx: "auto", flex: 1, minHeight: 0, overflowY: "auto", pb: 1 }}>
      <Paper variant="outlined" sx={{ p: 1.5, borderRadius: 2 }}>
        <Stack direction="row" spacing={1} sx={{ alignItems: "baseline", justifyContent: "space-between", flexWrap: "wrap" }}>
          <Typography sx={{ fontWeight: 700 }}>{qty(audit.counted_lines)} of {qty(audit.expected_lines)} items counted</Typography>
          <Typography sx={{ fontSize: 13, color: "text.secondary" }}>{qty(audit.counted_pieces)} pieces{audit.counters?.length ? ` · ${audit.counters.map((person) => `${person.name} ${qty(person.pieces)}`).join(", ")}` : ""}</Typography>
        </Stack>
        <LinearProgress variant="determinate" value={progress} aria-label="Items counted" sx={{ mt: 1, height: 8, borderRadius: 4 }} />
      </Paper>

      {camera && <CameraScan onCode={submit} />}
      {/* data-enter-ignore: Enter (a scanner's last key) counts here instead of moving to the next field. */}
      <Box component="form" data-enter-ignore="true" onSubmit={(event) => { event.preventDefault(); submit(code); }}>
        <Stack direction="row" spacing={1}>
          <TextField inputRef={input} fullWidth label="Scan or type a barcode" value={code} onChange={(event) => setCode(event.target.value)}
            slotProps={{ htmlInput: { autoComplete: "off", autoCapitalize: "off", spellCheck: false, enterKeyHint: "done" } }} />
          <TextField label="Quantity" type="number" value={quantity} onFocus={(event) => event.target.select()} onChange={(event) => setQuantity(event.target.value)}
            sx={{ width: 110, flexShrink: 0 }} slotProps={{ htmlInput: { min: 0, step: "any", inputMode: "decimal" } }} />
        </Stack>
        <Stack direction="row" spacing={1} sx={{ mt: 1 }}>
          <Button type="submit" variant="contained" size="large" sx={{ flex: 1 }}>Count</Button>
          <Button variant="outlined" size="large" startIcon={<Camera size={18} />} onClick={() => setCamera((open) => !open)}>{camera ? "Close camera" : "Camera"}</Button>
        </Stack>
      </Box>

      {waiting > 0 && offline && <Alert severity="warning">No connection. {waiting} count(s) are kept on this device and will be sent when it is back.</Alert>}
      <Box role="status" aria-live="polite">
        {last?.ok && (
          <Paper variant="outlined" sx={{ p: 1.5, borderRadius: 2, borderColor: last.warning ? "warning.main" : "success.main", borderWidth: 2 }}>
            <Stack direction="row" spacing={2} sx={{ alignItems: "center", justifyContent: "space-between" }}>
              <Box sx={{ minWidth: 0 }}>
                <Typography sx={{ fontWeight: 700, fontSize: 16 }}>{itemLabel(last.item)}</Typography>
                <Typography sx={{ fontSize: 13, color: "text.secondary" }}>{last.item.code}{last.item.system_qty !== undefined ? ` · System stock ${qty(last.item.system_qty)}` : ""}</Typography>
              </Box>
              <Typography aria-label={`Counted ${qty(last.item.counted_qty)}`} sx={{ fontSize: 34, fontWeight: 800, lineHeight: 1, color: "success.main" }}>{qty(last.item.counted_qty)}</Typography>
            </Stack>
            {last.warning && <Alert severity="warning" sx={{ mt: 1 }}>{last.warning}</Alert>}
          </Paper>
        )}
        {last && !last.ok && <Alert severity="error" variant="filled">{last.text}{last.code ? ` (${last.code})` : ""}</Alert>}
      </Box>

      {audit.recount?.length > 0 && (
        <Paper variant="outlined" sx={{ p: 1.5, borderRadius: 2 }}>
          <Typography sx={{ fontWeight: 700, mb: 0.75 }}>Count these again</Typography>
          <Stack direction="row" sx={{ flexWrap: "wrap", gap: 0.75 }}>
            {audit.recount.map((item) => <Chip key={`${item.product_id}:${item.variant_id}`} color="warning" variant="outlined" label={`${itemLabel(item)} (${item.code})`} />)}
          </Stack>
        </Paper>
      )}

      {audit.recent?.length > 0 && (
        <Paper variant="outlined" sx={{ borderRadius: 2 }}>
          <Typography sx={{ fontWeight: 700, px: 1.5, pt: 1.25 }}>Your last counts</Typography>
          {audit.recent.map((count) => (
            <Stack key={count.id} direction="row" spacing={1} sx={{ alignItems: "center", px: 1.5, py: 0.5, borderTop: 1, borderColor: "divider", mt: 0.5 }}>
              <Box sx={{ flex: 1, minWidth: 0 }}>
                <Typography noWrap sx={{ fontSize: 14 }}>{itemLabel(count)}</Typography>
                <Typography sx={{ fontSize: 12, color: "text.secondary" }}>{count.code}</Typography>
              </Box>
              <Typography sx={{ fontWeight: 700 }}>{qty(count.quantity)}</Typography>
              <Button size="small" color="inherit" startIcon={<Undo2 size={14} />} aria-label={`Take back ${qty(count.quantity)} of ${itemLabel(count)}`} onClick={() => undo(count)}>Undo</Button>
            </Stack>
          ))}
        </Paper>
      )}
      <Button variant="outlined" color="success" size="large" startIcon={<CheckCheck size={18} />} disabled={waiting > 0 || !audit.counted_lines} onClick={() => setFinishing(true)}>Finish counting</Button>

      <ConfirmDialog open={finishing} danger={false} title="Finish counting?" confirmLabel="Finish counting" onCancel={() => setFinishing(false)} onConfirm={finish}
        message={audit.expected_lines > audit.counted_lines ? "Some items in stock have not been counted. They will be listed as Not counted for the reviewer. Make sure everyone has stopped counting." : "Make sure everyone has stopped counting. A supervisor reviews the audit next."} />
      <Dialog open={Boolean(choice)} onClose={() => setChoice(null)} fullWidth maxWidth="xs">
        <DialogTitle>Which size of {choice?.name}?</DialogTitle>
        <DialogContent><Stack spacing={1}>{(choice?.choices || []).map((size) => <Button key={size.variant_id} variant="outlined" size="large" onClick={() => pick(size.variant_id)}>{size.label}</Button>)}</Stack></DialogContent>
      </Dialog>
    </Stack>
  );
}
