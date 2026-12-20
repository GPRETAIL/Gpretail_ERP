import React from "react";
import { Box, Typography } from "@mui/material";
import { Truck, FileText, PackagePlus, ShoppingCart, ScanLine, Barcode, X } from "lucide-react";
import { canOpenMobileScreen, useMobileAccess } from "../utils/mobileAccessContext";

// The purchase entries, in the order the goods arrive.
const OPTIONS = [
  { label: "LR Entry", text: "Record the transport lorry receipt.", icon: Truck, screen: "lr_entry" },
  { label: "Invoice Entry", text: "Enter the supplier's invoice for an LR.", icon: FileText, screen: "invoice_entry" },
  { label: "Inventory Entry", text: "Receive an LR's goods into stock.", icon: PackagePlus, screen: "inventory_entry" },
  { label: "Direct Purchase", text: "Enter a purchase bill and its items.", icon: ShoppingCart, screen: "new_purchase" },
  { label: "Invoice AI", text: "Photograph a bill and let AI fill it in.", icon: ScanLine, screen: "scan_invoice" },
  { label: "Barcodes", text: "Make and print labels for received goods.", icon: Barcode, screen: "barcodes" },
];

/** Bottom sheet behind the Purchase screen's "+" button. */
export default function PurchaseCreateMenu({ open, onClose, onNavigate }) {
  const access = useMobileAccess();
  if (!open) return null;
  return (
    <Box role="dialog" aria-label="New purchase" onClick={onClose}
      sx={{ position: "fixed", inset: 0, zIndex: 1300, bgcolor: "rgba(15,23,42,0.45)", display: "flex", alignItems: "flex-end" }}>
      <Box onClick={(e) => e.stopPropagation()} sx={{ width: "100%", bgcolor: "#fff", borderRadius: "20px 20px 0 0", p: 2, pb: 3 }}>
        <Box sx={{ display: "flex", justifyContent: "space-between", alignItems: "center", mb: 1 }}>
          <Typography sx={{ fontSize: 15, fontWeight: 800, color: "#0f172a" }}>New purchase</Typography>
          <Box component="button" type="button" aria-label="Close" onClick={onClose} sx={{ border: 0, bgcolor: "transparent", p: 0.5 }}><X size={20} /></Box>
        </Box>
        {OPTIONS.map(({ label, text, icon: Icon, screen }) => {
          const allowed = screen && canOpenMobileScreen(access?.screens, screen);
          const note = allowed ? text : "Your access does not include this.";
          return (
            <Box key={label} component="button" type="button" disabled={!allowed}
              onClick={() => { onClose(); onNavigate?.(screen); }}
              sx={{ display: "flex", gap: 1.5, alignItems: "center", width: "100%", textAlign: "left", border: 0, borderBottom: "1px solid #f1f5f9", bgcolor: "transparent", py: 1.25, opacity: allowed ? 1 : 0.5, cursor: allowed ? "pointer" : "default" }}>
              <Box sx={{ width: 38, height: 38, borderRadius: "12px", bgcolor: "#eef2ff", color: "#4f46e5", display: "grid", placeItems: "center", flexShrink: 0 }}><Icon size={19} /></Box>
              <Box>
                <Typography sx={{ fontSize: 13.5, fontWeight: 700, color: "#0f172a" }}>{label}</Typography>
                <Typography sx={{ fontSize: 11.5, color: "#64748b" }}>{note}</Typography>
              </Box>
            </Box>
          );
        })}
      </Box>
    </Box>
  );
}
