import { useCallback } from "react";
import { Alert, Box, Button, Stack, Table, TableBody, TableCell, TableHead, TableRow, Typography } from "@mui/material";
import { alpha } from "@mui/material/styles";
import api from "@/shared/api/apiClient";
import ExportBottomSheet from "@/shared/components/ExportBottomSheet";
import LoadingSkeleton from "@/shared/components/LoadingSkeleton";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import { count, messageOf, monthOf } from "../utils/analyser";

const LATER = Array.from({ length: 11 }, (_, index) => index + 1);
const heading = (step) => `${step} month${step > 1 ? "s" : ""} later`;
const COLUMNS = [{ key: "month", label: "First bought in" }, { key: "customers", label: "Customers" }, ...LATER.map((step) => ({ key: `later_${step}`, label: heading(step) }))];
const flat = (rows) => rows.map((row) => ({ id: row.month, month: monthOf(row.month), customers: row.customers, ...Object.fromEntries(row.returned.map((value, index) => [`later_${index + 1}`, value])) }));

/** Of the customers who first bought in a month, how many bought again in each later month. */
export default function ReturningCustomers() {
  const load = useCallback(async ({ signal }) => (await api.get("/crm/analyser/returning", { signal })).data.data, []);
  const { data, loading, error, reload } = useAsyncQuery(load);
  if (error) return <Alert severity="error" action={<Button color="inherit" size="small" onClick={() => reload()}>Try again</Button>}>{messageOf(error, "Could not load the months.")}</Alert>;
  if (loading) return <LoadingSkeleton variant="table" rows={12} label="Loading months" />;
  return (
    <Stack spacing={1} sx={{ minHeight: 0, flex: 1 }}>
      <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between", gap: 1 }}>
        <Typography sx={{ fontSize: 13, color: "text.secondary" }}>Each row is the customers who bought for the first time in that month. The boxes show how many of them bought again later.</Typography>
        <ExportBottomSheet columns={COLUMNS} rows={flat(data)} fileName="returning_customers" />
      </Stack>
      <Box sx={{ overflow: "auto", bgcolor: "background.paper", border: "1px solid", borderColor: "divider", borderRadius: "7px" }}>
        <Table size="small" stickyHeader aria-label="Returning customers by month" sx={{ "& th, & td": { whiteSpace: "nowrap", fontSize: 12.5 } }}>
          <TableHead><TableRow>{COLUMNS.map((column, index) => <TableCell key={column.key} align={index ? "right" : "left"}>{column.label}</TableCell>)}</TableRow></TableHead>
          <TableBody>
            {[...data].reverse().map((row) => (
              <TableRow key={row.month}>
                <TableCell component="th" scope="row" sx={{ fontWeight: 600 }}>{monthOf(row.month)}</TableCell>
                <TableCell align="right">{count(row.customers)}</TableCell>
                {LATER.map((step) => {
                  const value = row.returned[step - 1];
                  const share = value && row.customers ? value / row.customers : 0;
                  return (
                    <TableCell key={step} align="right" sx={(theme) => ({ bgcolor: share ? alpha(theme.palette.success.main, 0.08 + share * 0.3) : undefined })}>
                      {value === undefined || !row.customers ? "" : `${count(value)} (${Math.round(share * 100)}%)`}
                    </TableCell>
                  );
                })}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </Box>
    </Stack>
  );
}
