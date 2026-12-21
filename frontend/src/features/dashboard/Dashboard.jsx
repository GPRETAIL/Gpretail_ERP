import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import { EMPTY_ARRAY, EMPTY_OBJECT } from "@/shared/utils/emptyValues.js";
import React, { lazy, Suspense, useCallback, useEffect, useMemo, useState } from "react";
import { RefreshCw, LayoutGrid, Check, RotateCcw, Eye, EyeOff, Package, Users } from "lucide-react";
import { useSelector } from "react-redux";
import { useParams } from "react-router-dom";
import { toast } from "react-toastify";
import api from "@/shared/api/apiClient";
import { LeaderboardCard } from "./components/DashboardHighlightCards";
import { DailySalesSummaryTable, SettlementDetailsTable, SupplierPaymentsTable } from "./components/DashboardTables";
import DashboardGrid from "./components/DashboardGrid";
import {
  TotalBillsCard,
  SettlementCard,
  EmployeesCard,
  StockValueCard,
} from "./components/overview/OverviewKpiGrid";
import OverviewActionRequiredCard from "./components/overview/OverviewActionRequiredCard";
import useCompanyOptions from "@/shared/hooks/useCompanyOptions";
import { setActiveStoreSelection } from "@/shared/utils/storeSelection";
import useDashboardRealtime from "./hooks/useDashboardRealtime";
import { DASHBOARD_PAGES } from "./utils/dashboardModuleTabs";
import { canAccessPath, canSwitchStores } from "@/features/auth/utils/accessControl";
import { DashboardLayoutProvider, useDashboardLayout } from "./context/DashboardLayoutContext";
import { Box, Button, MenuItem, Stack, Tab, Tabs, TextField, Typography } from "@mui/material";
import PageSkeleton from "@/shared/components/PageSkeleton";
import LoadingSkeleton from "@/shared/components/LoadingSkeleton";
import { fastMovingPath } from "./fast-moving/utils/fastMoving";

// The chart library is most of this page's download: load it after the cards and tables render.
const loadCharts = () => import("./components/DashboardCharts");
const LazyHourlySalesChart = lazy(() => loadCharts().then(module => ({ default: module.HourlySalesChart })));
const LazyDailyTrendChart = lazy(() => loadCharts().then(module => ({ default: module.DailyTrendChart })));
const HourlySalesChart = props => <Suspense fallback={<LoadingSkeleton variant="chart" height={260} />}><LazyHourlySalesChart {...props} /></Suspense>;
const DailyTrendChart = props => <Suspense fallback={<LoadingSkeleton variant="chart" height={260} />}><LazyDailyTrendChart {...props} /></Suspense>;
const WarehouseDashboardTabPane = lazy(() => import("./components/WarehouseDashboardTabPane"));
const CrmDashboardTabPane = lazy(() => import("./components/CrmDashboardTabPane"));
const SalesDashboardTabPane = lazy(() => import("./components/SalesDashboardTabPane"));
const FinanceDashboardTabPane = lazy(() => import("./components/FinanceDashboardTabPane"));
const StoreDashboardTabPane = lazy(() => import("./components/StoreDashboardTabPane"));
const MastersDashboardTabPane = lazy(() => import("./components/MastersDashboardTabPane"));
const SettingsDashboardTabPane = lazy(() => import("./components/SettingsDashboardTabPane"));
const AnalyticalDashboardTabPane = lazy(() => import("./components/AnalyticalDashboardTabPane"));
const HrDashboardTabPane = lazy(() => import("./components/HrDashboardTabPane"));

const formatYmd = (date) => {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
};

const startOfMonth = (date) => new Date(date.getFullYear(), date.getMonth(), 1);

// Derived from the same list Page Access grants from, so a tab can never be grantable but unrendered
// (or rendered but ungrantable).
const DASHBOARD_TABS = DASHBOARD_PAGES.map((page) => ({ id: page.id, label: page.name, path: page.path }));

