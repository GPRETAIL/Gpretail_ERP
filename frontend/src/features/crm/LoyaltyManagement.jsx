import { TYPE } from "@/shared/theme/typeScale";
import PageHeader from "@/shared/components/PageHeader";
import useResetOnChange from "@/shared/hooks/useResetOnChange";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import { EMPTY_ARRAY } from "@/shared/utils/emptyValues";
import React, { useCallback, useState } from "react";

import { useNavigate, useSearchParams } from "react-router-dom";
import { toast } from "react-toastify";
import { Box, Button, Stack, Table, TableBody, TableCell, TableHead, TablePagination, TableRow, TextField, Typography } from "@mui/material";
import api from "@/shared/api/apiClient";
import Breadcrumbs from "@/shared/components/Breadcrumbs";
import { muiFieldSx } from "@/shared/theme/formControlSizes";
import LoadingSkeleton from "@/shared/components/LoadingSkeleton";
import LoyaltySettings from "./loyalty/components/LoyaltySettings";
import AdjustPointsDialog from "./loyalty/components/AdjustPointsDialog";
import LoyaltyTiers from "./loyalty/components/LoyaltyTiers";
import LoyaltyBonusRules from "./loyalty/components/LoyaltyBonusRules";
import LoyaltyExpiring from "./loyalty/components/LoyaltyExpiring";
import { TYPE_LABELS, signedPoints } from "./loyalty/utils/loyaltyTypes";

const toNum = (value, fallback = 0) => {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : fallback;
};

const formatDate = (value) => {
  if (!value) return "--";
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return "--";
  return d.toLocaleString();
};

const TABS = [
  { key: "balances", label: "Balances" },
  { key: "transactions", label: "Transaction History" },
  { key: "expiring", label: "Expiring" },
  { key: "tiers", label: "Tiers" },
  { key: "bonuses", label: "Bonuses" },
  { key: "settings", label: "Settings" },
];
const OWN_TABS = ["settings", "tiers", "bonuses", "expiring"];

