import React, { useState, useEffect, useCallback, useRef } from "react";
import { RefreshCw } from "lucide-react";
import { Alert, Box, Button, Typography } from "@mui/material";
import { useSelector, useDispatch } from "react-redux";
import { useNavigate } from "react-router-dom";
import { logoutUser } from "@/features/auth/authSlice";
import useAppInit from "./hooks/useAppInit";
import useNetworkStatus from "./hooks/useNetworkStatus";
import Splash from "./components/Splash";
import MobileHeader from "./components/MobileHeader";
import BottomNav from "./components/BottomNav";
import OfflineBanner from "./components/OfflineBanner";
import PwaUpdateBanner from "./components/PwaUpdateBanner";
import NotificationsModal from "./components/NotificationsModal";
import PlatformNotificationBanner from "@/features/notifications/components/PlatformNotificationBanner";
import UserProfileModal from "./components/UserProfileModal";
import GlobalSearchModal from "./components/GlobalSearchModal";
import SyncCenterModal from "./components/SyncCenterModal";
import DashboardScreen from "./screens/DashboardScreen";
import ModulesScreen from "./screens/ModulesScreen";
import SalesScreen from "./screens/SalesScreen";
import SaleDetailScreen from "./screens/SaleDetailScreen";
import PurchaseDetailScreen from "./screens/PurchaseDetailScreen";
import SupplierDetailScreen from "./screens/SupplierDetailScreen";
import CustomersScreen from "./screens/CustomersScreen";
import CustomerDetailScreen from "./screens/CustomerDetailScreen";
import ReturnDetailScreen from "./screens/ReturnDetailScreen";
import CreateInvoiceScreen from "./screens/CreateInvoiceScreen";
import PurchaseScreen from "./screens/PurchaseScreen";
import ReturnsScreen from "./screens/ReturnsScreen";
import InventoryScreen from "./screens/InventoryScreen";
import ProductDetailScreen from "./screens/ProductDetailScreen";
import SupplierDuesScreen from "./screens/SupplierDuesScreen";
import DealerDuesScreen from "./screens/DealerDuesScreen";
import { RequireOneStore } from "./components/StoreRequiredSheet";
import DealerInvoicesScreen from "./screens/DealerInvoicesScreen";
import SuppliersScreen from "./screens/SuppliersScreen";
import ApprovalsScreen from "./screens/ApprovalsScreen";
import FastMovingScreen from "./screens/FastMovingScreen";
import SalesSummaryScreen from "./screens/SalesSummaryScreen";
import PurchaseSummaryScreen from "./screens/PurchaseSummaryScreen";
import ReportsScreen from "./screens/ReportsScreen";
import ReportDetailScreen from "./screens/ReportDetailScreen";
import SettingsScreen from "./screens/SettingsScreen";
import MobileLoginScreen from "./screens/MobileLoginScreen";
import { processSyncQueue } from "./offline/syncManager";
import useAppLock from "./security/useAppLock";
import useBiometrics from "./security/useBiometrics";
import AppLockScreen from "./security/AppLockScreen";
import PrivacyScreen from "./security/PrivacyScreen";
import usePullToRefresh from "./hooks/usePullToRefresh";
import useHaptics from "./hooks/useHaptics";
import useDisplayPrefs from "./hooks/useDisplayPrefs";
import { isPageGatedForRole } from "./utils/rolePermissions";
import MobileAccessGate from "./components/MobileAccessGate";
import { canOpenMobileScreen, useMobileAccess } from "./utils/mobileAccessContext";
import "./workspace.css";
import ErrorBoundary from "@/shared/components/ErrorBoundary";
import AddProductScreen from "./screens/AddProductScreen";
import NewPurchaseScreen from "./screens/NewPurchaseScreen";
import ScanInvoiceScreen from "./screens/ScanInvoiceScreen";
import LrEntryScreen from "./screens/LrEntryScreen";
import InvoiceEntryScreen from "./screens/InvoiceEntryScreen";
import InventoryEntryScreen from "./screens/InventoryEntryScreen";
import BarcodesScreen from "./screens/BarcodesScreen";
import BusinessProfileScreen from "./screens/BusinessProfileScreen";

