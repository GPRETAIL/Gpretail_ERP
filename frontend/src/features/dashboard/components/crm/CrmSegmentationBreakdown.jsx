import { TYPE } from "@/shared/theme/typeScale";
import React from "react";
import { PieChart } from "lucide-react";
import { useNavigate } from "react-router-dom";
import { Box, Button, Stack, Typography } from "@mui/material";
import { kpiTarget } from "@/features/dashboard/utils/dashboardLinks";

/** Customer groups as counted by the CRM Analyser page, in its order. */
const GROUPS = [
  ["champions", "success.main"], ["loyal", "success.main"], ["active", "info.main"], ["new", "info.main"],
  ["attention", "warning.main"], ["at_risk", "warning.main"], ["lost", "error.main"], ["one_bill", "text.secondary"],
];

export default function CrmSegmentationBreakdown({ segmentation = {}, performance = {} }) {
  const navigate = useNavigate();
  return (
    <Box
      sx={{
        height: "100%", display: "flex", flexDirection: "column", gap: 2,
        borderRadius: "10.5px", border: "1px solid", borderColor: "divider",
        bgcolor: "background.paper", p: 2.5, boxShadow: 1,
      }}
    >
      <Stack
        direction="row"
        sx={{ alignItems: "center", justifyContent: "space-between", borderBottom: "1px solid", borderColor: "divider", pb: 1.5 }}
      >
        <Typography component="h3" sx={{ display: "flex", alignItems: "center", gap: 1, fontSize: 13, fontWeight: 700, color: "text.primary" }}>
          <Box sx={{ color: "primary.main", display: "inline-flex" }}>
            <PieChart size={16} />
          </Box>
          Customer Groups
        </Typography>
        <Button size="small" onClick={() => navigate(kpiTarget("crm.groups"))} sx={{ fontSize: 12, fontWeight: 600, p: 0, minWidth: "auto", "&:hover": { bgcolor: "transparent", textDecoration: "underline" } }}>
          CRM Analyser
        </Button>
      </Stack>

      <Stack spacing={0.75}>
        {GROUPS.filter(([key]) => segmentation[key]).map(([key, color]) => (
          <Stack key={key} direction="row" sx={{ alignItems: "center", justifyContent: "space-between", borderRadius: "7px", border: "1px solid", borderColor: "divider", bgcolor: "action.hover", px: 1.5, py: 0.75 }}>
            <Typography sx={{ fontSize: 12, fontWeight: 600, color: "text.secondary" }}>{segmentation[key].label}</Typography>
            <Typography sx={{ fontSize: 12, fontWeight: 700, color }}>{segmentation[key].count} ({segmentation[key].pct}%)</Typography>
          </Stack>
        ))}
        <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>Share of customers who have a POS bill.</Typography>
      </Stack>

      <Box sx={{ borderTop: "1px solid", borderColor: "divider", pt: 1.5 }}>
        <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between" }}>
          <Typography sx={{ fontSize: 12, fontWeight: 600, color: "text.secondary" }}>On-Time Delivery Rate</Typography>
          <Typography sx={{ fontSize: 12, fontWeight: 600, color: "success.main" }}>{performance.on_time_delivery_rate || "-"}</Typography>
        </Stack>
        <Stack direction="row" sx={{ mt: 0.5, alignItems: "center", justifyContent: "space-between" }}>
          <Typography sx={{ fontSize: 12, color: "text.secondary" }}>Customer Retention</Typography>
          <Typography sx={{ fontSize: 12, color: "text.secondary" }}>{performance.customer_retention_rate || "-"}</Typography>
        </Stack>
      </Box>
    </Box>
  );
}
