import { useCallback, useEffect, useMemo, useState } from "react";
import { toast } from "react-toastify";
import { Alert, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, Paper, Radio, RadioGroup, Stack, TextField, Typography } from "@mui/material";
import { Check, RotateCcw } from "lucide-react";
import api from "@/shared/api/apiClient";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import InfoHint from "@/shared/components/InfoHint";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import useSearchGrid from "@/shared/hooks/useSearchGrid";
import { RESULTS, itemLabel, messageOf, money, needsDecision, qty, signed, totalsOf } from "@/features/store/utils/stockAudit";

const DECISIONS = { accept: "Use the count", skip: "Leave stock as it is" };

function ApproveDialog({ audit, lines, totals, busy, onClose, onApprove }) {
  const [uncounted, setUncounted] = useState(audit.uncounted || audit.settings.uncounted);
  const [reason, setReason] = useState("");
  const missing = totals.not_counted.lines;
  const changes = lines.filter((line) => line.result !== "matched" && line.result !== "not_counted" && line.decision !== "skip").length + (uncounted === "zero" ? missing : 0);
  const reasonNeeded = audit.settings.reason_required && changes > 0;
  return (
    <Dialog open onClose={busy ? undefined : onClose} fullWidth maxWidth="sm">
      <DialogTitle>Approve {audit.audit_no}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          <Typography>{changes ? `Stock will change for ${qty(changes)} item(s). Bills made since the count are kept.` : "No stock will change."}</Typography>
          {missing > 0 && (
            <Box>
              <Typography sx={{ fontWeight: 700 }}>{qty(missing)} item(s) were not counted</Typography>
              <RadioGroup value={uncounted} onChange={(event) => setUncounted(event.target.value)}>
                <FormControlLabel value="keep" control={<Radio />} label="Leave their stock as it is" />
                <FormControlLabel value="zero" control={<Radio />} label="Set their stock to zero, because they are not in the store" />
              </RadioGroup>
              {uncounted === "zero" && <Alert severity="warning">Choose this only when everything in this audit was counted. {qty(missing)} item(s) will have no stock left.</Alert>}
            </Box>
          )}
          <TextField label={reasonNeeded ? "Reason for the differences" : "Reason (optional)"} required={reasonNeeded} value={reason} multiline minRows={2} onChange={(event) => setReason(event.target.value)} slotProps={{ htmlInput: { maxLength: 500 } }} />
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button color="inherit" disabled={busy} onClick={onClose}>Back</Button>
        <Button variant="contained" color="success" disabled={busy || (reasonNeeded && !reason.trim())} onClick={() => onApprove({ uncounted, reason: reason.trim() || null })}>{busy ? "Approving…" : "Approve and change stock"}</Button>
      </DialogActions>
    </Dialog>
  );
}

