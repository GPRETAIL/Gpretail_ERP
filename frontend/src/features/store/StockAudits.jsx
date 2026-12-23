import { useCallback, useEffect, useMemo, useState } from "react";
import { useSelector } from "react-redux";
import { useNavigate, useParams } from "react-router-dom";
import { toast } from "react-toastify";
import { Alert, Autocomplete, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, MenuItem, Stack, Switch, TextField, Typography } from "@mui/material";
import { Plus, Settings2 } from "lucide-react";
import api from "@/shared/api/apiClient";
import fetchAllRows from "@/shared/api/fetchAllRows";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import ConfirmDialog from "@/shared/components/ConfirmDialog";
import FilterableDataTable from "@/shared/components/FilterableDataTable";
import InfoHint from "@/shared/components/InfoHint";
import LoadingSkeleton from "@/shared/components/LoadingSkeleton";
import PageHeader from "@/shared/components/PageHeader";
import SearchGridPanel from "@/shared/components/SearchGridPanel";
import useSearchGrid from "@/shared/hooks/useSearchGrid";
import StockAuditCount from "@/features/store/components/StockAuditCount";
import StockAuditReview from "@/features/store/components/StockAuditReview";
import { SCOPE_TYPES, messageOf, qty, scopeLabel, statusOf } from "@/features/store/utils/stockAudit";

const PATH = "/store/physical-stock-audit";
const REFRESH_MS = 10000;
const dayOf = (value) => (value ? String(value).slice(0, 10).split("-").reverse().join("-") : "-");

const Help = () => (
  <InfoHint label="How a stock audit works">
    <p><b>1. Count.</b> Scan each item, or type its code and quantity. Several people can count together, on a computer or a phone. Billing continues.</p>
    <p><b>2. Review.</b> See what is short, in excess or not counted. Send items back to be counted again if needed.</p>
    <p><b>3. Approve.</b> Only now does stock change, by the difference found. Bills made since the count are kept.</p>
    <p>An approved audit can be undone, but never deleted.</p>
  </InfoHint>
);

function StartDialog({ options, onClose, onStarted }) {
  const [type, setType] = useState("store");
  const [chosen, setChosen] = useState([]);
  const [blind, setBlind] = useState(options.settings.blind);
  const [notes, setNotes] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const list = { brand: options.brands, category: options.categories, section: options.sections.map((name) => ({ id: name, name })) }[type] || [];
  const start = async () => {
    setBusy(true);
    try {
      const { data } = await api.post("/stock-audits", { scope_type: type, scope_ids: chosen.map((item) => item.id), blind, notes: notes.trim() || null });
      onStarted(data.data);
    } catch (failure) {
      setError(messageOf(failure, "Could not start the audit."));
      setBusy(false);
    }
  };
  return (
    <Dialog open onClose={busy ? undefined : onClose} fullWidth maxWidth="sm">
      <DialogTitle>Start a stock audit</DialogTitle>
      <DialogContent>
        <Stack spacing={2} sx={{ pt: 1 }}>
          <TextField select label="What will you count?" value={type} onChange={(event) => { setType(event.target.value); setChosen([]); }}>
            {SCOPE_TYPES.map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}
          </TextField>
          {type !== "store" && (
            <Autocomplete multiple options={list} value={chosen} onChange={(_, value) => setChosen(value)} getOptionLabel={(item) => item.name} isOptionEqualToValue={(a, b) => a.id === b.id}
              getOptionKey={(item) => item.id} noOptionsText={type === "section" ? "No product has a section yet." : "Nothing found."}
              renderInput={(params) => <TextField {...params} label={{ brand: "Brands", category: "Categories", section: "Sections" }[type]} />} />
          )}
          <FormControlLabel control={<Switch checked={blind} onChange={(event) => setBlind(event.target.checked)} />} label="Hide the system stock from the people counting" />
          <TextField label="Note (optional)" value={notes} onChange={(event) => setNotes(event.target.value)} slotProps={{ htmlInput: { maxLength: 1000 } }} />
          {error && <Alert severity="error">{error}</Alert>}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button color="inherit" disabled={busy} onClick={onClose}>Back</Button>
        <Button variant="contained" disabled={busy || (type !== "store" && !chosen.length)} onClick={start}>Start counting</Button>
      </DialogActions>
    </Dialog>
  );
}

