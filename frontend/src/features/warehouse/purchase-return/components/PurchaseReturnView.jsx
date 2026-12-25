import { Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Table, TableBody, TableCell, TableHead, TableRow, Typography } from "@mui/material";
import { TYPE } from "@/shared/theme/typeScale";
import { LINE_COLUMNS, returnDetails, returnLines, returnTotals } from "../utils/purchaseReturn";

const Pairs = ({ list }) => list.map(([label, value]) => (
  <Typography key={label} sx={{ fontSize: TYPE.small }}><Box component="span" sx={{ color: "text.secondary" }}>{label}:</Box> {value}</Typography>
));

/** A saved return, to read and print. It is not edited: delete it and enter it again. */
export default function PurchaseReturnView({ row, onClose, onPrint }) {
  return (
    <Dialog open onClose={onClose} maxWidth="md" fullWidth aria-labelledby="purchase-return-title">
      <DialogTitle id="purchase-return-title" sx={{ fontSize: 14, fontWeight: 600 }}>Purchase Return {row.return_no}</DialogTitle>
      <DialogContent dividers>
        <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", sm: "1fr 1fr" }, gap: 0.5, mb: 2 }}><Pairs list={returnDetails(row)} /></Box>
        <Box sx={{ overflowX: "auto" }}>
          <Table size="small">
            <TableHead><TableRow>{LINE_COLUMNS.map(([key, label, right]) => <TableCell key={key} align={right ? "right" : "left"}>{label}</TableCell>)}</TableRow></TableHead>
            <TableBody>
              {returnLines(row).map((line) => (
                <TableRow key={line.id}>{LINE_COLUMNS.map(([key, , right]) => <TableCell key={key} align={right ? "right" : "left"}>{line[key]}</TableCell>)}</TableRow>
              ))}
            </TableBody>
          </Table>
        </Box>
        <Box sx={{ mt: 2, textAlign: "right" }}><Pairs list={returnTotals(row)} /></Box>
        <Typography sx={{ mt: 2, fontSize: TYPE.small, color: "text.secondary" }}>A saved return cannot be changed. If it is wrong, delete it from the list and enter it again. Deleting it puts the stock back.</Typography>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose}>Close</Button>
        <Button variant="contained" onClick={() => onPrint(row)}>Print</Button>
      </DialogActions>
    </Dialog>
  );
}
