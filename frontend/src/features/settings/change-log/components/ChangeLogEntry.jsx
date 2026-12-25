import { useCallback } from "react";
import { Alert, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from "@mui/material";
import api from "@/shared/api/apiClient";
import LoadingSkeleton from "@/shared/components/LoadingSkeleton";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import { headingRows, lineTables, when } from "../utils/entries";

const Heading = ({ children }) => <Typography component="h3" sx={{ fontSize: 13, fontWeight: 700 }}>{children}</Typography>;
const cell = (column) => ({ fontSize: 12.5, py: 0.5, px: 1, ...(column.numeric ? { whiteSpace: "nowrap" } : { minWidth: 90, overflowWrap: "break-word" }) });

function DataTable({ label, columns, rows }) {
  return (
    <TableContainer tabIndex={0} role="region" aria-label={label} sx={{ border: "1px solid", borderColor: "divider", borderRadius: "7px" }}>
      <Table size="small" aria-label={label}>
        <TableHead><TableRow>{columns.map((column) => <TableCell key={column.key} align={column.numeric ? "right" : "left"} sx={{ ...cell(column), fontWeight: 700, whiteSpace: "nowrap" }}>{column.label}</TableCell>)}</TableRow></TableHead>
        <TableBody>
          {rows.map((row, index) => <TableRow key={index}>{row.map((value, at) => <TableCell key={columns[at].key} align={columns[at].numeric ? "right" : "left"} sx={cell(columns[at])}>{value}</TableCell>)}</TableRow>)}
        </TableBody>
      </Table>
    </TableContainer>
  );
}

const CHANGE_COLUMNS = [{ key: "field", label: "What" }, { key: "from", label: "Before" }, { key: "to", label: "After" }];

function Copy({ document, action }) {
  const heading = headingRows(document);
  return (
    <>
      <Heading>{action === "deleted" ? "As it was when it was deleted" : "As it was before"}</Heading>
      <Box component="dl" sx={{ m: 0, display: "grid", gridTemplateColumns: { xs: "1fr 1fr", sm: "repeat(3, 1fr)", md: "repeat(4, 1fr)" }, gap: 1 }}>
        {heading.map(([label, value]) => (
          <Box key={label} sx={{ minWidth: 0 }}>
            <Typography component="dt" sx={{ fontSize: 11.5, color: "text.secondary" }}>{label}</Typography>
            <Typography component="dd" sx={{ m: 0, fontSize: 13, fontWeight: 600, overflowWrap: "anywhere" }}>{value}</Typography>
          </Box>
        ))}
      </Box>
      {lineTables(document).map(({ title, columns, rows }) => (
        <Stack key={title} spacing={0.5}>
          <Heading>{title} ({rows.length})</Heading>
          <DataTable label={title} columns={columns} rows={rows} />
        </Stack>
      ))}
    </>
  );
}

/** One entry of the change log in full: who, what changed, and the document as it was. */
export default function ChangeLogEntry({ entry, onClose }) {
  const load = useCallback(async ({ signal }) => (await api.get(`/change-log/${entry.id}`, { signal })).data.data, [entry.id]);
  const { data, error, reload } = useAsyncQuery(load);
  return (
    <Dialog open onClose={onClose} fullWidth maxWidth="md" aria-labelledby="change-log-entry">
      <DialogTitle id="change-log-entry" sx={{ pb: 0.5 }}>{entry.subject_name} {entry.label}: {entry.action_name.toLowerCase()}</DialogTitle>
      <DialogContent>
        <Stack spacing={1.5}>
          <Typography sx={{ fontSize: 13, color: "text.secondary" }}>
            {[entry.user_name || "The app itself", when(entry.at), entry.store_name, entry.source_name, entry.ip_address && `IP address ${entry.ip_address}`].filter(Boolean).join(" · ")}
          </Typography>
          {error && <Alert severity="error" action={<Button color="inherit" size="small" onClick={() => reload()}>Try again</Button>}>{error.response?.data?.message || "Could not load this entry."}</Alert>}
          {!error && !data && <LoadingSkeleton variant="table" rows={5} label="Loading the entry" />}
          {data?.changes.length > 0 && <DataTable label="What changed" columns={CHANGE_COLUMNS} rows={data.changes.map(({ field, from, to }) => [field, from ?? "-", to ?? "-"])} />}
          {data?.document && <Copy document={data.document} action={entry.action} />}
        </Stack>
      </DialogContent>
      <DialogActions><Button onClick={onClose}>Close</Button></DialogActions>
    </Dialog>
  );
}
