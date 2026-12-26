import { useState } from "react";
import { useSelector } from "react-redux";
import { useNavigate } from "react-router-dom";
import { toast } from "react-toastify";
import { Box, Button, Dialog, DialogActions, DialogContent, DialogContentText, DialogTitle, Divider, Stack, Typography } from "@mui/material";
import { LogOut, Maximize2, Minimize2, PanelLeft } from "lucide-react";
import useErpFullscreen from "@/shared/hooks/useErpFullscreen";
import useStoreNameMap, { resolveStoreName } from "@/shared/hooks/useStoreNameMap";
import { POS_FOCUS_TITLES, unsavedBillLines } from "./posFocus";

const iconOnlyOnPhoneSx = { minWidth: { xs: 36, sm: 64 }, "& > span:last-of-type": { display: { xs: "none", sm: "inline" } }, "& .MuiButton-startIcon": { mr: { xs: 0, sm: 1 }, display: "inherit" } };

/**
 * Slim top bar for the full-window billing view. Left: where you are (screen, store, counter, cashier). Right: the
 * screen controls, with Exit last and apart from the billing fields, so a cashier working the barcode field on the
 * left can't hit it by mistake. Exit asks first when the open bill has lines that leaving would lose.
 */
export default function PosFocusBar({ pathname, onShowMenu }) {
  const navigate = useNavigate();
  const authUser = useSelector((state) => state.auth.user);
  const storeNames = useStoreNameMap();
  const { isFullscreen, changing, toggleFullscreen } = useErpFullscreen(() => toast.error("Fullscreen isn't available in this browser/tab."));
  const [confirmLines, setConfirmLines] = useState(0);
  const storeId = sessionStorage.getItem("activeStoreId") || String(authUser?.store_id || authUser?.company_id || "");
  const store = authUser?.company_name || (storeId ? resolveStoreName(storeNames, storeId) : "");
  // A cashier account named after the store would repeat it; show the name once.
  const cashier = authUser?.name && authUser.name.trim().toLowerCase() !== String(store).trim().toLowerCase() ? authUser.name : "";
  const details = [store, authUser?.counter_name ? `Counter ${authUser.counter_name}` : "", cashier].filter(Boolean).join("  ·  ");

  const leave = () => navigate("/dashboard");
  const exit = () => {
    const lines = unsavedBillLines();
    if (lines > 0) setConfirmLines(lines);
    else leave();
  };

  return (
    <Stack direction="row" role="banner" aria-label="Billing screen bar" spacing={1.5}
      sx={{ alignItems: "center", flexShrink: 0, minHeight: 44, px: { xs: 1, md: 2 }, py: 0.5, borderBottom: 1, borderColor: "divider", bgcolor: "background.paper" }}>
      <Stack direction="row" spacing={1.25} sx={{ flex: 1, minWidth: 0, alignItems: "baseline" }}>
        <Typography component="h1" sx={{ fontSize: 15, fontWeight: 700, whiteSpace: "nowrap" }}>{POS_FOCUS_TITLES[pathname] || "Billing"}</Typography>
        {details && <Typography sx={{ minWidth: 0, fontSize: 13, color: "text.secondary" }} noWrap title={details}>{details}</Typography>}
      </Stack>
      <Box sx={{ display: "flex", alignItems: "center", gap: 0.5, flexShrink: 0 }}>
        <Button size="small" aria-label={isFullscreen ? "Exit full screen" : "Full screen"} sx={iconOnlyOnPhoneSx} startIcon={isFullscreen ? <Minimize2 size={15} /> : <Maximize2 size={15} />} disabled={changing} onClick={toggleFullscreen}
          title={isFullscreen ? "Leave the browser's full screen" : "Use the browser's full screen"}>
          <span>{isFullscreen ? "Exit full screen" : "Full screen"}</span>
        </Button>
        <Button size="small" aria-label="Show menu" sx={iconOnlyOnPhoneSx} startIcon={<PanelLeft size={15} />} onClick={onShowMenu} title="Show the side menu and top bar again"><span>Show menu</span></Button>
        <Divider orientation="vertical" flexItem sx={{ mx: 0.5, my: 0.5 }} />
        <Button size="small" variant="outlined" color="inherit" startIcon={<LogOut size={15} />} onClick={exit}
          title="Leave billing and go to the dashboard" sx={{ borderColor: "divider" }}>
          Exit
        </Button>
      </Box>

      <Dialog open={confirmLines > 0} onClose={() => setConfirmLines(0)} maxWidth="xs" fullWidth>
        <DialogTitle>Leave billing?</DialogTitle>
        <DialogContent>
          <DialogContentText>
            This bill has {confirmLines} {confirmLines === 1 ? "item" : "items"} that {confirmLines === 1 ? "is" : "are"} not saved. Leaving removes {confirmLines === 1 ? "it" : "them"}. Stay to finish, save or hold the bill first.
          </DialogContentText>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setConfirmLines(0)} variant="contained" autoFocus>Stay</Button>
          <Button onClick={() => { setConfirmLines(0); leave(); }} color="error">Leave and discard</Button>
        </DialogActions>
      </Dialog>
    </Stack>
  );
}