const LoyaltyManagement = () => {
  const navigate = useNavigate();
  // The tab is in the address, so Application Settings can link straight to Settings or Tiers.
  const [params, setParams] = useSearchParams();
  const activeTab = TABS.some((tab) => tab.key === params.get("tab")) ? params.get("tab") : "balances";
  const [search, setSearch] = useState("");
  const [adjusting, setAdjusting] = useState(null);
  const [reloadKey, setReloadKey] = useState(0);

  const [page, setPage] = useState(1);
  const [limit, setLimit] = useState(50);
  useResetOnChange([activeTab, search], () => setPage(1));

  const fetchLoyalty = useCallback(async ({ signal }) => {
    if (OWN_TABS.includes(activeTab)) return null;
    const paging = { page, limit, pagination_mode: "offset" };
    const response = activeTab === "balances"
      ? await api.get("/loyalty/balances", { params: { search, ...paging }, signal })
      : await api.get("/loyalty/transactions", { params: { ...paging, reload: reloadKey || undefined }, signal });
    return response.data;
  }, [activeTab, search, reloadKey, page, limit]);
  const { data, loading } = useAsyncQuery(fetchLoyalty, { onError: () => toast.error("Failed to load loyalty data") });
  const balances = activeTab === "balances" ? data?.data || EMPTY_ARRAY : EMPTY_ARRAY;
  const transactions = activeTab === "balances" ? EMPTY_ARRAY : data?.data || EMPTY_ARRAY;
  const totalPoints = toNum(data?.totalPoints, 0);

  return (
    <Box className="master-responsive" sx={{ display: "flex", flexDirection: "column", height: "100%", bgcolor: "background.default", color: "text.primary", fontSize: TYPE.small }}>
      <PageHeader
        onBack={() => navigate(-1)}
        title={<>
          <Breadcrumbs
            items={[
              { label: "CRM", onClick: () => navigate("/crm") },
              { label: "Loyalty Management" },
            ]}
          />
        </>}
        actions={<>
          {activeTab === "balances" && (
          <Typography sx={{ fontSize: "inherit", color: "text.secondary" }}>
            Total points across customers: <Box component="span" sx={{ fontWeight: 600, color: "text.primary" }}>{totalPoints}</Box>
          </Typography>
        )}
        </>}
      />

      <Stack spacing={1.5} sx={{ flex: 1, minHeight: 0, p: 2 }}>
        <Stack direction={{ xs: "column", md: "row" }} spacing={1} sx={{ alignItems: { md: "center" }, justifyContent: "space-between" }}>
          <Stack direction="row" spacing={1} sx={{ borderBottom: 1, borderColor: "divider", overflowX: "auto", "& > button": { flexShrink: 0 } }}>
            {TABS.map((tab) => (
              <Box
                component="button"
                key={tab.key}
                onClick={() => setParams({ tab: tab.key }, { replace: true })}
                sx={{
                  px: 1.5, py: 1, border: 0, borderBottom: "2px solid", fontWeight: 500, fontSize: "inherit",
                  cursor: "pointer", bgcolor: "transparent", fontFamily: "inherit",
                  ...(activeTab === tab.key
                    ? { borderBottomColor: "primary.main", color: "primary.main" }
                    : { borderBottomColor: "transparent", color: "text.secondary", "&:hover": { color: "text.primary" } }),
                }}
              >
                {tab.label}
              </Box>
            ))}
          </Stack>
          {activeTab === "balances" && (
            <TextField
              size="small"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search name, phone, or loyalty card..."
              sx={[muiFieldSx, { width: { xs: "100%", md: 256 } }]}
            />
          )}
        </Stack>

        <Box sx={{ bgcolor: "background.paper", boxShadow: 3, borderRadius: "7px", border: "1px solid", borderColor: "divider", flex: 1, overflow: "auto" }}>
          {activeTab === "settings" ? (
            <LoyaltySettings />
          ) : activeTab === "tiers" ? (
            <LoyaltyTiers />
          ) : activeTab === "bonuses" ? (
            <LoyaltyBonusRules />
          ) : activeTab === "expiring" ? (
            <LoyaltyExpiring />
          ) : loading ? (
            <LoadingSkeleton variant="table" rows={6} label="Loading loyalty" />
          ) : activeTab === "balances" ? (
            <Table sx={{ width: "100%", "& th, & td": { fontSize: "inherit" } }}>
              <TableHead sx={{ bgcolor: "action.hover", position: "sticky", top: 0 }}>
                <TableRow>
                  <TableCell sx={{ px: 1.5, py: 1 }}>Name</TableCell>
                  <TableCell sx={{ px: 1.5, py: 1 }}>Phone</TableCell>
                  <TableCell sx={{ px: 1.5, py: 1 }}>Loyalty Card</TableCell>
                  <TableCell align="right" sx={{ px: 1.5, py: 1 }}>Points</TableCell>
                  <TableCell sx={{ px: 1.5, py: 1 }}>Tier</TableCell>
                  <TableCell sx={{ px: 1.5, py: 1 }}>Loyalty</TableCell>
                  <TableCell sx={{ px: 1.5, py: 1 }} />
                </TableRow>
              </TableHead>
              <TableBody>
                {balances.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={7} align="center" sx={{ py: 3, color: "text.secondary" }}>
                      No customers found.
                    </TableCell>
                  </TableRow>
                )}
                {balances.map((row) => (
                  <TableRow
                    key={row.id}
                    sx={{ borderTop: "1px solid", borderColor: "divider", cursor: "pointer", "&:hover": { bgcolor: "action.hover" } }}
                    onClick={() => navigate(`/crm/customer/${row.id}/profile`)}
                  >
                    <TableCell sx={{ px: 1.5, py: 1 }}>{row.name}</TableCell>
                    <TableCell sx={{ px: 1.5, py: 1 }}>{row.phone || "--"}</TableCell>
                    <TableCell sx={{ px: 1.5, py: 1 }}>{row.loyalty_card_number || "--"}</TableCell>
                    <TableCell align="right" sx={{ px: 1.5, py: 1, fontWeight: 600 }}>{row.loyalty_points}</TableCell>
                    <TableCell sx={{ px: 1.5, py: 1 }}>{row.tier || "--"}</TableCell>
                    <TableCell sx={{ px: 1.5, py: 1 }}>
                      {row.disable_loyalty ? (
                        <Box component="span" sx={{ color: "text.disabled" }}>Disabled</Box>
                      ) : (
                        <Box component="span" sx={{ color: "success.main" }}>Active</Box>
                      )}
                    </TableCell>
                    <TableCell sx={{ px: 1.5, py: 0.5 }} align="right">
                      <Button size="small" onClick={(e) => { e.stopPropagation(); setAdjusting(row); }} aria-label={`Adjust points of ${row.name}`}>Adjust</Button>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          ) : (
            <Table sx={{ width: "100%", "& th, & td": { fontSize: "inherit" } }}>
              <TableHead sx={{ bgcolor: "action.hover", position: "sticky", top: 0 }}>
                <TableRow>
                  <TableCell sx={{ px: 1.5, py: 1 }}>Date</TableCell>
                  <TableCell sx={{ px: 1.5, py: 1 }}>Customer</TableCell>
                  <TableCell sx={{ px: 1.5, py: 1 }}>Type</TableCell>
                  <TableCell align="right" sx={{ px: 1.5, py: 1 }}>Points</TableCell>
                  <TableCell align="right" sx={{ px: 1.5, py: 1 }}>Amount</TableCell>
                  <TableCell sx={{ px: 1.5, py: 1 }}>Sale Invoice</TableCell>
                  <TableCell sx={{ px: 1.5, py: 1 }}>Reason</TableCell>
                  <TableCell align="right" sx={{ px: 1.5, py: 1 }}>Balance</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {transactions.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={8} align="center" sx={{ py: 3, color: "text.secondary" }}>
                      No loyalty transactions yet.
                    </TableCell>
                  </TableRow>
                )}
                {transactions.map((row) => (
                  <TableRow key={row.id} sx={{ borderTop: "1px solid", borderColor: "divider" }}>
                    <TableCell sx={{ px: 1.5, py: 1 }}>{formatDate(row.created_at)}</TableCell>
                    <TableCell sx={{ px: 1.5, py: 1 }}>{row.customer?.name || "--"}</TableCell>
                    <TableCell sx={{ px: 1.5, py: 1 }}>{TYPE_LABELS[row.type] || row.type}</TableCell>
                    <TableCell align="right" sx={{ px: 1.5, py: 1, fontWeight: 600 }}>{signedPoints(row)}</TableCell>
                    <TableCell align="right" sx={{ px: 1.5, py: 1 }}>₹{toNum(row.amount, 0).toFixed(2)}</TableCell>
                    <TableCell sx={{ px: 1.5, py: 1 }}>{row.pos_sale?.invoice_no || "--"}</TableCell>
                    <TableCell sx={{ px: 1.5, py: 1 }}>{row.reason || "--"}</TableCell>
                    <TableCell align="right" sx={{ px: 1.5, py: 1 }}>{row.balance_after}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}
        </Box>
        {!OWN_TABS.includes(activeTab) && data ? (
          <TablePagination component="div" count={toNum(data.total ?? data.pagination?.total, -1)} page={page - 1} rowsPerPage={limit}
            rowsPerPageOptions={[50, 100, 200]} onPageChange={(_, next) => setPage(next + 1)}
            onRowsPerPageChange={(event) => { setLimit(Number(event.target.value)); setPage(1); }} sx={{ flexShrink: 0 }} />
        ) : null}
      </Stack>
      {adjusting && (
        <AdjustPointsDialog customer={adjusting} onClose={() => setAdjusting(null)}
          onDone={() => { setAdjusting(null); setReloadKey((k) => k + 1); }} />
      )}
    </Box>
  );
};

export default LoyaltyManagement;
