import { useState } from "react";
import { Alert, Box, Button, Paper, Tab, Table, TableBody, TableCell, TableHead, TableRow, Tabs, TextField, Typography } from "@mui/material";
import { Download } from "lucide-react";
import { toast } from "react-toastify";
import { FinanceReportLayout } from "../accounting/components/FinanceReportLayout";
import { money, useFinanceReport } from "../accounting/utils/financeUtils";
import { GSTR1_SECTIONS, lastMonth, monthLabel } from "./gstr1Sections";
import { buildGstr1Workbook, downloadBlob } from "./gstr1Excel";

const SUMMARY_KEYS = ["b2b", "b2cl", "b2cs", "cdnr", "cdnur"];

/** Finance > GSTR-1: the month's outward supplies for the selected store's GSTIN, by GST portal section, with Excel export. */
export default function Gstr1() {
  const [month, setMonth] = useState(lastMonth());
  const [tab, setTab] = useState("b2b");
  const [exporting, setExporting] = useState(false);
  const report = useFinanceReport("/gst/gstr1", { month });
  const data = report.data;
  const section = GSTR1_SECTIONS.find((item) => item.key === tab);
  const rows = data?.[tab] || [];

  const exportExcel = async () => {
    setExporting(true);
    try {
      downloadBlob(await buildGstr1Workbook(data), `GSTR-1_${data?.store?.gstin || "store"}_${month}.xlsx`);
    } catch {
      toast.error("Could not create the Excel file. Try again.");
    } finally {
      setExporting(false);
    }
  };

  return (
    <FinanceReportLayout title="GSTR-1" error={report.error} onRefresh={report.reload}
      filters={<TextField size="small" type="month" label="Return period" value={month} onChange={(event) => setMonth(event.target.value)}
        slotProps={{ inputLabel: { shrink: true } }} sx={{ width: 170 }} />}
      actions={<Button size="small" variant="contained" startIcon={<Download size={14} />} disabled={!data || exporting} onClick={exportExcel}>Excel</Button>}>
      {/* The heading and summary keep their place while loading, so the page does not jump. */}
      {data || !report.error ? (
        <Typography variant="body2" color="text.secondary">
          {data ? `${data.store?.name} · GSTIN ${data.store?.gstin || "not set"} · ${data.store?.state || "state not set"} · ${monthLabel(data.month)}` : "Loading…"}
        </Typography>
      ) : null}
      {(data?.warnings || []).map((warning) => <Alert key={warning} severity="warning">{warning}</Alert>)}

      {data || !report.error ? (
        <Paper variant="outlined" sx={{ overflow: "auto", flexShrink: 0 }}>
          <Table size="small">
            <TableHead>
              <TableRow>
                <TableCell>Section</TableCell><TableCell align="right">Records</TableCell><TableCell align="right">Taxable value</TableCell>
                <TableCell align="right">IGST</TableCell><TableCell align="right">CGST</TableCell><TableCell align="right">SGST</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {SUMMARY_KEYS.map((key) => {
                const row = data?.summary?.[key] || {};
                const label = GSTR1_SECTIONS.find((item) => item.key === key)?.label;
                return (
                  <TableRow key={key} hover sx={{ cursor: "pointer" }} onClick={() => setTab(key)}>
                    <TableCell>{label}{row.sign < 0 ? " (less)" : ""}</TableCell>
                    <TableCell align="right">{data ? row.records || 0 : "…"}</TableCell>
                    {["taxable", "igst", "cgst", "sgst"].map((column) => <TableCell key={column} align="right">{data ? money(row[column]) : "…"}</TableCell>)}
                  </TableRow>
                );
              })}
              <TableRow>
                <TableCell sx={{ fontWeight: 700 }}>Net total</TableCell><TableCell />
                {["taxable", "igst", "cgst", "sgst"].map((key) => (
                  <TableCell key={key} align="right" sx={{ fontWeight: 700 }}>{data ? money(data.summary?.total?.[key]) : "…"}</TableCell>
                ))}
              </TableRow>
            </TableBody>
          </Table>
        </Paper>
      ) : null}

      <Paper variant="outlined" sx={{ flex: 1, minHeight: { xs: 320, md: 240 }, display: "flex", flexDirection: "column" }}>
        <Tabs value={tab} onChange={(_, value) => setTab(value)} variant="scrollable" scrollButtons="auto">
          {GSTR1_SECTIONS.map((item) => <Tab key={item.key} value={item.key} label={`${item.label} (${(data?.[item.key] || []).length})`} />)}
        </Tabs>
        <Typography variant="caption" color="text.secondary" sx={{ px: 2, pt: 1 }}>{section?.help}</Typography>
        <Box sx={{ overflow: "auto", flex: 1, minHeight: 0 }}>
          <Table size="small" stickyHeader>
            <TableHead>
              <TableRow>{section?.columns.map((column) => <TableCell key={column.key} align={column.money ? "right" : "left"}>{column.label}</TableCell>)}</TableRow>
            </TableHead>
            <TableBody>
              {rows.map((row, index) => (
                <TableRow key={`${row.doc_no || row.hsn || row.place_of_supply || row.nature}-${row.rate}-${index}`} hover>
                  {section.columns.map((column) => (
                    <TableCell key={column.key} align={column.money ? "right" : "left"}>{column.money ? money(row[column.key]) : row[column.key] ?? ""}</TableCell>
                  ))}
                </TableRow>
              ))}
            </TableBody>
          </Table>
          {data && rows.length === 0 ? <Typography variant="body2" sx={{ p: 2 }}>Nothing to report in this section for {monthLabel(data.month)}.</Typography> : null}
        </Box>
      </Paper>
    </FinanceReportLayout>
  );
}
