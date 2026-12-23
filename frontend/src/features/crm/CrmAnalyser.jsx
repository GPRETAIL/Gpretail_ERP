import { useCallback, useState } from "react";
import { useSelector } from "react-redux";
import { useNavigate, useSearchParams } from "react-router-dom";
import { Alert, Box, Button, ButtonBase, MenuItem, Stack, Tab, Tabs, TextField, Typography } from "@mui/material";
import { Settings2 } from "lucide-react";
import api from "@/shared/api/apiClient";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import InfoHint from "@/shared/components/InfoHint";
import LoadingSkeleton from "@/shared/components/LoadingSkeleton";
import PageHeader from "@/shared/components/PageHeader";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import AnalyserTable from "./analyser/components/AnalyserTable";
import GroupRulesDialog from "./analyser/components/GroupRulesDialog";
import ReturningCustomers from "./analyser/components/ReturningCustomers";
import { GROUPS, count, messageOf, money } from "./analyser/utils/analyser";
import { CELEBRATION_COLUMNS, CUSTOMER_COLUMNS, EXPIRING_COLUMNS } from "./analyser/utils/columns";

const TABS = [["groups", "Customer groups"], ["returning", "Returning customers"], ["inactive", "Not seen lately"], ["celebrations", "Birthdays and anniversaries"], ["points", "Points expiring"]];

const Help = () => (
  <InfoHint label="How the CRM Analyser counts">
    <p>It reads the POS bills that have a customer on them. Cancelled bills are left out, and refunds are taken off what a customer spent.</p>
    <p>Every customer with a bill is in one group. Bills and total spent are over the customer&apos;s whole history, not only this month.</p>
    <p><b>Usual gap</b> is the average number of days between visits. Several bills on one day are one visit.</p>
    <p>A store&apos;s manager or admin can change the days and bills of each group with <b>Rules</b>. The CRM tab of the Dashboard uses the same groups.</p>
  </InfoHint>
);

function DaysFilter({ label, value, options, onChange }) {
  return (
    <TextField select size="small" label={label} value={value} onChange={(event) => onChange(Number(event.target.value))} sx={{ width: 190 }}>
      {options.map((days) => <MenuItem key={days} value={days}>{days} days</MenuItem>)}
    </TextField>
  );
}

function CustomerGroups({ data }) {
  const [chosen, setChosen] = useState("");
  return (
    <>
      <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr 1fr", md: "repeat(4, 1fr)" }, gap: 1, flexShrink: 0 }}>
        {GROUPS.map(([key, color, rule]) => {
          const group = data.groups[key];
          return (
            <ButtonBase key={key} aria-pressed={chosen === key} onClick={() => setChosen(chosen === key ? "" : key)}
              sx={{ display: "flex", flexDirection: "column", alignItems: "stretch", justifyContent: "flex-start", textAlign: "left", p: 1.25, borderRadius: "7px", bgcolor: "background.paper", border: "1px solid", borderColor: chosen === key ? "primary.main" : "divider",
                borderLeft: "4px solid", borderLeftColor: color === "default" ? "text.disabled" : `${color}.main`, boxShadow: chosen === key ? 3 : 0 }}>
              <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "baseline", gap: 1 }}>
                <Typography component="span" sx={{ fontSize: 13, fontWeight: 700 }}>{group.label}</Typography>
                <Typography component="span" sx={{ fontSize: 16, fontWeight: 800 }}>{count(group.count)}</Typography>
              </Stack>
              <Typography component="span" sx={{ display: "block", fontSize: 12, color: "text.secondary" }}>{group.pct}% · {money(group.spent)}</Typography>
              <Typography component="span" sx={{ display: "block", fontSize: 11.5, color: "text.secondary" }}>{rule(data.rules)}</Typography>
            </ButtonBase>
          );
        })}
      </Box>
      <Typography sx={{ fontSize: 12.5, color: "text.secondary" }}>
        {chosen ? `Showing ${data.groups[chosen].label}. Click it again to see everyone.` : `${count(data.customers)} customers with a bill. Click a group to see only its customers.`}
        {data.without_bills > 0 && ` ${count(data.without_bills)} more customers have no POS bill yet.`}
      </Typography>
      <AnalyserTable name="groups" url="/crm/analyser/customers" query={chosen ? `group=${chosen}` : ""} columns={CUSTOMER_COLUMNS} fileName={`customers_${chosen || "all_groups"}`}
        emptyText={chosen ? "No customers in this group." : "No customer has a POS bill yet. Add the customer to the bill at the counter to see them here."} />
    </>
  );
}

