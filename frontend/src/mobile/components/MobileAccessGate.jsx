import { useCallback, useEffect, useMemo, useState } from "react";
import { Alert, Box, Button, CircularProgress, MenuItem, Stack, TextField, Typography } from "@mui/material";
import { useDispatch, useSelector } from "react-redux";
import api from "@/shared/api/apiClient";
import { logoutUser } from "@/features/auth/authSlice";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import VynerixLoginBrand from "@/shared/brand/VynerixLoginBrand";
import NotificationsModal from "./NotificationsModal";
import { MobileAccessContext } from "../utils/mobileAccessContext";
import StoreRequiredSheet from "./StoreRequiredSheet";
import { chooseMobileAllStores, chooseMobileStore, isMobileAllStores, setMobileHomeStore } from "@/shared/utils/mobileStoreScope";

const ALL = "all";

export default function MobileAccessGate({ children }) {
  const dispatch = useDispatch();
  const [inboxOpen, setInboxOpen] = useState(false);
  const homeStoreId = useSelector((state) => state.auth?.user?.store_id);
  const [storeId, setStoreId] = useState(() => (isMobileAllStores() ? ALL : sessionStorage.getItem("activeStoreId") || ""));
  const fetchAccess = useCallback(async ({ signal }) => (await api.get("/mobile/access", { signal })).data.data, []);
  const { data, error, loading, reload } = useAsyncQuery(fetchAccess);
  useEffect(() => {
    const refresh = () => { if (document.visibilityState !== "hidden") reload({ silent: true }); };
    const timer = setInterval(refresh, 5 * 60 * 1000);
    window.addEventListener("online", refresh);
    window.addEventListener("vx-pull-refresh", refresh);
    window.addEventListener("vx:mobile-access-denied", refresh);
    document.addEventListener("visibilitychange", refresh);
    return () => {
      clearInterval(timer);
      window.removeEventListener("online", refresh);
      window.removeEventListener("vx-pull-refresh", refresh);
      window.removeEventListener("vx:mobile-access-denied", refresh);
      document.removeEventListener("visibilitychange", refresh);
    };
  }, [reload]);
  const stores = useMemo(() => data?.stores || [], [data]);
  const mobileStores = useMemo(() => stores.filter(store => store.allowed), [stores]);
  // All stores: offered when two or more stores have mobile access. Screens open if any of those stores allows them;
  // the server shows each screen's data from the stores that allow it.
  const selected = useMemo(() => (mobileStores.length > 1 && storeId === ALL ? {
    id: "", name: "All stores", all: true, allowed: true,
    screens: [...new Set(mobileStores.flatMap(store => store.screens || []))],
  } : stores.find(store => String(store.id) === String(storeId)) || (stores.length === 1 ? stores[0] : null)), [mobileStores, storeId, stores]);
  useEffect(() => {
    if (selected?.all) chooseMobileAllStores();
    else if (selected) chooseMobileStore(selected.id);
  }, [selected]);
  useEffect(() => {
    // The user's own check-in, leave and claims are kept in their own store while viewing all stores.
    setMobileHomeStore(mobileStores.some(store => String(store.id) === String(homeStoreId)) ? homeStoreId : null);
  }, [homeStoreId, mobileStores]);
  // Saved before the screens re-render, so their first requests already carry the new store.
  const chooseStore = useCallback((id) => {
    if (String(id) === ALL) chooseMobileAllStores();
    else chooseMobileStore(id);
    setStoreId(String(id));
  }, []);
  const selectStore = event => chooseStore(event.target.value);
  if (!loading && !error && data?.mobile_session && selected?.allowed) {
    return <MobileAccessContext.Provider value={{ screens: selected.screens, store: selected, stores: mobileStores, chooseStore, portalUrl: data.portal_url }}>
      {children}
      <StoreRequiredSheet />
    </MobileAccessContext.Provider>;
  }
  return <Box className="vx-workspace" sx={{ minHeight: "100vh", bgcolor: "#f8fafc", display: "grid", placeItems: "center", p: 2 }}>
    <Stack spacing={2} sx={{ width: "100%", maxWidth: 440, bgcolor: "#fff", p: 3, border: "1px solid #e2e8f0", borderRadius: 3 }}>
      <VynerixLoginBrand onLight />
      <Typography variant="h5" color="#0f172a">Mobile access</Typography>
      {loading ? <CircularProgress size={24} /> : error ? <Alert severity="warning">Unable to validate access. Connect to your ERP server and retry. Existing on-premises licences can validate locally while the internet is unavailable.</Alert> : <>
        {stores.length > 1 && <TextField select label="Select a store" value={selected ? String(selected.all ? ALL : selected.id) : ""} onChange={selectStore}>
          {mobileStores.length > 1 && <MenuItem value={ALL}>All stores · {mobileStores.length} with mobile access</MenuItem>}
          {stores.map(store => <MenuItem key={store.id} value={String(store.id)}>{store.name} · {store.allowed ? "Mobile enabled" : "Access unavailable"}</MenuItem>)}
        </TextField>}
        <Alert severity="info">{!stores.length ? "No stores are available. Create and activate a store before using the mobile app."
          : !selected ? "Choose one store to validate its subscription and your access."
            : selected.reason === "MOBILE_USER_ACCESS_DENIED" ? "Your administrator has not granted mobile access to your account."
              : selected.reason === "MOBILE_SUBSCRIPTION_REQUIRED" ? "This store's subscription does not include mobile access."
                : "This store needs an active subscription and activation before mobile access is available."}</Alert>
        {selected?.plan && <Typography color="#475569" fontSize={13}>Plan: {selected.plan} · Expires: {selected.expires_at ? new Date(selected.expires_at).toLocaleDateString() : "Not activated"}</Typography>}
        {data?.tenant_admin ? <>
          <Button variant="contained" href={data.portal_url || "https://company.gpsoftware.in/login"}>Purchase or manage subscription</Button>
          <Button href="/store-activation">Refresh or activate stores</Button>
        </> : <Typography color="#475569" fontSize={13}>Contact your Tenant Administrator to enable access or renew the store subscription.</Typography>}
      </>}
      <Button onClick={() => setInboxOpen(true)}>Account notifications</Button>
      <NotificationsModal isOpen={inboxOpen} onClose={() => setInboxOpen(false)} />
      <Button onClick={() => reload()}>Check access again</Button>
      <Button onClick={() => dispatch(logoutUser())}>Sign out</Button>
    </Stack>
  </Box>;
}
