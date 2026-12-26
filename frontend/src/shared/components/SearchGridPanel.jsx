import { Card } from "@mui/material";
import { erpControlSx } from "@/shared/theme/erpUi";
import { SearchGridPanelContext } from "./searchGridPanelContext";

// Standard listing surface; editable transaction lines keep their own layout.
export default function SearchGridPanel({ children, sx, ...props }) {
  return (
    <Card {...props} className={`erp-search-grid-panel erp-master-search-panel ${props.className || ""}`} variant="outlined" sx={{
      height: "100%", width: "100%", boxSizing: "border-box", display: "flex", flexDirection: "column", minWidth: 0,
      // On a phone the page scrolls rather than squeezing the list until no row is left.
      minHeight: { xs: 420, md: 0 },
      p: 1, pb: 0.5, ...erpControlSx,
      "& > h2": { fontWeight: 600, mb: 1, fontSize: "var(--erp-font-heading, 16px)" }, ...sx,
    }}><SearchGridPanelContext.Provider value>{children}</SearchGridPanelContext.Provider></Card>
  );
}
