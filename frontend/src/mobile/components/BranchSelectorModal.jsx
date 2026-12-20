import React, { useState } from "react";
import { X, Check, Store, Layers } from "lucide-react";
import { Box, Typography } from "@mui/material";
import { useMobileAccess } from "../utils/mobileAccessContext";
import { isMobileAllStores } from "@/shared/utils/mobileStoreScope";

const ALL = "all";
const current = () => (isMobileAllStores() ? ALL : sessionStorage.getItem("activeStoreId") || "");

/**
 * Store switcher. Lists the stores where this user has mobile access, plus "All stores" when there are two or
 * more: lists and reports then cover all of them, and saving a bill asks for one store (StoreRequiredSheet).
 */
export default function BranchSelectorModal({ isOpen, onClose }) {
  const access = useMobileAccess();
  const stores = (access?.stores || []).map((store) => ({ id: String(store.id), name: store.name || store.code || `Store ${store.id}` }));
  const options = stores.length > 1 ? [{ id: ALL, name: "All stores", all: true }, ...stores] : stores;
  const [selectedId, setSelectedId] = useState(current);
  const [previousOpen, setPreviousOpen] = useState(isOpen);
  if (isOpen !== previousOpen) {
    setPreviousOpen(isOpen);
    if (isOpen) setSelectedId(current());
  }

  if (!isOpen) return null;

  const handleSave = () => {
    // Saves the choice, then reloads so every screen shows the new store's data at once.
    access?.chooseStore(selectedId);
    window.location.reload();
  };

  return (
    <Box
      sx={{ position: "fixed", inset: 0, zIndex: 86, display: "flex", flexDirection: "column", justifyContent: "flex-end", bgcolor: "rgba(15,23,42,0.6)", backdropFilter: "blur(4px)", animation: "app-fade-in 0.15s ease-out" }}
    >
      <Box
        sx={{ width: "100%", maxWidth: 480, mx: "auto", bgcolor: "#fff", borderTopLeftRadius: "24px", borderTopRightRadius: "24px", boxShadow: 24, display: "flex", flexDirection: "column", maxHeight: "75vh", overflow: "hidden", animation: "app-slide-in-from-bottom 0.2s ease-out" }}
      >
        <Box sx={{ p: 2, borderBottom: "1px solid #f1f5f9", display: "flex", alignItems: "center", justifyContent: "space-between", flexShrink: 0 }}>
          <Typography component="h3" sx={{ fontSize: 14, fontWeight: 900, color: "#0f172a" }}>Switch Store</Typography>
          <Box component="button" type="button" onClick={onClose} sx={{ p: 0.75, color: "#64748b" }} aria-label="Close">
            <X size={20} />
          </Box>
        </Box>

        <Box sx={{ p: 1.5, overflowY: "auto", flex: 1, display: "flex", flexDirection: "column", gap: 0.75 }}>
          {options.length === 0 ? (
            <Typography component="p" sx={{ textAlign: "center", fontSize: 12, color: "#94a3b8", py: 4 }}>No stores found</Typography>
          ) : (
            options.map((s) => (
              <Box
                component="button"
                key={s.id}
                type="button"
                onClick={() => setSelectedId(s.id)}
                sx={{
                  width: "100%", display: "flex", alignItems: "center", justifyContent: "space-between", p: 1.5,
                  borderRadius: "16px", border: "1px solid", transition: "all 0.15s",
                  bgcolor: selectedId === s.id ? "#eef2ff" : "#f8fafc",
                  borderColor: selectedId === s.id ? "#c7d2fe" : "rgba(226,232,240,0.8)",
                }}
              >
                <Box sx={{ display: "flex", alignItems: "center", gap: 1, minWidth: 0 }}>
                  {s.all ? <Layers size={14} style={{ color: "#94a3b8", flexShrink: 0 }} /> : <Store size={14} style={{ color: "#94a3b8", flexShrink: 0 }} />}
                  <Typography component="span" sx={{ fontSize: 12, fontWeight: 700, color: "#1e293b", overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{s.name}</Typography>
                </Box>
                {selectedId === s.id && <Check size={16} style={{ color: "#4f46e5", flexShrink: 0 }} />}
              </Box>
            ))
          )}
        </Box>

        <Box sx={{ p: 2, borderTop: "1px solid #f1f5f9", flexShrink: 0 }}>
          <Box
            component="button"
            type="button"
            onClick={handleSave}
            disabled={!selectedId}
            sx={{ width: "100%", py: 1.5, borderRadius: "12px", bgcolor: "#4f46e5", color: "#fff", fontSize: 12, fontWeight: 700, "&:disabled": { opacity: 0.5 } }}
          >
            Switch Store
          </Box>
        </Box>
      </Box>
    </Box>
  );
}
