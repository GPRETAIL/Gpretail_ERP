import React from "react";
import { Link, useParams } from "react-router-dom";
import { useSelector } from "react-redux";
import { Box, Card, Typography } from "@mui/material";
import { ScanLine } from "lucide-react";
import { navItems } from "@/shared/layout/navItems";
import { canAccessPath, getVisibleNavItems } from "@/features/auth/utils/accessControl";

const AI_INVOICE_PATH = "/warehouse/invoice/ai-import";

const ModulePage = () => {
  const { moduleName } = useParams();
  const user = useSelector((state) => state.auth.user);
  const normalizedModuleName = String(moduleName || "").toLowerCase();
  const visibleNavItems = getVisibleNavItems(navItems, user);
  const topLevelModuleOrder = [
    "Warehouse",
    "CRM",
    "Sales",
    "Finance",
    "Store",
    "Analytical",
    "Masters",
    "HRMS",
    "User Access",
    "Settings",
  ];
  const orderedLower = topLevelModuleOrder.map((name) => name.toLowerCase());
  const foundItems = topLevelModuleOrder
    .map((name) =>
      visibleNavItems.find((item) => item.name.toLowerCase() === name.toLowerCase())
    )
    .filter(Boolean);
  const remainingItems = visibleNavItems.filter(
    (item) => item.name && !orderedLower.includes(item.name.toLowerCase())
  );
  const moduleHubItems = [...foundItems, ...remainingItems];

  // Global modules hub page (all sidebar top-level menus as cards)
  if (normalizedModuleName === "modules") {
    return (
      // height:"100%" + overflowY:"auto": MainLayout's routed-content wrapper is overflow:hidden
      // (every page is expected to scroll itself), which this page never did -- with enough cards
      // to exceed the viewport (near-guaranteed on mobile's 2-column grid, common on desktop too
      // once a module has a dozen-plus sub-pages), everything past the fold was simply unreachable,
      // not just visually cut off.
      <Box component="section" sx={{ height: "100%", overflowY: "auto", p: 3, bgcolor: "background.default", color: "text.primary" }}>
        <Typography variant="h5" component="h1" sx={{ fontWeight: 600, mb: 3, color: "text.primary" }}>
          All Modules
        </Typography>
        <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", sm: "repeat(2, 1fr)", md: "repeat(3, 1fr)", lg: "repeat(4, 1fr)" }, gap: 2.5, alignItems: "start" }}>
          {moduleHubItems.map((module) => (
            <Card
              key={module.name}
              component={Link}
              to={module.path || `/${module.name.toLowerCase()}`}
              variant="outlined"
              sx={{
                display: "flex",
                alignItems: "center",
                gap: 1.5,
                p: 2,
                textDecoration: "none",
                minHeight: 72,
                transition: "all 0.2s",
                "&:hover": { boxShadow: 3, bgcolor: "action.hover" },
              }}
            >
              {module.icon && (
                <module.icon style={{ width: 24, height: 24, color: "#6366f1", transition: "all 0.15s", flexShrink: 0 }} />
              )}
              <Typography sx={{ fontWeight: 500, color: "text.primary" }}>
                {module.name}
              </Typography>
            </Card>
          ))}
        </Box>
      </Box>
    );
  }

  // Find the corresponding module (case-insensitive)
  const moduleData = visibleNavItems.find(
    (item) => item.name.toLowerCase() === normalizedModuleName
  );

  if (!moduleData) {
    return (
      <Box component="section" sx={{ p: 3, textAlign: "center", color: "text.secondary" }}>
        <Typography variant="h6" component="h2" sx={{ fontWeight: 600, mb: 1 }}>
          Module Not Found
        </Typography>
        <Typography variant="body2">Please check the module name in your URL.</Typography>
      </Box>
    );
  }

  return (
    // Same fix as the "modules" hub branch above -- this is the far more common case in practice
    // (every module's own sub-page grid), and was clipping content just as silently.
    <Box component="section" sx={{ height: "100%", overflowY: "auto", p: 3, bgcolor: "background.default", color: "text.primary" }}>
      {/* Module Header Card: clickable to all-modules hub */}
      <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", sm: "repeat(2, 1fr)", md: "repeat(3, 1fr)", lg: "repeat(4, 1fr)" }, gap: 2.5, mb: 3, alignItems: "start" }}>
        <Card
          component={Link}
          to="/modules"
          variant="outlined"
          sx={{
            display: "flex",
            alignItems: "center",
            gap: 1.5,
            p: 2,
            textDecoration: "none",
            minHeight: 72,
            transition: "all 0.2s",
            "&:hover": { boxShadow: 3, bgcolor: "action.hover" },
          }}
        >
          {moduleData.icon && (
            <moduleData.icon style={{ width: 24, height: 24, color: "#6366f1", transition: "all 0.15s", flexShrink: 0 }} />
          )}
          <Typography sx={{ fontWeight: 500, color: "text.primary" }}>
            {moduleData.name}
          </Typography>
        </Card>

        {/* It has no menu entry of its own, so it is offered here. */}
        {normalizedModuleName === "warehouse" && canAccessPath(AI_INVOICE_PATH, user) && (
          <Card
            component={Link}
            to={AI_INVOICE_PATH}
            variant="outlined"
            sx={{
              display: "flex",
              alignItems: "center",
              gap: 1.5,
              p: 2,
              textDecoration: "none",
              minHeight: 72,
              transition: "all 0.2s",
              "&:hover": { boxShadow: 3, bgcolor: "action.hover" },
            }}
          >
            <ScanLine style={{ width: 24, height: 24, color: "#6366f1", flexShrink: 0 }} />
            <Box>
              <Typography component="span" sx={{ display: "block", fontWeight: 500, color: "text.primary" }}>AI Purchase Invoice</Typography>
              <Typography component="span" sx={{ display: "block", fontSize: 12, color: "text.secondary", mt: 0.25 }}>Read a supplier&apos;s bill from photos or a PDF</Typography>
            </Box>
          </Card>
        )}
      </Box>

      {/* Submenu Cards */}
      <Box sx={{ display: "grid", gridTemplateColumns: { xs: "repeat(2, 1fr)", sm: "repeat(3, 1fr)", md: "repeat(4, 1fr)", lg: "repeat(5, 1fr)" }, gap: 1.5, alignItems: "start" }}>
        {(moduleData.subItems || []).map((sub) => (
          <Card
            key={sub.name}
            component={Link}
            to={sub.path}
            variant="outlined"
            sx={{
              display: "flex",
              alignItems: "center",
              gap: 1,
              px: 1.5,
              py: 1,
              textDecoration: "none",
              minHeight: 48,
              transition: "all 0.2s",
              "&:hover": { boxShadow: 2, bgcolor: "action.hover" },
            }}
          >
            {/* Icon */}
            {sub.icon && (
              <sub.icon style={{ width: 16, height: 16, color: "#6366f1", transition: "all 0.15s", flexShrink: 0 }} />
            )}

            {/* Name */}
            <Typography variant="body2" sx={{ fontWeight: 500, color: "text.primary" }}>
              {sub.name}
            </Typography>
          </Card>
        ))}
      </Box>
    </Box>
  );
};

export default ModulePage;
