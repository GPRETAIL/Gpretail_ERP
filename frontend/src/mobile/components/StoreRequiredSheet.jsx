import { useEffect, useState } from "react";
import { Box, Typography } from "@mui/material";
import { Store, X } from "lucide-react";
import { useMobileAccess } from "../utils/mobileAccessContext";

/** One button per store with mobile access. Picking one leaves "All stores" and works in that store. */
export function StoreChoice({ title, text, onChosen, screen }) {
  const access = useMobileAccess();
  const stores = (access?.stores || []).filter((store) => !screen || (store.screens || []).includes(screen));
  return (
    <Box sx={{ display: "flex", flexDirection: "column", gap: 1 }}>
      <Typography component="h3" sx={{ fontSize: 14, fontWeight: 900, color: "#0f172a" }}>{title}</Typography>
      <Typography sx={{ fontSize: 12, color: "#64748b" }}>{text}</Typography>
      {stores.length === 0 && <Typography sx={{ fontSize: 12, color: "#94a3b8" }}>None of your stores allows this screen.</Typography>}
      {stores.map((store) => (
        <Box
          key={store.id}
          component="button"
          type="button"
          onClick={() => { access.chooseStore(String(store.id)); onChosen?.(); }}
          sx={{ display: "flex", alignItems: "center", gap: 1, p: 1.5, borderRadius: "16px", border: "1px solid rgba(226,232,240,0.8)", bgcolor: "#f8fafc", textAlign: "left" }}
        >
          <Store size={14} style={{ color: "#4f46e5", flexShrink: 0 }} />
          <Typography component="span" sx={{ fontSize: 12, fontWeight: 700, color: "#1e293b" }}>{store.name}</Typography>
        </Box>
      ))}
    </Box>
  );
}

/** Screens that save into one store (billing, dealer receipts) show this while viewing all stores. */
export function RequireOneStore({ screen, children }) {
  const access = useMobileAccess();
  if (!access?.store?.all) return children;
  return (
    <Box sx={{ p: 2, maxWidth: 480, mx: "auto" }}>
      <Box sx={{ bgcolor: "#fff", borderRadius: "20px", border: "1px solid #e2e8f0", p: 2 }}>
        <StoreChoice screen={screen} title="Pick a store" text="You are viewing all stores. A bill is saved in one store, so pick the store to work in. You can go back to all stores from Switch Store." />
      </Box>
    </Box>
  );
}

/** A save refused with "Select a store first" while viewing all stores opens this sheet. */
export default function StoreRequiredSheet() {
  const access = useMobileAccess();
  const [open, setOpen] = useState(false);
  useEffect(() => {
    const show = () => setOpen(true);
    window.addEventListener("vx:store-selection-required", show);
    return () => window.removeEventListener("vx:store-selection-required", show);
  }, []);
  if (!open || !access?.store?.all) return null;
  return (
    <Box sx={{ position: "fixed", inset: 0, zIndex: 90, display: "flex", flexDirection: "column", justifyContent: "flex-end", bgcolor: "rgba(15,23,42,0.6)" }}>
      <Box role="dialog" aria-label="Pick a store" sx={{ width: "100%", maxWidth: 480, mx: "auto", bgcolor: "#fff", borderTopLeftRadius: "24px", borderTopRightRadius: "24px", p: 2, maxHeight: "75vh", overflowY: "auto" }}>
        <Box sx={{ display: "flex", justifyContent: "flex-end" }}>
          <Box component="button" type="button" onClick={() => setOpen(false)} aria-label="Close" sx={{ p: 0.5, color: "#64748b" }}><X size={20} /></Box>
        </Box>
        <StoreChoice onChosen={() => setOpen(false)} title="Pick a store to save in" text="Nothing was saved. You are viewing all stores, and this change has to belong to one store. Pick the store, then try again." />
      </Box>
    </Box>
  );
}
