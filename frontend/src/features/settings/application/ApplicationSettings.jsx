import { useCallback, useMemo, useState } from "react";
import { useSelector } from "react-redux";
import { Link as RouterLink, useNavigate, useSearchParams } from "react-router-dom";
import { Alert, Box, Button, IconButton, InputAdornment, Link, Paper, Tab, Tabs, TextField, Typography } from "@mui/material";
import { Search, X } from "lucide-react";
import api from "@/shared/api/apiClient";
import { canAccessPath } from "@/features/auth/utils/accessControl";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import InfoHint from "@/shared/components/InfoHint";
import LoadingSkeleton from "@/shared/components/LoadingSkeleton";
import PageHeader from "@/shared/components/PageHeader";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import { TABS, searchRows, settingRows } from "./utils/catalogue";

const when = (value) => new Date(value).toLocaleString("en-IN", { day: "2-digit", month: "short", year: "numeric", hour: "numeric", minute: "2-digit" });

const Help = () => (
  <InfoHint label="About Application Settings">
    <p>This page brings the main settings of the selected store together. It shows them as they are now and does not change anything.</p>
    <p>Use <b>Change</b> to open the page where a setting is kept. You see it only for the pages you can open.</p>
    <p>The name and time show who last changed a setting. They start with the first change made after this page was added.</p>
  </InfoHint>
);

function Setting({ row, canOpen }) {
  return (
    <Box role="listitem" sx={{ display: "grid", gap: { xs: 0.25, md: 2 }, alignItems: "center", px: 1.5, py: 1, borderTop: "1px solid", borderColor: "divider",
      gridTemplateColumns: { xs: "minmax(0, 1fr) auto", md: "minmax(0, 5fr) minmax(0, 4fr) 170px 60px" } }}>
      <Box sx={{ gridColumn: { xs: "1 / -1", md: "auto" } }}>
        <Typography sx={{ fontSize: 13, fontWeight: 600 }}>{row.label}</Typography>
        <Typography sx={{ fontSize: 12, color: "text.secondary" }}>{row.help}</Typography>
      </Box>
      <Typography title={row.value} sx={{ gridColumn: { xs: "1 / -1", md: "auto" }, fontSize: 13, fontWeight: 600, color: "primary.main", overflowWrap: "anywhere", display: "-webkit-box", WebkitLineClamp: 3, WebkitBoxOrient: "vertical", overflow: "hidden" }}>{row.value}</Typography>
      <Typography sx={{ fontSize: 11.5, color: "text.secondary" }}>{row.change && <>Changed by {row.change.by || "a user"}<br />{when(row.change.at)}</>}</Typography>
      <Box sx={{ textAlign: "right" }}>
        {canOpen && <Link component={RouterLink} to={row.path} aria-label={`Change ${row.label}`} sx={{ fontSize: 12.5, fontWeight: 600 }}>Change</Link>}
      </Box>
    </Box>
  );
}

/** Settings > Application Settings: every module's settings in one searchable place, each changed on its own page. */
export default function ApplicationSettings() {
  const navigate = useNavigate();
  const user = useSelector((state) => state.auth.user);
  const [params, setParams] = useSearchParams();
  const tab = TABS.some(([key]) => key === params.get("tab")) ? params.get("tab") : "all";
  const [text, setText] = useState("");
  const load = useCallback(async ({ signal }) => settingRows((await api.get("/application-settings", { signal })).data.data), []);
  const { data: rows, error, reload } = useAsyncQuery(load);
  const searching = text.trim() !== "";

  // A search looks through every tab, so a setting is found wherever it is kept.
  const groups = useMemo(() => {
    const shown = searching ? searchRows(rows || [], text) : (rows || []).filter((row) => tab === "all" || row.tab === tab);
    const byPage = new Map();
    shown.forEach((row) => byPage.set(`${row.tab}|${row.path}`, [...(byPage.get(`${row.tab}|${row.path}`) || []), row]));
    return [...byPage];
  }, [rows, searching, tab, text]);
  const tabName = Object.fromEntries(TABS);

  return (
    <Box sx={{ p: 1, display: "flex", flexDirection: "column", gap: 1, height: "100%", minHeight: 0 }}>
      <PageHeader onBack={() => navigate(-1)} title={<><Breadcrumbs items={[{ label: "Settings", onClick: () => navigate("/settings") }, { label: "Application Settings" }]} /><Help /></>} />
      <TextField size="small" placeholder="Search a setting, for example credit note" value={text} onChange={(event) => setText(event.target.value)} sx={{ maxWidth: 420, flexShrink: 0 }}
        slotProps={{ htmlInput: { "aria-label": "Search settings" }, input: {
          startAdornment: <InputAdornment position="start"><Search size={15} /></InputAdornment>,
          endAdornment: text && <InputAdornment position="end"><IconButton size="small" aria-label="Clear search" onClick={() => setText("")}><X size={14} /></IconButton></InputAdornment>,
        } }} />
      {!searching && (
        <Tabs value={tab} onChange={(_, value) => setParams(value === "all" ? {} : { tab: value }, { replace: true })} variant="scrollable" scrollButtons="auto" aria-label="Application Settings"
          sx={{ minHeight: 36, flexShrink: 0, "& .MuiTab-root": { minHeight: 36, py: 0.5, textTransform: "none", fontSize: 13 } }}>
          {TABS.map(([key, label]) => <Tab key={key} value={key} label={label} />)}
        </Tabs>
      )}
      {error && <Alert severity="error" action={<Button color="inherit" size="small" onClick={() => reload()}>Try again</Button>}>{error.response?.data?.message || "Could not load the settings."}</Alert>}
      {!error && !rows && <LoadingSkeleton variant="table" rows={10} label="Loading settings" />}
      {rows && !error && (
        <Box role="region" aria-label="Settings" tabIndex={0} sx={{ flex: 1, minHeight: 0, overflowY: "auto", display: "flex", flexDirection: "column", gap: 1.25 }}>
          {groups.map(([key, list]) => {
            const [{ page, path, tab: section }] = list;
            const canOpen = canAccessPath(path.split("?")[0], user);
            return (
              <Paper key={key} variant="outlined" component="section" aria-label={`${page} (${tabName[section]})`} sx={{ borderRadius: "7px", flexShrink: 0 }}>
                <Typography component="h2" sx={{ px: 1.5, py: 0.75, fontSize: 12.5, fontWeight: 700, bgcolor: "action.hover" }}>
                  {tabName[section]} <Box component="span" sx={{ fontWeight: 400, color: "text.secondary" }}>· {page}</Box>
                </Typography>
                <Box role="list">{list.map((row) => <Setting key={row.id} row={row} canOpen={canOpen} />)}</Box>
              </Paper>
            );
          })}
          {groups.length === 0 && <Typography sx={{ p: 2, fontSize: 13, color: "text.secondary" }}>No setting matches &quot;{text.trim()}&quot;. Try another word.</Typography>}
        </Box>
      )}
    </Box>
  );
}