/** What was found, line by line; from here an approver sends items back, decides on them, and approves. */
export default function StockAuditReview({ audit, onReload }) {
  const [lines, setLines] = useState([]);
  const [showsValue, setShowsValue] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [view, setView] = useState(null); // null = what needs attention first
  const [selected, setSelected] = useState([]);
  const [approving, setApproving] = useState(false);
  const [busy, setBusy] = useState(false);
  const open = audit.status === "review" && audit.can_approve;

  const load = useCallback(async () => {
    try {
      const { data } = await api.get(`/stock-audits/${audit.id}/lines`);
      setLines(data.data.map((line, index) => ({ ...line, key: line.id ? `line-${line.id}` : `missing-${line.product_id}-${line.variant_id || index}` })));
      setShowsValue(data.shows_value);
      setError("");
    } catch (failure) {
      setError(messageOf(failure, "Could not load the counted items."));
    } finally {
      setLoading(false);
    }
  }, [audit.id]);
  useEffect(() => {
    const timer = setTimeout(load, 0);
    return () => clearTimeout(timer);
  }, [load, audit.status]);

  const totals = useMemo(() => totalsOf(lines), [lines]);
  const undecided = useMemo(() => (open ? lines.filter(needsDecision) : []), [lines, open]);
  const shown = (view === "decide" && !undecided.length ? null : view) || (undecided.length ? "decide" : totals.short.lines ? "short" : "all");
  const rows = useMemo(() => (shown === "all" ? lines : shown === "decide" ? undecided : lines.filter((line) => line.result === shown)), [lines, shown, undecided]);
  const grid = useSearchGrid({ sourceRows: rows, paginationMode: "client", scopeKey: `${audit.id}:${shown}`, initialLimit: 50 });
  const chosen = lines.filter((line) => line.id && selected.includes(line.key)).map((line) => line.id);

  const run = async (path, body, done) => {
    setBusy(true);
    try {
      const { data } = await api.post(`/stock-audits/${audit.id}/${path}`, body);
      if (data.message) toast.success(data.message);
      setSelected([]);
      done?.();
      await Promise.all([load(), onReload()]);
    } catch (failure) {
      toast.error(messageOf(failure, "That did not work. Try again."));
    } finally {
      setBusy(false);
    }
  };

  const columns = useMemo(() => [
    { key: "name", label: "Item", valueGetter: itemLabel },
    { key: "code", label: "Code", valueGetter: (row) => row.code || "" },
    { key: "section", label: "Section", valueGetter: (row) => row.section || "-" },
    { key: "system_qty", label: "System stock", valueGetter: (row) => row.system_qty, render: (value) => qty(value) },
    { key: "counted_qty", label: "Counted", valueGetter: (row) => (row.result === "not_counted" ? "" : row.counted_qty), render: (value) => (value === "" ? "-" : qty(value)) },
    { key: "difference_qty", label: "Difference", valueGetter: (row) => row.difference_qty, render: (value) => <Box component="span" sx={{ fontWeight: 700, color: value < 0 ? "error.main" : value > 0 ? "info.main" : "text.primary" }}>{signed(value)}</Box> },
    ...(showsValue ? [{ key: "value", label: "Value at cost", valueGetter: (row) => row.value, render: (value) => money(value) }] : []),
    { key: "result", label: "Result", valueGetter: (row) => RESULTS[row.result][0], render: (value, row) => <Chip size="small" color={RESULTS[row.result][1]} label={value} /> },
    { key: "note", label: "Note", valueGetter: (row) => row.notes || (needsDecision(row) ? "Sold or received while counting" : DECISIONS[row.decision] || "") },
  ], [showsValue]);

  if (error) return <Alert severity="info">{error}</Alert>;
  const card = (key) => (
    <Paper key={key} component="button" type="button" variant="outlined" aria-pressed={shown === key} onClick={() => { setView(key); setSelected([]); }}
      sx={{ p: 1.25, borderRadius: 2, textAlign: "left", cursor: "pointer", font: "inherit", bgcolor: "background.paper", color: "text.primary", borderColor: shown === key ? "primary.main" : "divider", borderWidth: shown === key ? 2 : 1 }}>
      <Typography sx={{ fontSize: 13, color: `${RESULTS[key][1]}.main`, fontWeight: 700 }}>{RESULTS[key][0]}</Typography>
      <Typography sx={{ fontSize: 22, fontWeight: 800, lineHeight: 1.2 }}>{qty(totals[key].lines)}</Typography>
      <Typography sx={{ fontSize: 12, color: "text.secondary" }}>{key === "matched" ? "No difference" : `${signed(totals[key].pieces)} pcs${showsValue ? ` · ${money(totals[key].value)}` : ""}`}</Typography>
    </Paper>
  );

  return (
    <Box sx={{ display: "flex", flexDirection: "column", gap: 1.25, flex: 1, minHeight: 0 }}>
      <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr 1fr", md: "repeat(4, 1fr)" }, gap: 1, flexShrink: 0 }}>{["short", "excess", "not_counted", "matched"].map(card)}</Box>
      {undecided.length > 0 && (
        <Alert severity="warning" action={<Button color="inherit" size="small" onClick={() => setView("decide")}>Show them</Button>}>
          {undecided.length} item(s) were sold or received while being counted. Choose what to do with them before approving.
        </Alert>
      )}
      <Stack direction="row" sx={{ alignItems: "center", flexWrap: "wrap", gap: 1 }}>
        <Button size="small" variant={shown === "all" ? "contained" : "outlined"} onClick={() => { setView("all"); setSelected([]); }}>All {qty(lines.length)}</Button>
        {open && (
          <>
            <Button size="small" variant="outlined" startIcon={<RotateCcw size={14} />} disabled={busy || !chosen.length} onClick={() => run("recount", { items: chosen })}>Count again</Button>
            <Button size="small" variant="outlined" disabled={busy || !chosen.length} onClick={() => run("decide", { items: chosen, decision: "accept" })}>{DECISIONS.accept}</Button>
            <Button size="small" variant="outlined" disabled={busy || !chosen.length} onClick={() => run("decide", { items: chosen, decision: "skip" })}>{DECISIONS.skip}</Button>
            <InfoHint label="About these buttons">
              <p>Tick one or more items first.</p>
              <p><b>Count again</b> clears their count and opens counting for them.</p>
              <p><b>Use the count</b> accepts the difference shown, although stock moved while the item was being counted.</p>
              <p><b>Leave stock as it is</b> keeps the system stock of these items when you approve.</p>
            </InfoHint>
            <Box sx={{ flex: 1 }} />
            <Button size="small" disabled={busy} onClick={() => run("recount", {})}>Open counting</Button>
            <Button variant="contained" color="success" startIcon={<Check size={16} />} disabled={busy || loading || undecided.length > 0} onClick={() => setApproving(true)}>Approve</Button>
          </>
        )}
      </Stack>
      <SearchGridPanel>
        <FilterableDataTable rows={grid.rows} columns={columns} rowKey="key" loading={loading} loadingText="Loading counted items..." emptyText="Nothing in this list." searchPlaceholder="Search items..."
          tablePreferenceKey="store.stock-audit-lines" exportFileName={`stock_audit_${audit.audit_no}`} paginationMode="client" page={grid.page} limit={grid.limit} onPageChange={grid.setPage}
          onLimitChange={(value) => { grid.setLimit(value); grid.setPage(1); }}
          enableSelection={open && shown !== "not_counted"} selectedRows={selected} onSelectionChange={setSelected} getRowSelectionLabel={(row) => `Select ${itemLabel(row)}`} />
      </SearchGridPanel>
      {approving && <ApproveDialog audit={audit} lines={lines} totals={totals} busy={busy} onClose={() => setApproving(false)} onApprove={(body) => run("approve", body, () => setApproving(false))} />}
    </Box>
  );
}