function RulesDialog({ settings, onClose, onSaved }) {
  const [form, setForm] = useState(settings);
  const [busy, setBusy] = useState(false);
  const set = (field, value) => setForm((current) => ({ ...current, [field]: value }));
  const save = async () => {
    setBusy(true);
    try {
      const { data } = await api.put("/stock-audits/settings", form);
      toast.success(data.message);
      onSaved(data.data);
    } catch (failure) {
      toast.error(messageOf(failure, "Could not save the rules."));
      setBusy(false);
    }
  };
  return (
    <Dialog open onClose={busy ? undefined : onClose} fullWidth maxWidth="sm">
      <DialogTitle>Stock audit rules for this store</DialogTitle>
      <DialogContent>
        <Stack spacing={2} sx={{ pt: 1 }}>
          <TextField select label="Who can approve" value={form.approve_role} onChange={(event) => set("approve_role", event.target.value)}>
            <MenuItem value="supervisor">Supervisor, manager or admin</MenuItem>
            <MenuItem value="manager">Manager or admin</MenuItem>
            <MenuItem value="admin">Admin only</MenuItem>
          </TextField>
          <TextField select label="Items nobody counted" value={form.uncounted} onChange={(event) => set("uncounted", event.target.value)} helperText="Filled in on approval. The approver can still change it.">
            <MenuItem value="keep">Leave their stock as it is</MenuItem>
            <MenuItem value="zero">Set their stock to zero</MenuItem>
          </TextField>
          <FormControlLabel control={<Switch checked={form.reason_required} onChange={(event) => set("reason_required", event.target.checked)} />} label="Ask for a reason when stock differs" />
          <FormControlLabel control={<Switch checked={form.blind} onChange={(event) => set("blind", event.target.checked)} />} label="Hide the system stock from the people counting" />
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button color="inherit" disabled={busy} onClick={onClose}>Back</Button>
        <Button variant="contained" disabled={busy} onClick={save}>Save rules</Button>
      </DialogActions>
    </Dialog>
  );
}

function AuditList() {
  const navigate = useNavigate();
  const user = useSelector((state) => state.auth.user);
  const [rows, setRows] = useState([]);
  const [loading, setLoading] = useState(true);
  const [options, setOptions] = useState(null);
  const [dialog, setDialog] = useState("");
  const grid = useSearchGrid({ sourceRows: rows, paginationMode: "client" });
  const admin = ["admin", "super_admin"].includes(String(user?.role || "").toLowerCase());
  useEffect(() => {
    let active = true;
    fetchAllRows("/stock-audits").then((list) => { if (active) setRows(list); })
      .catch((failure) => { if (active) toast.error(messageOf(failure, "Could not load the stock audits.")); })
      .finally(() => { if (active) setLoading(false); });
    if (user?.store_id) api.get("/stock-audits/options").then(({ data }) => { if (active) setOptions(data.data); }).catch(() => {});
    return () => { active = false; };
  }, [user?.store_id]);

  const columns = useMemo(() => [
    { key: "audit_no", label: "Audit no", valueGetter: (row) => row.audit_no },
    { key: "audit_date", label: "Date", valueGetter: (row) => row.audit_date || "", render: dayOf, searchValue: (row) => dayOf(row.audit_date) },
    { key: "store", label: "Store", valueGetter: (row) => row.store?.name || "-" },
    { key: "scope", label: "Counting", valueGetter: scopeLabel },
    { key: "counted_lines", label: "Items counted", valueGetter: (row) => row.counted_lines, render: qty },
    { key: "different_lines", label: "Differences", valueGetter: (row) => (row.status === "in_progress" ? null : row.different_lines ?? null), render: qty },
    { key: "creator", label: "Started by", valueGetter: (row) => row.creator?.name || "-" },
    { key: "approver", label: "Approved by", valueGetter: (row) => row.approver?.name || "-" },
    { key: "status", label: "Status", valueGetter: (row) => statusOf(row.status)[0], render: (value, row) => <Chip size="small" color={statusOf(row.status)[1]} label={value} /> },
  ], []);

  return (
    <>
      <PageHeader onBack={() => navigate("/store")} title={<><Breadcrumbs items={[{ label: "Store", onClick: () => navigate("/store") }, { label: "Physical Stock Audit" }]} /><Help /></>}
        actions={<Stack direction="row" spacing={1}>
          {admin && <Button size="small" variant="outlined" startIcon={<Settings2 size={14} />} disabled={!options} onClick={() => setDialog("rules")}>Rules</Button>}
          <Button size="small" variant="contained" startIcon={<Plus size={14} />} disabled={!options} onClick={() => setDialog("start")}>Start audit</Button>
        </Stack>} />
      {!user?.store_id && <Alert severity="info">Select a store at the top to start an audit. Audits of all your stores are listed below.</Alert>}
      <SearchGridPanel>
        <FilterableDataTable rows={grid.rows} columns={columns} loading={loading} loadingText="Loading stock audits..." emptyText="No stock audits yet. Start one to count your stock." searchPlaceholder="Search stock audits..."
          tablePreferenceKey="store.stock-audits" exportFileName="stock_audits" paginationMode="client" page={grid.page} limit={grid.limit} onPageChange={grid.setPage}
          onLimitChange={(value) => { grid.setLimit(value); grid.setPage(1); }} onRowClick={(row) => navigate(`${PATH}/${row.id}`)}
          actionsLabel="Action" renderActions={(row) => <Button size="small" onClick={() => navigate(`${PATH}/${row.id}`)}>{{ in_progress: "Count", review: "Review" }[row.status] || "Open"}</Button>} />
      </SearchGridPanel>
      {dialog === "start" && <StartDialog options={options} onClose={() => setDialog("")} onStarted={(audit) => navigate(`${PATH}/${audit.id}`)} />}
      {dialog === "rules" && <RulesDialog settings={options.settings} onClose={() => setDialog("")} onSaved={(settings) => { setOptions((current) => ({ ...current, settings })); setDialog(""); }} />}
    </>
  );
}