// Screen title map
const TITLES = {
  dashboard: "Dashboard",
  modules: "Modules",
  sales: "Sales Invoices",
  create_invoice: "Create Invoice",
  purchase: "Purchase Invoices",
  returns: "Return Invoices",
  inventory: "Inventory Summary",
  product_details: "Product Details",
  supplier_dues: "Supplier Dues",
  dealer_dues: "Dealer Dues",
  dealer_invoices: "Dealer Invoices",
  fast_moving: "Fast Moving Products",
  sales_summary: "Sales Summary",
  purchase_summary: "Purchase Summary",
  reports: "Reports",
  report_profit_loss: "Profit & Loss",
  report_gst: "GST Report",
  report_receivables: "Receivables Report",
  settings: "Settings",
  customers: "Customers",
  sale_detail: "Invoice",
  purchase_detail: "Purchase Bill",
  supplier_detail: "Supplier",
  customer_detail: "Customer",
  return_detail: "Return",
  suppliers: "Suppliers",
  expenses: "Expenses",
  approvals: "Pending Approvals",
  add_product: "Add Product",
  new_purchase: "Direct Purchase",
  scan_invoice: "Invoice AI",
  lr_entry: "LR Entry",
  invoice_entry: "Invoice Entry",
  inventory_entry: "Inventory Entry",
  barcodes: "Barcodes",
  business_profile: "Business Profile",
};

// Root-level screens where we don't show a back button
// Only Dashboard and Modules are true "home" screens with nothing logical to
// go back to. Sales/Purchase/Inventory used to be listed here too because
// they're also reachable directly from the bottom nav, but they're now also
// drill-down destinations from Dashboard cards - suppressing their back
// button meant there was no way back except re-tapping the bottom nav.
const ROOT_SCREENS = new Set(["dashboard", "modules"]);

// A record page (one invoice, bill, supplier...) is allowed to whoever may open its list.
const ACCESS_KEY = { sale_detail: "sales", purchase_detail: "purchase", supplier_detail: "suppliers", customer_detail: "customers", return_detail: "returns" };
const accessKey = (page) => ACCESS_KEY[page] || page;

// Attendance, leave, payslips, claims and tax are personal employee screens. They live in the HR (staff) app, which
// has its own sign-in; the business app sends anyone who asks for them there.
const HR_APP_PAGES = new Set(["attendance", "leave", "payslips", "claims", "tax", "hr_app"]);

/**
 * Vynerix ERP — Dedicated Mobile Application Root
 */
