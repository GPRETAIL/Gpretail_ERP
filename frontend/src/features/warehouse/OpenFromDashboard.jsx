import { useNavigate } from "react-router-dom";
import { Button, Stack, Typography } from "@mui/material";

/** Shown by a page that needs a transport entry and was opened from the menu without one: what to do, and the way there. */
export default function OpenFromDashboard({ children }) {
  const navigate = useNavigate();
  return (
    <Stack spacing={1.5} sx={{ alignItems: "center", textAlign: "center" }}>
      <Typography sx={{ fontSize: 13, color: "text.secondary" }}>{children}</Typography>
      <Button variant="contained" size="small" onClick={() => navigate("/warehouse/dashboard")}>Open Warehouse Dashboard</Button>
    </Stack>
  );
}