const CONFIRM = {
  cancel: { title: "Cancel this audit?", message: "The counts are kept for reference, but the audit is closed and no stock changes.", confirmLabel: "Cancel audit" },
  reverse: { title: "Undo this audit?", message: "The stock changes made by this audit are taken back. Bills and purchases made since then stay as they are.", confirmLabel: "Undo audit" },
};

function AuditPage({ id }) {
  const navigate = useNavigate();
  const [audit, setAudit] = useState(null);
  const [error, setError] = useState("");
  const [confirming, setConfirming] = useState("");
  const load = useCallback(async () => {
    try {
      setAudit((await api.get(`/stock-audits/${id}`)).data.data);
      setError("");
    } catch (failure) {
      setError(messageOf(failure, "Could not open this stock audit."));
    }
  }, [id]);
  const counting = audit?.status === "in_progress";
  useEffect(() => {
    const first = setTimeout(load, 0);
    // Other people count at the same time: keep the progress current while counting.
    const timer = counting ? setInterval(load, REFRESH_MS) : null;
    return () => { clearTimeout(first); clearInterval(timer); };
  }, [load, counting]);

  const act = async (path, body = {}) => {
    setConfirming("");
    try {
      const { data } = await api.post(`/stock-audits/${id}/${path}`, body);
      toast.success(data.message);
    } catch (failure) {
      toast.error(messageOf(failure, "That did not work. Try again."));
    }
    await load();
  };
  const back = () => navigate(PATH);
  const [label, color] = statusOf(audit?.status);
  const canSeeLines = audit && !counting && audit.status !== "cancelled" && (audit.can_approve || !audit.blind);

  return (
    <>
      <PageHeader onBack={back} title={<><Breadcrumbs items={[{ label: "Store", onClick: () => navigate("/store") }, { label: "Physical Stock Audit", onClick: back }, { label: "Audit" }]} /><Help /></>}
        actions={audit?.can_approve && <Stack direction="row" spacing={1}>
          {["in_progress", "review"].includes(audit.status) && <Button size="small" color="error" onClick={() => setConfirming("cancel")}>Cancel audit</Button>}
          {audit.status === "approving" && <Button size="small" variant="contained" onClick={() => act("approve", { uncounted: audit.uncounted })}>Finish approval</Button>}
          {["completed", "reversing"].includes(audit.status) && audit.approved_at && <Button size="small" color="error" onClick={() => setConfirming("reverse")}>{audit.status === "reversing" ? "Finish undo" : "Undo audit"}</Button>}
        </Stack>} />
      {error && <Alert severity="error" action={<Button color="inherit" size="small" onClick={load}>Try again</Button>}>{error}</Alert>}
      {!audit && !error && <LoadingSkeleton variant="table" rows={6} label="Loading stock audit" />}
      {audit && (
        <>
          <Stack direction="row" sx={{ alignItems: "center", flexWrap: "wrap", gap: 1, px: 0.5 }}>
            <Chip size="small" color={color} label={label} />
            <Typography sx={{ fontSize: 13 }}><b>{audit.audit_no}</b> · {scopeLabel(audit)} · {audit.store?.name} · started {dayOf(audit.audit_date)}{audit.creator?.name ? ` by ${audit.creator.name}` : ""}{audit.approver?.name ? ` · approved by ${audit.approver.name}` : ""}</Typography>
          </Stack>
          {(audit.reason || audit.notes) && <Typography sx={{ fontSize: 13, color: "text.secondary", px: 0.5 }}>{[audit.notes, audit.reason && `Reason: ${audit.reason}`].filter(Boolean).join(" · ")}</Typography>}
          {counting && <StockAuditCount audit={audit} onReload={load} onFinished={load} />}
          {audit.status === "review" && !audit.can_approve && <Alert severity="success">Counting is finished. A supervisor or manager reviews it next.</Alert>}
          {audit.status === "cancelled" && <Alert severity="info">This audit was cancelled. No stock was changed.</Alert>}
          {canSeeLines && <StockAuditReview audit={audit} onReload={load} />}
        </>
      )}
      <ConfirmDialog open={Boolean(confirming)} {...CONFIRM[confirming]} onCancel={() => setConfirming("")} onConfirm={() => act(confirming)} />
    </>
  );
}

/** Store > Physical Stock Audit: the list, and one audit being counted, reviewed or looked up. */
export default function StockAudits() {
  const { id } = useParams();
  return <Box sx={{ p: 1, display: "flex", flexDirection: "column", gap: 1.25, height: "100%", minHeight: 0 }}>{id ? <AuditPage key={id} id={id} /> : <AuditList />}</Box>;
}