/** CRM > CRM Analyser: who buys, who is drifting away and who to call. */
export default function CrmAnalyser() {
  const navigate = useNavigate();
  const storeId = useSelector((state) => state.auth.user?.store_id);
  const [params, setParams] = useSearchParams();
  const tab = TABS.some(([key]) => key === params.get("tab")) ? params.get("tab") : "groups";
  const [editing, setEditing] = useState(false);
  const [saves, setSaves] = useState(0);
  const [inactive, setInactive] = useState(90);
  const [ahead, setAhead] = useState(30);
  const [expiring, setExpiring] = useState(30);
  const load = useCallback(async ({ signal }) => (await api.get("/crm/analyser", { signal })).data.data, []);
  const { data, error, reload } = useAsyncQuery(load);

  return (
    <Box sx={{ p: 1, display: "flex", flexDirection: "column", gap: 1, height: "100%", minHeight: 0, overflowY: { xs: "auto", md: "visible" } }}>
      <PageHeader onBack={() => navigate(-1)} title={<><Breadcrumbs items={[{ label: "CRM", onClick: () => navigate("/crm") }, { label: "CRM Analyser" }]} /><Help /></>}
        actions={data?.can_edit && <Button size="small" variant="outlined" startIcon={<Settings2 size={14} />} onClick={() => setEditing(true)}>Rules</Button>} />
      <Tabs value={tab} onChange={(_, value) => setParams({ tab: value }, { replace: true })} variant="scrollable" scrollButtons="auto" aria-label="CRM Analyser" sx={{ minHeight: 36, flexShrink: 0, "& .MuiTab-root": { minHeight: 36, py: 0.5, textTransform: "none", fontSize: 13 } }}>
        {TABS.map(([key, label]) => <Tab key={key} value={key} label={label} />)}
      </Tabs>
      {tab === "groups" && error && <Alert severity="error" action={<Button color="inherit" size="small" onClick={() => reload()}>Try again</Button>}>{messageOf(error, "Could not load the customer groups.")}</Alert>}
      {tab === "groups" && !error && (data ? <CustomerGroups key={saves} data={data} /> : <LoadingSkeleton variant="table" rows={8} label="Loading customer groups" />)}
      {tab === "returning" && <ReturningCustomers />}
      {tab === "inactive" && (
        <>
          <DaysFilter label="No bill for" value={inactive} options={[60, 90, 180, 365]} onChange={setInactive} />
          <AnalyserTable name="inactive" url="/crm/analyser/customers" query={`inactive_days=${inactive}`} columns={CUSTOMER_COLUMNS} fileName={`not_seen_for_${inactive}_days`} emptyText={`Every customer has a bill in the last ${inactive} days.`} />
        </>
      )}
      {tab === "celebrations" && (
        <>
          <DaysFilter label="In the next" value={ahead} options={[7, 15, 30, 60, 90]} onChange={setAhead} />
          <AnalyserTable name="celebrations" url="/crm/analyser/celebrations" query={`days=${ahead}`} columns={CELEBRATION_COLUMNS} fileName="birthdays_and_anniversaries"
            emptyText="No birthdays or anniversaries in this period. Add the dates on each customer's page to see them here." />
        </>
      )}
      {tab === "points" && (storeId ? (
        <>
          <DaysFilter label="Expiring within" value={expiring} options={[7, 15, 30, 60, 90]} onChange={setExpiring} />
          <AnalyserTable name="points" url="/crm/analyser/points" query={`days=${expiring}`} columns={EXPIRING_COLUMNS} fileName="points_expiring" emptyText="No points expire in this period." />
        </>
      ) : <Alert severity="info">Select a store at the top to see points about to expire.</Alert>)}
      {editing && <GroupRulesDialog rules={data.rules} defaults={data.defaults} onClose={() => setEditing(false)} onSaved={() => { setEditing(false); setSaves((value) => value + 1); reload(); }} />}
    </Box>
  );
}
