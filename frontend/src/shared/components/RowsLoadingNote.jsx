import { useEffect, useState } from "react";
import Box from "@mui/material/Box";
import { ROWS_LOADING_EVENT } from "@/shared/api/fetchAllRows";

/** Under a report that is still reading its records: how many have arrived. Mount it only while the report loads. */
export default function RowsLoadingNote() {
  const [count, setCount] = useState(0);
  useEffect(() => {
    const show = (event) => setCount(event.detail);
    window.addEventListener(ROWS_LOADING_EVENT, show);
    return () => window.removeEventListener(ROWS_LOADING_EVENT, show);
  }, []);
  if (!count) return null;
  return (
    <Box role="status" sx={{ px: 1, py: 0.5, fontSize: 12, color: "text.secondary" }}>
      {`Reading all records: ${count.toLocaleString("en-IN")} so far...`}
    </Box>
  );
}
