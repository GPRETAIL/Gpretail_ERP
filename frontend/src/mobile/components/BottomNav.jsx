import React from "react";
import {
  Home,
  ShoppingCart,
  ClipboardList,
  Package,
  Menu,
} from "lucide-react";
import { Box } from "@mui/material";
import { isRestrictedRole } from "../utils/rolePermissions";
import { canOpenMobileScreen, useMobileAccess } from "../utils/mobileAccessContext";

const TABS = [
  { key: "dashboard", label: "Dashboard", icon: Home },
  { key: "sales", label: "Sales", icon: ShoppingCart },
  { key: "purchase", label: "Purchase", icon: ClipboardList },
  { key: "inventory", label: "Inventory", icon: Package },
  { key: "modules", label: "More", icon: Menu },
];

/**
 * Fixed 5-tab bottom navigation bar matching the Vynerix reference design.
 */
export default function BottomNav({ activePage, onNavigate, authUser }) {
  const access = useMobileAccess();
  const tabs = !access && isRestrictedRole(authUser?.role)
    ? TABS.filter((t) => t.key !== "purchase")
    : TABS;

  // Map sub-screens to their parent tab
  const activeTab = (() => {
    if (activePage === "create_invoice" || activePage === "sale_detail" || activePage === "return_detail") return "sales";
    if (activePage === "product_details" || activePage === "add_product") return "inventory";
    if (["purchase_detail", "new_purchase", "scan_invoice", "lr_entry", "invoice_entry", "inventory_entry", "barcodes"].includes(activePage)) return "purchase";
    if (["reports", "settings", "customers", "customer_detail", "suppliers", "supplier_detail", "expenses", "business_profile"].includes(activePage)) return "modules";
    return activePage;
  })();

  return (
    <Box component="nav" className="vx-bottom">
      {tabs.filter(tab => canOpenMobileScreen(access?.screens, tab.key)).map(({ key, label, icon: Icon }) => (
        <Box
          component="button"
          key={key}
          type="button"
          className={activeTab === key ? "active" : ""}
          onClick={() => onNavigate(key)}
        >
          <Icon size={20} />
          <Box component="span">{label}</Box>
        </Box>
      ))}
    </Box>
  );
}
