import { useNavigate } from "react-router-dom";
import { Alert, Box, Button, GlobalStyles, Stack, TextField } from "@mui/material";
import { Printer, RefreshCw } from "lucide-react";
import PageHeader from "@/shared/components/PageHeader";
import Breadcrumbs from "@/shared/components/Breadcrumbs";

/**
 * Printing a Finance page: only the report, without the menu and the buttons, and every row instead of the ones in the
 * scroll box. What holds the report on the screen (a fixed height, a scroll box) is let go on paper.
 */
const PRINT_STYLES = {
  "@media print": {
    "body *:not(:has(.finance-print)):not(.finance-print):not(.finance-print *)": { display: "none !important" },
    "html, body, body *:has(.finance-print), .finance-print": {
      display: "block !important", position: "static !important", width: "auto !important", height: "auto !important", minHeight: "0 !important",
      maxHeight: "none !important", overflow: "visible !important", margin: "0 !important", padding: "0 !important", transform: "none !important",
    },
    ".finance-print *": { maxHeight: "none !important", overflow: "visible !important", color: "#000 !important", backgroundColor: "transparent !important" },
    ".finance-print > *, .finance-print > * > *": { height: "auto !important" },
    ".finance-print th, .finance-print thead": { position: "static !important" },
    ".finance-print tr": { breakInside: "avoid" },
    ".finance-print .finance-print-title": { display: "block !important" },
    ".finance-print .finance-screen-title, .finance-print button": { display: "none !important" },
  },
};

/** Finance page frame: breadcrumbs, filters, Refresh and Print. */
export function FinanceReportLayout({ title, filters, actions, onRefresh, error, children }) {
  const navigate = useNavigate();
  return (
    <Box className="finance-print" sx={{ p: 1, display: "flex", flexDirection: "column", gap: 1.5, height: "100%", minHeight: 0 }}>
      <GlobalStyles styles={PRINT_STYLES} />
      <PageHeader
        onBack={() => navigate("/finance")}
        title={<>
          <Box className="finance-screen-title"><Breadcrumbs items={[{ label: "Finance", onClick: () => navigate("/finance") }, { label: title }]} /></Box>
          <Box className="finance-print-title" sx={{ display: "none" }} aria-hidden="true">{title}</Box>
        </>}
        actions={
          <Stack direction="row" spacing={1} sx={{ alignItems: "center", flexWrap: "wrap", rowGap: 1 }}>
            {filters}
            {actions}
            {onRefresh ? <Button size="small" startIcon={<RefreshCw size={14} />} onClick={onRefresh}>Refresh</Button> : null}
            <Button size="small" startIcon={<Printer size={14} />} onClick={() => window.print()} sx={{ display: { xs: "none", sm: "inline-flex" } }}>Print</Button>
          </Stack>
        }
      />
      {error ? <Alert severity="warning">{error}</Alert> : null}
      {children}
    </Box>
  );
}

export function DateFilters({ from, to, onChange, single = false }) {
  const field = (label, name, value) => (
    <TextField size="small" type="date" label={label} value={value || ""} onChange={event => onChange({ [name]: event.target.value })}
      slotProps={{ inputLabel: { shrink: true } }} sx={{ width: 150 }} />
  );
  return single ? field("As on", "to", to) : <>{field("From", "from", from)}{field("To", "to", to)}</>;
}