const Dashboard = () => {
  const { editMode, setEditMode, resetLayout } = useDashboardLayout();
  const authUser = useSelector((state) => state.auth.user);
  const canChooseStore = canSwitchStores(authUser);
  const companyOptions = useCompanyOptions({
    includeAll: canChooseStore,
    allLabel: "All Stores",
  });

  // Blurs currency/quantity figures across the dashboard for screen-sharing -- persisted so it
  // survives a reload instead of silently re-exposing numbers the user deliberately hid.
  const [privacyMode, setPrivacyMode] = useState(() => localStorage.getItem("dashboardPrivacyMode") === "true");
  useEffect(() => {
    localStorage.setItem("dashboardPrivacyMode", String(privacyMode));
  }, [privacyMode]);

  const [fromDate, setFromDate] = useState(() => formatYmd(startOfMonth(new Date())));
  const [toDate, setToDate] = useState(() => formatYmd(new Date()));
  const [companyId, setCompanyId] = useState(() => (canChooseStore ? sessionStorage.getItem("activeStoreId") || "" : String(authUser?.company_id || "")));

  // Tabs the signed-in user may actually see. canAccessPath returns true for everyone not in
  // page-permission mode, so this is a no-op for owners/admins and only narrows a permissioned user.
  const visibleTabs = useMemo(
    // The HR tab also needs HRMS itself (role, page grants and the store licence's hrms section).
    () => DASHBOARD_TABS.filter((tab) => canAccessPath(tab.path, authUser) && (tab.id !== "hrms" || canAccessPath("/hrms/dashboard", authUser))),
    [authUser]
  );

  // /dashboard/warehouse, /dashboard/crm and so on open the Dashboard on that tab (the side menu links to them).
  const { tab: tabFromUrl } = useParams();
  const [activeTab, setActiveTab] = useState(() => tabFromUrl || "overview");
  const [lastTabFromUrl, setLastTabFromUrl] = useState(tabFromUrl);
  if (tabFromUrl !== lastTabFromUrl) {
    setLastTabFromUrl(tabFromUrl);
    if (tabFromUrl) setActiveTab(tabFromUrl);
  }
  // If Overview itself is not granted, land on the first tab that is, rather than an empty pane.
  if (visibleTabs.length && !visibleTabs.some(tab => tab.id === activeTab)) setActiveTab(visibleTabs[0].id);
  // Opened panes keep their local state while hidden. Only the visible pane
  // may fetch; reopening catches up using the current store/date filters.
  const [openedTabs, setOpenedTabs] = useState(() => new Set([activeTab]));
  if (!openedTabs.has(activeTab)) setOpenedTabs(previous => new Set(previous).add(activeTab));


  const fetchDashboard = useCallback(async ({ signal }) => {
      const params = {
        from: fromDate,
        to: toDate,
        timezoneOffset: new Date().getTimezoneOffset(),
      };
      if (canChooseStore) {
        if (companyId) {
          params.company_id = companyId;
        } else {
          // All Stores clears the shared selection. The server still limits reads
          // to stores assigned to this tenant. Business writes require one store.
          params.allStores = "true";
        }
      }
      const snapshotRes = await api.get("/dashboard", { params, signal });
      const snapshot = snapshotRes.data?.data || {};
    return snapshot;
  }, [companyId, fromDate, canChooseStore, toDate]);
  const { data: snapshot, loading, reload: loadDashboard } = useAsyncQuery(fetchDashboard, {
    enabled: activeTab === "overview",
    onSuccess: (data, context) => {
      if (!context.silent && Object.keys(data.errors || {}).length > 0) toast.warn("Some dashboard sections could not be loaded.");
    },
    onError: (error, context) => {
      if (!context.silent) toast.error(error.response?.data?.message || "Failed to load dashboard");
    },
  });
  const metrics = snapshot?.metrics || null;
  const charts = snapshot?.charts || null;
  const tables = snapshot?.tables || null;

  const lockedCompanyLabel = useMemo(() => {
    if (canChooseStore) return "";
    const match = companyOptions.find((row) => row.value === String(authUser?.company_id || ""));
    return match?.label || metrics?.company?.companyLabel || "Company";
  }, [authUser?.company_id, companyOptions, canChooseStore, metrics?.company?.companyLabel]);

  // Every module tab has its own "Action Required" banner surfacing that module's urgent
  // conditions -- Overview didn't have an equivalent, even though it's the first thing anyone
  // sees. Rather than re-deriving those 40-odd conditions again here, this reuses the same
  // cross-module alert scan the notification bell already runs (see NotificationController),
  // so the two stay in sync automatically instead of drifting into two parallel definitions of
  // "urgent". Kept as its own request, independent of loadDashboard's date/company params --
  // notifications aren't range-scoped -- so it can't add to the main dashboard load's timing.
  const fetchActionRequired = useCallback(async ({ signal }) => {
    const response = await api.get("/notifications", { params: { limit: 8, action_required: true }, signal });
    return response.data?.data || [];
  }, []);
  const { data: notificationItems, loading: actionRequiredLoading, reload: loadActionRequired, setData: setActionRequiredItems } = useAsyncQuery(fetchActionRequired, { enabled: activeTab === "overview" });
  const actionRequiredItems = notificationItems || EMPTY_ARRAY;

  // Optimistic local update so a clicked item's unread dot clears immediately instead of
  // waiting on a full re-fetch -- the item stays visible (it may still be genuinely unresolved),
  // just no longer marked unread.
  const handleActionRequiredItem = useCallback((id) => {
    setActionRequiredItems((prev) => prev.map((item) => (item.id === id ? { ...item, read_at: new Date().toISOString() } : item)));
  }, [setActionRequiredItems]);

  useDashboardRealtime({
    enabled: Boolean(authUser?.id) && activeTab === "overview",
    companyId: canChooseStore ? companyId : String(authUser?.company_id || ""),
    onUpdate: loadDashboard,
  });

  const totalBills = metrics?.totalBills || EMPTY_OBJECT;
  const settlements = metrics?.settlements || EMPTY_OBJECT;
  const employees = metrics?.employees || EMPTY_OBJECT;
  const stockValue = metrics?.stockValue || EMPTY_OBJECT;

  // Every card below the KPI row -- charts, tables, leaderboards alike -- is the same height,
  // matching Sales Graph/Business Trend/Settlement Details, so the Overview grid reads as one
  // uniform set of cards rather than some being taller or shorter than their neighbors depending
  // on how much data they currently have.
  const BELOW_KPI_ROW_H = 4;

  const overviewWidgets = useMemo(
    () => [
      // Each KPI card is its own grid item (not one bundled "KPI Summary" row) so it can be
      // dragged/resized independently in the layout customizer.
      {
        key: "kpi-total-bills",
        title: "Total Bills",
        component: TotalBillsCard,
        props: { totalBills, loading, privacyMode },
        defaultLayout: { x: 0, y: 0, w: 3, h: 2, minW: 2, minH: 2 },
      },
      {
        key: "kpi-settlement",
        title: "Settlement",
        component: SettlementCard,
        props: { settlements, loading, privacyMode },
        defaultLayout: { x: 3, y: 0, w: 3, h: 2, minW: 2, minH: 2 },
      },
      {
        key: "kpi-employees",
        title: "Employees",
        component: EmployeesCard,
        props: { employees, loading, privacyMode },
        defaultLayout: { x: 6, y: 0, w: 3, h: 2, minW: 2, minH: 2 },
      },
      {
        key: "kpi-stock-value",
        title: "Stock value",
        component: StockValueCard,
        props: { stockValue, loading, privacyMode },
        defaultLayout: { x: 9, y: 0, w: 3, h: 2, minW: 2, minH: 2 },
      },
      {
        key: "action-required",
        title: "Action Required",
        component: OverviewActionRequiredCard,
        props: { items: actionRequiredItems, loading: actionRequiredLoading, onItemHandled: handleActionRequiredItem },
        // Every other module tab places its own Action Required banner right after its KPI row
        // (y:0 h:2) at the same h:2 -- matched here so Overview's shifts everything below it down
        // by exactly the same 2 units those tabs already budget for it. The widget itself is
        // omitted entirely (see below) when there's nothing to show, instead of rendering an
        // empty h:2 box, so this stays sized for the common 1-row case rather than padded for
        // the rare 2-row (5-8 item) one -- that rarer case gets an internal scrollbar instead.
        defaultLayout: { x: 0, y: 2, w: 12, h: 2, minW: 6, minH: 2 },
      },
      // Charts/tables/highlights used to be 3 bundled two-card widgets, which meant the two
      // cards inside each (e.g. Sales Graph and Business Trend) could only be dragged, resized,
      // or hidden together. Split into one grid item per card -- so each is independently
      // draggable/removable like every KPI card already is, matching the pattern every other
      // tab's dashboard (Crm/Finance/Sales/...) already uses.
      {
        key: "chart-hourly-sales",
        title: "Sales Graph (Hourly)",
        component: HourlySalesChart,
        props: { chart: charts?.hourlySales, loading, privacyMode },
        defaultLayout: { x: 0, y: 4, w: 6, h: 4, minW: 4, minH: 3 },
      },
      {
        key: "chart-daily-trend",
        title: "Business Trend (Daily)",
        component: DailyTrendChart,
        props: { chart: charts?.dailyTrend, loading, privacyMode },
        defaultLayout: { x: 6, y: 4, w: 6, h: 4, minW: 4, minH: 3 },
      },
      {
        key: "table-daily-sales-summary",
        title: "Daily Sales Summary",
        component: DailySalesSummaryTable,
        props: { table: tables?.dailySalesSummary, loading, privacyMode },
        defaultLayout: { x: 0, y: 8, w: 6, h: BELOW_KPI_ROW_H, minW: 4, minH: 3 },
      },
      {
        key: "table-settlement-details",
        title: "Settlement Details",
        component: SettlementDetailsTable,
        props: { table: tables?.settlementDetails, loading, privacyMode },
        defaultLayout: { x: 6, y: 8, w: 6, h: BELOW_KPI_ROW_H, minW: 4, minH: 3 },
      },
      {
        key: "highlight-fast-moving-products",
        title: "Fast Moving Products",
        component: LeaderboardCard,
        props: {
          table: tables?.fastMovingSection || tables?.topSellingItems,
          defaultTitle: "Fast Moving Products",
          icon: Package,
          emptyMessage: "No product sales in this range",
          loading,
          privacyMode,
          viewAllPath: fastMovingPath(fromDate, toDate),
          viewAllLabel: "View All Products",
        },
        defaultLayout: { x: 0, y: 8 + BELOW_KPI_ROW_H, w: 6, h: BELOW_KPI_ROW_H, minW: 4, minH: 3 },
      },
      {
        key: "highlight-sales-person-of-the-day",
        title: "Sales Person of the Day",
        component: LeaderboardCard,
        props: {
          table: tables?.salesPersonOfTheDay || tables?.topCustomers,
          defaultTitle: "Sales Person of the Day",
          icon: Users,
          emptyMessage: "No salesman sales in this range",
          loading,
          privacyMode,
          viewAllPath: "/sales/reports?report=sales_report_salesman_wise",
          viewAllLabel: "View All",
        },
        defaultLayout: { x: 6, y: 8 + BELOW_KPI_ROW_H, w: 6, h: BELOW_KPI_ROW_H, minW: 4, minH: 3 },
      },
      {
        key: "table-supplier-payments",
        title: "Supplier Payments",
        component: SupplierPaymentsTable,
        props: { table: tables?.supplierPayments, loading, privacyMode },
        // Full width, below both Fast Moving Products and Sales Person of the Day -- six columns
        // need more room than either half-width card above it, and slightly taller (h:5, not the
        // usual 4) since it can carry up to 15 rows rather than a leaderboard's top-5.
        defaultLayout: { x: 0, y: 8 + BELOW_KPI_ROW_H * 2, w: 12, h: 5, minW: 6, minH: 4 },
      },
    ].filter((widget) => {
      // Skip Action Required entirely once we know it's empty, instead of rendering an empty
      // h:2 box -- while it's still loading, keep it (it briefly shows a "Loading..." state
      // rather than popping in after the fetch resolves).
      if (widget.key !== "action-required") return true;
      return actionRequiredLoading || actionRequiredItems.length > 0;
    }),
    [
      totalBills, settlements, employees, stockValue, loading, charts, tables, privacyMode,
      actionRequiredItems, actionRequiredLoading, handleActionRequiredItem, fromDate, toDate,
    ]
  );

  return (
    <Box sx={{ height: "100%", minHeight: 0, overflowY: "auto", bgcolor: "background.default" }}>
      <Stack spacing={3} sx={{ width: "100%", minWidth: 0, px: 2.5, py: 2 }}>
      <Box sx={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 1.5, flexWrap: "wrap" }}>
        <Typography variant="h5" component="h1" sx={{ fontWeight: 700, color: "text.primary" }}>
          Dashboard
        </Typography>
        <Stack direction="row" spacing={1} sx={{ alignItems: "center", flexWrap: "wrap" }}>
          <Button
            type="button"
            onClick={() => setEditMode((prev) => !prev)}
            variant={editMode ? "contained" : "outlined"}
            startIcon={editMode ? <Check size={16} /> : <LayoutGrid size={16} />}
            aria-label="Toggle dashboard layout customization"
            sx={editMode
              ? { bgcolor: "#4f46e5", borderColor: "#4f46e5", textTransform: "none", "&:hover": { bgcolor: "#4338ca", borderColor: "#4338ca" } }
              : { textTransform: "none", borderColor: "divider", color: "text.secondary" }}
          >
            {editMode ? "Done Customizing" : "Customize Layout"}
          </Button>
          <Button
            type="button"
            onClick={() => setPrivacyMode((prev) => !prev)}
            variant={privacyMode ? "contained" : "outlined"}
            startIcon={privacyMode ? <EyeOff size={16} /> : <Eye size={16} />}
            aria-label="Toggle privacy mode (blur amounts)"
            title="Blur bill amounts, stock value, and other figures"
            sx={privacyMode
              ? { bgcolor: "#4f46e5", borderColor: "#4f46e5", textTransform: "none", "&:hover": { bgcolor: "#4338ca", borderColor: "#4338ca" } }
              : { textTransform: "none", borderColor: "divider", color: "text.secondary" }}
          >
            Privacy
          </Button>
          {editMode && (
            <Button
              type="button"
              onClick={() => resetLayout(activeTab)}
              variant="outlined"
              startIcon={<RotateCcw size={16} />}
              aria-label="Reset this tab's layout to default"
              title="Reset this tab's layout to default"
              sx={{ textTransform: "none", borderColor: "divider", color: "text.secondary" }}
            >
              Reset Layout
            </Button>
          )}
          <Button
            type="button"
            onClick={() => {
              if (activeTab === "overview") {
                loadDashboard();
                loadActionRequired();
              } else {
                window.dispatchEvent(new Event("vx:dashboard-refresh"));
              }
            }}
            disabled={loading}
            variant="outlined"
            startIcon={<RefreshCw size={16} style={loading ? { animation: "app-spin 1s linear infinite" } : undefined} />}
            aria-label="Refresh dashboard"
            sx={{ textTransform: "none", borderColor: "divider", color: "text.secondary" }}
          >
            Refresh
          </Button>
        </Stack>
      </Box>

      <Stack
        direction={{ xs: "column", lg: "row" }}
        spacing={1.5}
        sx={{ alignItems: { lg: "flex-end" }, justifyContent: { lg: "space-between" } }}
      >
        <Stack direction={{ xs: "column", sm: "row" }} spacing={1.5} sx={{ alignItems: { sm: "flex-end" } }}>
          <TextField
            type="date"
            label="From"
            size="small"
            value={fromDate}
            onChange={(event) => setFromDate(event.target.value)}
            sx={{ minWidth: 160 }}
            slotProps={{ inputLabel: { shrink: true } }}
          />
          <TextField
            type="date"
            label="To"
            size="small"
            value={toDate}
            onChange={(event) => setToDate(event.target.value)}
            sx={{ minWidth: 160 }}
            slotProps={{ inputLabel: { shrink: true } }}
          />
        </Stack>

        <Box sx={{ width: "100%", maxWidth: { lg: 288 } }}>
          {canChooseStore ? (
            <TextField
              select
              label="Company"
              size="small"
              fullWidth
              // The saved store shows once the store list has loaded; until then the picker is blank.
              value={companyOptions.find((row) => String(row.value) === String(companyId))?.value ?? ""}
              onChange={(event) => {
                const nextStore = event.target.value;
                setActiveStoreSelection(nextStore);
                setCompanyId(nextStore);
                // Same full context switch as the navbar: refetch auth, entitlements,
                // routing and all opened dashboard modules for the selected store.
                window.location.reload();
              }}
              slotProps={{ inputLabel: { shrink: true }, select: { displayEmpty: true } }}
            >
              {companyOptions.map((row) => (
                <MenuItem key={row.value || "all"} value={row.value}>
                  {row.label}
                </MenuItem>
              ))}
            </TextField>
          ) : (
            <TextField
              label="Company"
              size="small"
              fullWidth
              value={lockedCompanyLabel}
              slotProps={{ input: { readOnly: true }, inputLabel: { shrink: true } }}
            />
          )}
        </Box>
      </Stack>

      <Box sx={{ borderBottom: 1, borderColor: "divider" }}>
        <Tabs
          value={activeTab}
          onChange={(event, value) => setActiveTab(value)}
          variant="scrollable"
          scrollButtons="auto"
          allowScrollButtonsMobile
          sx={{
            minHeight: 40,
            "& .MuiTab-root": { textTransform: "none", fontWeight: 500, fontSize: 14, minHeight: 40, color: "text.secondary" },
            "& .Mui-selected": { color: "#4f46e5 !important" },
            "& .MuiTabs-indicator": { bgcolor: "#4f46e5" },
          }}
        >
          {visibleTabs.map((tab) => (
            <Tab key={tab.id} value={tab.id} label={tab.label} />
          ))}
        </Tabs>
      </Box>

      <Suspense fallback={<PageSkeleton rows={6} />}>
      <Box sx={{ display: activeTab === "overview" ? "block" : "none" }}>
        <DashboardGrid tabKey="overview" widgets={overviewWidgets} />
      </Box>

      {openedTabs.has("store") && (
        <Box sx={{ display: activeTab === "store" ? "block" : "none" }}>
          <StoreDashboardTabPane
            active={activeTab === "store"}
            fromDate={fromDate}
            toDate={toDate}
            privacyMode={privacyMode}
          />
        </Box>
      )}

      {openedTabs.has("warehouse") && (
        <Box sx={{ display: activeTab === "warehouse" ? "block" : "none" }}>
          <WarehouseDashboardTabPane
            active={activeTab === "warehouse"}
            fromDate={fromDate}
            toDate={toDate}
            companyId={companyId}
            privacyMode={privacyMode}
          />
        </Box>
      )}

      {openedTabs.has("crm") && (
        <Box sx={{ display: activeTab === "crm" ? "block" : "none" }}>
          <CrmDashboardTabPane
            active={activeTab === "crm"}
            fromDate={fromDate}
            toDate={toDate}
            companyId={companyId}
            privacyMode={privacyMode}
          />
        </Box>
      )}

      {openedTabs.has("sales") && (
        <Box sx={{ display: activeTab === "sales" ? "block" : "none" }}>
          <SalesDashboardTabPane
            active={activeTab === "sales"}
            fromDate={fromDate}
            toDate={toDate}
            companyId={companyId}
            privacyMode={privacyMode}
          />
        </Box>
      )}

      {openedTabs.has("finance") && (
        <Box sx={{ display: activeTab === "finance" ? "block" : "none" }}>
          <FinanceDashboardTabPane
            active={activeTab === "finance"}
            fromDate={fromDate}
            toDate={toDate}
            companyId={companyId}
            privacyMode={privacyMode}
          />
        </Box>
      )}

      {openedTabs.has("masters") && (
        <Box sx={{ display: activeTab === "masters" ? "block" : "none" }}>
          <MastersDashboardTabPane
            active={activeTab === "masters"}
            companyId={companyId}
            privacyMode={privacyMode}
          />
        </Box>
      )}

      {openedTabs.has("settings") && (
        <Box sx={{ display: activeTab === "settings" ? "block" : "none" }}>
          <SettingsDashboardTabPane
            active={activeTab === "settings"}
            companyId={companyId}
            privacyMode={privacyMode}
          />
        </Box>
      )}

      {openedTabs.has("hrms") && (
        <Box sx={{ display: activeTab === "hrms" ? "block" : "none" }}>
          <HrDashboardTabPane
            active={activeTab === "hrms"}
            fromDate={fromDate}
            toDate={toDate}
            privacyMode={privacyMode}
          />
        </Box>
      )}

      {openedTabs.has("analytical") && (
        <Box sx={{ display: activeTab === "analytical" ? "block" : "none" }}>
          <AnalyticalDashboardTabPane
            active={activeTab === "analytical"}
            fromDate={fromDate}
            toDate={toDate}
            companyId={companyId}
            privacyMode={privacyMode}
          />
        </Box>
      )}
      </Suspense>
      </Stack>
    </Box>
  );
};

export default function DashboardPage() {
  return (
    <DashboardLayoutProvider>
      <Dashboard />
    </DashboardLayoutProvider>
  );
}