function MobileWorkspace() {
  const mobileAccess = useMobileAccess();
  const isAuthenticated = useSelector((s) => s.auth.isAuthenticated);
  const authUser = useSelector((s) => s.auth.user);
  const dispatch = useDispatch();
  const _appNavigate = useNavigate();
  const { ready, progress } = useAppInit();
  const { isOnline, wasOffline } = useNetworkStatus();

  // Navigation state
  const [page, setPage] = useState("dashboard");
  const [selectedProduct, setSelectedProduct] = useState(null);
  const [record, setRecord] = useState(null); // the record shown on a detail page: { type, id, kind }
  const [isNotificationsOpen, setIsNotificationsOpen] = useState(() => new URLSearchParams(window.location.search).get("notifications") === "1");
  const [isUserMenuOpen, setIsUserMenuOpen] = useState(false);
  const [isSearchOpen, setIsSearchOpen] = useState(false);
  const [isSyncCenterOpen, setIsSyncCenterOpen] = useState(false);
  const [showExitToast, setShowExitToast] = useState(false);

  const userName = authUser?.name || authUser?.username || "Admin";

  // Tracks how many in-app screens deep we are (0 = a root screen with
  // nothing to go back to). A plain ref, not state -- read from event
  // handlers that must always see the latest value, not whatever it was
  // when the effect below first ran.
  const depthRef = useRef(0);

  // Check supplier payment alerts and process pending sync queue on startup
  useEffect(() => {
    if (ready && isAuthenticated) {
      processSyncQueue();
    }
  }, [ready, isAuthenticated]);

  // Android hardware/gesture back button support.
  //
  // First attempt (shipped separately) pushed a guard history entry on
  // mount and re-pushed one from inside the popstate handler on every back
  // press. That worked for the hardware back button but a real edge-swipe
  // on a physical device blew straight through it and exited the whole
  // app. Root cause: Chrome's "History Manipulation Intervention" marks
  // any history entry added *without active user activation* (a mount
  // effect, or code running inside a popstate handler, both count as no
  // activation) as skippable -- back navigation jumps straight past all
  // such entries instead of stopping on them. Entries pushed synchronously
  // inside a real onClick handler DO carry activation and are never
  // skipped, which is why simulating back presses via history.back() in
  // testing looked fine (that JS API is explicitly exempt) while a real
  // swipe wasn't.
  //
  // Fix: push a real, depth-tagged history entry for every in-app
  // navigation *inside the click handler that causes it* (navigateTo/
  // goBack below), so the entries between "here" and "outside the app"
  // are never skippable and back navigation reliably lands one screen at
  // a time. A best-effort floor entry is also seeded on mount and on the
  // very first tap/touch anywhere (the latter does carry activation) so
  // there's something non-skippable to land on even before the user has
  // navigated anywhere. The double-back-to-exit toast still re-pushes a
  // guard from inside the handler for the *first* press at the root
  // screen -- if a subsequent swipe skips straight past that too, the
  // net effect is just exiting one press sooner, never worse than before.
  useEffect(() => {
    if (!ready || !isAuthenticated) return;

    const pushFloor = () => window.history.pushState({ vxPage: "dashboard", vxDepth: 0 }, "");
    pushFloor();

    const seedOnFirstTouch = () => {
      pushFloor();
      window.removeEventListener("pointerdown", seedOnFirstTouch, true);
    };
    window.addEventListener("pointerdown", seedOnFirstTouch, true);

    let exitArmed = false;
    let exitTimer = null;

    const handlePopState = (event) => {
      const state = event.state;

      // A real, depth-tagged in-app entry - restore exactly what it says.
      if (state && typeof state.vxDepth === "number" && state.vxDepth > 0) {
        depthRef.current = state.vxDepth;
        setPage(state.vxPage);
        setRecord(state.vxRecord || null);
        return;
      }

      // Landed at (or below) the floor - nothing left to go back to in-app.
      depthRef.current = 0;
      if (state?.vxPage) setPage(state.vxPage);

      if (!exitArmed) {
        exitArmed = true;
        setShowExitToast(true);
        pushFloor();
        exitTimer = setTimeout(() => {
          exitArmed = false;
          setShowExitToast(false);
        }, 2000);
        return;
      }

      // Second press while armed: let this back navigation actually go
      // through instead of re-arming - the browser/PWA shell then exits.
      clearTimeout(exitTimer);
      setShowExitToast(false);
    };

    window.addEventListener("popstate", handlePopState);
    return () => {
      window.removeEventListener("popstate", handlePopState);
      window.removeEventListener("pointerdown", seedOnFirstTouch, true);
      clearTimeout(exitTimer);
    };
  }, [ready, isAuthenticated]);

  const navigateTo = useCallback((target, recordToOpen) => {
    if (HR_APP_PAGES.has(target)) {
      window.location.assign("/hr");
      return;
    }
    // BottomNav/ModulesScreen/SettingsScreen already hide the entry points
    // a restricted role shouldn't see, but Dashboard quick-action buttons
    // and a couple of other shortcuts still link straight to these pages -
    // this is the single choke-point that catches those too.
    const safeTarget = (!mobileAccess && isPageGatedForRole(accessKey(target), authUser?.role)) || !canOpenMobileScreen(mobileAccess?.screens, accessKey(target)) ? "modules" : target;
    const nextDepth = depthRef.current + 1;
    depthRef.current = nextDepth;
    // The record goes into the history entry too, so Back returns to the record that was open before (supplier > bill > back).
    window.history.pushState({ vxPage: safeTarget, vxDepth: nextDepth, vxRecord: recordToOpen || null }, "");
    setRecord(recordToOpen || null);
    setPage(safeTarget);
    window.scrollTo({ top: 0, behavior: "smooth" });
  }, [authUser, mobileAccess]);

  // Opens one invoice, bill, supplier, customer or return as a full page. kind: which kind of purchase bill.
  const openRecord = useCallback((type, id, kind) => navigateTo(`${type}_detail`, { type, id, kind }), [navigateTo]);

  const goBack = useCallback(() => {
    if (depthRef.current > 0) window.history.back();
  }, []);

  const handleLogout = useCallback(() => {
    depthRef.current = 0;
    window.history.pushState({ vxPage: "dashboard", vxDepth: 0 }, "");
    dispatch(logoutUser());
    setPage("dashboard");
  }, [dispatch]);

  const triggerInstall = useCallback(() => {
    window.dispatchEvent(new CustomEvent("pwa-show-install-prompt"));
  }, []);

  const appLock = useAppLock();
  const biometrics = useBiometrics();
  const displayPrefs = useDisplayPrefs();
  const { vibrate } = useHaptics();
  const workspaceClass = displayPrefs.highContrast ? "vx-workspace vx-high-contrast" : "vx-workspace";
  const workspaceStyle = { zoom: displayPrefs.zoom };

  // Dispatches the same event screens already listen for to refresh their
  // own data (Dashboard, Suppliers, Inventory, Purchase, Sales) -- pull-
  // to-refresh just becomes another trigger for the exact same refetch,
  // with a floor delay so the spinner doesn't flash-and-vanish when the
  // refetch itself is fast.
  const handlePullRefresh = useCallback(async () => {
    vibrate("tap");
    window.dispatchEvent(new CustomEvent("vx-pull-refresh"));
    await new Promise((resolve) => setTimeout(resolve, 500));
  }, [vibrate]);

  const { pullDistance, isRefreshing, threshold } = usePullToRefresh(handlePullRefresh);

  // Forgot-PIN recovery falls back to real server re-auth: there's no way
  // to verify a PIN the user has forgotten, so this clears the local lock
  // unconditionally and forces a fresh login instead.
  const handleForgotPin = useCallback(() => {
    appLock.resetPinUnconditionally();
    biometrics.disable();
    handleLogout();
  }, [appLock, biometrics, handleLogout]);

  // Show splash until initialization is complete
  // Wrapped in .vx-workspace (matching the login/main branches below) so the
  // global desktop CSS guard `body:not(:has(.vx-workspace)) h1 {...}` doesn't
  // match and shrink the splash wordmark before the real app shell mounts.
  if (!ready) {
    return (
      <Box className={workspaceClass} style={workspaceStyle}>
        <Splash progress={progress} />
        <PrivacyScreen visible={appLock.isHidden} />
      </Box>
    );
  }

  // If not authenticated after splash, show dedicated mobile login
  if (!isAuthenticated) {
    return (
      <Box className={workspaceClass} sx={{ minHeight: "100vh", bgcolor: "#f8fafc" }} style={workspaceStyle}>
        <MobileLoginScreen onLoginSuccess={() => setPage("dashboard")} />
        <PrivacyScreen visible={appLock.isHidden} />
      </Box>
    );
  }

  // Device PIN lock (if the user has set one up) gates the rest of the app
  // shell on every fresh page load, and again after being backgrounded past
  // the configured auto-lock duration. Skipped entirely if no PIN is set.
  if (appLock.isPinSet && appLock.isLocked) {
    return (
      <Box className={workspaceClass} style={workspaceStyle}>
        <AppLockScreen appLock={appLock} biometrics={biometrics} onForgotPin={handleForgotPin} />
        <PrivacyScreen visible={appLock.isHidden} />
      </Box>
    );
  }

  // navigateTo always increments depthRef before setting a non-root page, so
  // being on a non-root screen implies there's always something to go back
  // to -- no separate depth check needed here.
  const canGoBack = !ROOT_SCREENS.has(page);
  const visiblePage = canOpenMobileScreen(mobileAccess?.screens, accessKey(page)) ? page : "modules";

  return (
    <Box className={workspaceClass} style={workspaceStyle}>
      {/* Mobile Header */}
      <MobileHeader
        title={TITLES[visiblePage] || "Vynerix ERP"}
        canGoBack={canGoBack}
        onBack={goBack}
        userName={userName}
        onOpenNotifications={() => setIsNotificationsOpen(true)}
        onOpenUserMenu={() => setIsUserMenuOpen(true)}
      />

      {!appLock.isHidden && <PlatformNotificationBanner onView={() => setIsNotificationsOpen(true)} />}

      {/* Offline Banner */}
      <OfflineBanner isOnline={isOnline} wasOffline={wasOffline} />
      {mobileAccess?.store.renewal_due && <Alert severity="warning">
        Store subscription expires on {new Date(mobileAccess.store.expires_at).toLocaleDateString()}.
        {authUser?.is_tenant_admin ? <Button size="small" href={mobileAccess.portalUrl || "https://company.gpsoftware.in/login"}>Renew subscription</Button> : " Contact your Tenant Administrator to renew."}
      </Alert>}

      {/* PWA Update Notification */}
      <PwaUpdateBanner />

      {/* Supplier Payment & Stock Alerts Drawer Modal */}
      <NotificationsModal
        isOpen={isNotificationsOpen}
        onClose={() => setIsNotificationsOpen(false)}
      />

      {/* User Profile & Quick Actions Sheet Modal */}
      <UserProfileModal
        isOpen={isUserMenuOpen}
        onClose={() => setIsUserMenuOpen(false)}
        user={authUser}
        onNavigate={navigateTo}
        onLogout={handleLogout}
        onTriggerPwa={triggerInstall}
      />

      {/* Global Search across Products, Customers, Invoices, Suppliers */}
      {isSearchOpen && (
        <GlobalSearchModal onClose={() => setIsSearchOpen(false)} onNavigate={navigateTo} onOpenRecord={openRecord} />
      )}

      {/* Sync Center - pending offline changes, manual retry */}
      <SyncCenterModal isOpen={isSyncCenterOpen} onClose={() => setIsSyncCenterOpen(false)} />

      {/* Pull-to-Refresh Indicator */}
      {(pullDistance > 0 || isRefreshing) && (
        <Box
          sx={{ display: "flex", alignItems: "center", justifyContent: "center", overflow: "hidden", transition: "height 0.2s, opacity 0.2s" }}
          style={{
            height: isRefreshing ? 40 : pullDistance,
            opacity: Math.min((isRefreshing ? threshold : pullDistance) / threshold, 1),
          }}
        >
          <RefreshCw
            size={18}
            style={{
              color: "#4f46e5",
              ...(isRefreshing ? { animation: "app-spin 1s linear infinite" } : { transform: `rotate(${Math.min(pullDistance / threshold, 1) * 360}deg)` }),
            }}
          />
        </Box>
      )}

      {/* Main Content Area */}
      <Box component="main" className="vx-ws-main" style={{ paddingBottom: 80 }}>
        <ErrorBoundary variant="page" where={`app:${visiblePage}`} resetKeys={[visiblePage]}>
        {visiblePage === "dashboard" && (
          <DashboardScreen
            onNavigate={navigateTo}
            onOpenSearch={() => setIsSearchOpen(true)}
            onOpenSyncCenter={() => setIsSyncCenterOpen(true)}
            authUser={authUser}
          />
        )}

        {visiblePage === "modules" && (
          <ModulesScreen onNavigate={navigateTo} authUser={authUser} />
        )}

        {visiblePage === "sales" && (
          <SalesScreen onNavigate={navigateTo} onOpenRecord={openRecord} />
        )}

        {visiblePage === "create_invoice" && (
          <RequireOneStore screen="create_invoice"><CreateInvoiceScreen onBack={goBack} /></RequireOneStore>
        )}

        {visiblePage === "purchase" && (
          <PurchaseScreen onNavigate={navigateTo} onOpenRecord={openRecord} />
        )}

        {visiblePage === "returns" && <ReturnsScreen onOpenRecord={openRecord} />}

        {visiblePage === "add_product" && <RequireOneStore screen="add_product"><AddProductScreen onDone={goBack} /></RequireOneStore>}

        {visiblePage === "new_purchase" && <RequireOneStore screen="new_purchase"><NewPurchaseScreen onDone={goBack} onNavigate={navigateTo} /></RequireOneStore>}

        {visiblePage === "business_profile" && <RequireOneStore screen="business_profile"><BusinessProfileScreen /></RequireOneStore>}

        {visiblePage === "scan_invoice" && <RequireOneStore screen="scan_invoice"><ScanInvoiceScreen onDone={goBack} /></RequireOneStore>}
        {visiblePage === "lr_entry" && <RequireOneStore screen="lr_entry"><LrEntryScreen onNavigate={navigateTo} /></RequireOneStore>}
        {visiblePage === "invoice_entry" && <RequireOneStore screen="invoice_entry"><InvoiceEntryScreen key={record?.id || "new"} record={record} onNavigate={navigateTo} /></RequireOneStore>}
        {visiblePage === "inventory_entry" && <RequireOneStore screen="inventory_entry"><InventoryEntryScreen key={record?.id || "new"} record={record} onNavigate={navigateTo} /></RequireOneStore>}
        {visiblePage === "barcodes" && <RequireOneStore screen="barcodes"><BarcodesScreen key={record?.kind ? `${record.kind}-${record.id}` : "list"} record={record} onNavigate={navigateTo} /></RequireOneStore>}

        {visiblePage === "sale_detail" && record?.type === "sale" && <SaleDetailScreen key={record.id} saleId={record.id} />}

        {visiblePage === "purchase_detail" && record?.type === "purchase" && (
          <PurchaseDetailScreen key={`${record.kind}-${record.id}`} id={record.id} kind={record.kind === "invoice" ? "invoice" : "direct"} onOpenSupplier={(supplierId) => openRecord("supplier", supplierId)} />
        )}

        {visiblePage === "customers" && <CustomersScreen onOpenCustomer={(customerId) => openRecord("customer", customerId)} />}

        {visiblePage === "customer_detail" && record?.type === "customer" && <CustomerDetailScreen key={record.id} customerId={record.id} onOpenSale={(saleId) => openRecord("sale", saleId)} />}

        {visiblePage === "return_detail" && record?.type === "return" && <ReturnDetailScreen key={record.id} returnId={record.id} />}

        {visiblePage === "inventory" && (
          <InventoryScreen
            onNavigate={navigateTo}
            onSelectProduct={(p) => {
              setSelectedProduct(p);
              navigateTo("product_details");
            }}
          />
        )}

        {visiblePage === "product_details" && (
          <ProductDetailScreen product={selectedProduct} onBack={goBack} />
        )}

        {visiblePage === "suppliers" && <SuppliersScreen onNavigate={navigateTo} onOpenRecord={openRecord} />}

        {visiblePage === "supplier_detail" && record?.type === "supplier" && (
          <SupplierDetailScreen key={record.id} supplierId={record.id} onOpenBill={(kind, billId) => openRecord("purchase", billId, kind)} />
        )}

        {visiblePage === "supplier_dues" && <SupplierDuesScreen />}

        {visiblePage === "dealer_dues" && <RequireOneStore screen="dealer_dues"><DealerDuesScreen /></RequireOneStore>}

        {visiblePage === "dealer_invoices" && <DealerInvoicesScreen />}

        {visiblePage === "fast_moving" && <FastMovingScreen />}

        {visiblePage === "sales_summary" && <SalesSummaryScreen />}

        {visiblePage === "purchase_summary" && <PurchaseSummaryScreen />}

        {visiblePage === "reports" && <ReportsScreen onNavigate={navigateTo} />}

        {(visiblePage === "report_profit_loss" || visiblePage === "report_gst" || visiblePage === "report_receivables") && (
          <ReportDetailScreen reportType={page.replace("report_", "")} />
        )}

        {visiblePage === "settings" && (
          <SettingsScreen
            onLogout={handleLogout}
            onTriggerPwa={triggerInstall}
            appLock={appLock}
            biometrics={biometrics}
            onOpenSyncCenter={() => setIsSyncCenterOpen(true)}
            authUser={authUser}
            displayPrefs={displayPrefs}
            onNavigate={navigateTo}
          />
        )}

        {visiblePage === "approvals" && <ApprovalsScreen />}
        </ErrorBoundary>
      </Box>

      {/* "Press back again to exit" -- shown for 2s after a back press at
          the root screen with nothing left to go back to in-app. */}
      {showExitToast && (
        <Typography
          sx={{
            position: "fixed", bottom: "80px", left: "50%", transform: "translateX(-50%)", zIndex: 60,
            px: 2, py: 1.25, borderRadius: "999px", bgcolor: "rgba(15,23,42,0.9)", color: "#fff",
            fontSize: 12, fontWeight: 600, boxShadow: 6, backdropFilter: "blur(4px)", whiteSpace: "nowrap",
          }}
        >
          Press back again to exit
        </Typography>
      )}

      {/* Bottom Navigation */}
      <BottomNav activePage={page} onNavigate={navigateTo} authUser={authUser} />

      <PrivacyScreen visible={appLock.isHidden} />
    </Box>
  );
}

export default function VynerixMobileApp() {
  const authenticated = useSelector(state => state.auth.isAuthenticated);
  const user = useSelector(state => state.auth.user);
  if (authenticated && user?.auth_client !== "mobile") {
    return <Box className="vx-workspace"><MobileLoginScreen /></Box>;
  }
  return authenticated ? <MobileAccessGate><MobileWorkspace /></MobileAccessGate> : <MobileWorkspace />;
}
