import { useState } from "react";
import { Alert, Box, Paper, Table, TableBody, TableCell, TableHead, TableRow, TextField, Typography } from "@mui/material";
import { FinanceReportLayout } from "../accounting/components/FinanceReportLayout";
import { money, useFinanceReport } from "../accounting/utils/financeUtils";
import { lastMonth, monthLabel } from "./gstr1Sections";

const HEADS = ["igst", "cgst", "sgst"];

function Section({ title, help, children }) {
  return (
    <Paper variant="outlined" sx={{ overflowX: "auto", flexShrink: 0 }}>
      <Box sx={{ px: 2, pt: 1.5 }}>
        <Typography variant="subtitle2" sx={{ fontWeight: 700 }}>{title}</Typography>
        {help ? <Typography variant="caption" color="text.secondary">{help}</Typography> : null}
      </Box>
      {children}
    </Paper>
  );
}

/** Rows of [label, {taxable, igst, cgst, sgst}] under a Taxable / IGST / CGST / SGST header. */
function TaxTable({ rows, taxable = true }) {
  return (
    <Table size="small">
      <TableHead>
        <TableRow>
          <TableCell>Nature</TableCell>
          {taxable ? <TableCell align="right">Taxable value</TableCell> : null}
          <TableCell align="right">IGST</TableCell><TableCell align="right">CGST</TableCell><TableCell align="right">SGST</TableCell>
        </TableRow>
      </TableHead>
      <TableBody>
        {rows.map(([label, values, bold]) => (
          <TableRow key={label}>
            <TableCell sx={bold ? { fontWeight: 700 } : undefined}>{label}</TableCell>
            {taxable ? <TableCell align="right" sx={bold ? { fontWeight: 700 } : undefined}>{money(values?.taxable)}</TableCell> : null}
            {HEADS.map((head) => <TableCell key={head} align="right" sx={bold ? { fontWeight: 700 } : undefined}>{money(values?.[head])}</TableCell>)}
          </TableRow>
        ))}
      </TableBody>
    </Table>
  );
}

/** Finance > GSTR-3B: the month's summary return for the selected store's GSTIN, ending in the tax to pay in cash. */
export default function Gstr3b() {
  const [month, setMonth] = useState(lastMonth());
  const report = useFinanceReport("/gst/gstr3b", { month });
  const data = report.data;
  const payment = data?.payment;
  const used = payment?.credit_used || {};
  const creditPaid = (head) => (used.igst?.[head] || 0) + (used.cgst?.[head] || 0) + (used.sgst?.[head] || 0);

  return (
    <FinanceReportLayout title="GSTR-3B" error={report.error} onRefresh={report.reload}
      filters={<TextField size="small" type="month" label="Return period" value={month} onChange={(event) => setMonth(event.target.value)}
        slotProps={{ inputLabel: { shrink: true } }} sx={{ width: 170 }} />}>
      {data ? (
        <Typography variant="body2" color="text.secondary">
          {data.store?.name} · GSTIN {data.store?.gstin || "not set"} · {data.store?.state || "state not set"} · {monthLabel(data.month)}
        </Typography>
      ) : null}
      {(data?.warnings || []).map((warning) => <Alert key={warning} severity="warning">{warning}</Alert>)}

      {data ? (
        <Box sx={{ display: "flex", flexDirection: "column", gap: 1.5, overflow: "auto", minHeight: 0 }}>
          <Paper variant="outlined" sx={{ p: 2, display: "flex", gap: 4, flexWrap: "wrap", flexShrink: 0 }}>
            <Box><Typography variant="caption" color="text.secondary">Tax to pay in cash</Typography>
              <Typography variant="h5" sx={{ fontWeight: 700 }}>₹{money(payment?.cash?.total)}</Typography></Box>
            {HEADS.map((head) => (
              <Box key={head}><Typography variant="caption" color="text.secondary">{head.toUpperCase()}</Typography>
                <Typography variant="h6">₹{money(payment?.cash?.[head])}</Typography></Box>
            ))}
          </Paper>

          <Section title="3.1 Outward supplies" help="Sales less returns, the same figures as GSTR-1.">
            <TaxTable rows={[["(a) Taxable supplies (other than nil-rated and exempt)", data.outward?.taxable],
              ["(c) Nil-rated and exempt supplies", data.outward?.nil_exempt]]} />
          </Section>

          <Section title="3.2 Inter-state supplies to buyers without a GSTIN" help="Part of 3.1 (a), by place of supply.">
            <Table size="small">
              <TableHead><TableRow><TableCell>Place of supply</TableCell><TableCell align="right">Taxable value</TableCell><TableCell align="right">IGST</TableCell></TableRow></TableHead>
              <TableBody>
                {(data.inter_state_b2c || []).map((row) => (
                  <TableRow key={row.place_of_supply || "unknown"}>
                    <TableCell>{row.place_of_supply || "Not matched"}</TableCell>
                    <TableCell align="right">{money(row.taxable)}</TableCell><TableCell align="right">{money(row.igst)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
            {(data.inter_state_b2c || []).length === 0 ? <Typography variant="body2" sx={{ px: 2, pb: 1.5 }}>None this month.</Typography> : null}
          </Section>

          <Section title="4 Eligible input tax credit" help="GST on purchases (direct purchases and purchase bills) less purchase returns.">
            <TaxTable taxable={false} rows={[["(A)(5) All other ITC", data.itc?.all_other], ["(B) ITC reversed", data.itc?.reversed],
              ["(C) Net ITC available", data.itc?.net, true]]} />
          </Section>

          <Section title="5 Exempt, nil-rated and non-GST purchases">
            <Table size="small">
              <TableHead><TableRow><TableCell>Nature</TableCell><TableCell align="right">Inter-state</TableCell><TableCell align="right">Intra-state</TableCell></TableRow></TableHead>
              <TableBody><TableRow><TableCell>Purchases with no GST charged</TableCell>
                <TableCell align="right">{money(data.exempt_inward?.inter)}</TableCell><TableCell align="right">{money(data.exempt_inward?.intra)}</TableCell></TableRow></TableBody>
            </Table>
          </Section>

          <Section title="6.1 Payment of tax" help="Credit is used in the order the law sets: IGST credit first, then CGST and SGST credit; CGST credit never pays SGST.">
            <Table size="small">
              <TableHead><TableRow><TableCell>Head</TableCell><TableCell align="right">Tax payable</TableCell><TableCell align="right">Paid by credit</TableCell>
                <TableCell align="right">Paid in cash</TableCell><TableCell align="right">Credit carried forward</TableCell></TableRow></TableHead>
              <TableBody>
                {HEADS.map((head) => (
                  <TableRow key={head}>
                    <TableCell>{head.toUpperCase()}</TableCell>
                    <TableCell align="right">{money(payment?.liability?.[head])}</TableCell>
                    <TableCell align="right">{money(creditPaid(head))}</TableCell>
                    <TableCell align="right" sx={{ fontWeight: 700 }}>{money(payment?.cash?.[head])}</TableCell>
                    <TableCell align="right">{money(payment?.credit_carried_forward?.[head])}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </Section>
        </Box>
      ) : null}
    </FinanceReportLayout>
  );
}
