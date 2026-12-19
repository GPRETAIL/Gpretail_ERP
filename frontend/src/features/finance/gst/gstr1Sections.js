/**
 * GSTR-1 sections as the GST portal names them, and the columns each shows. The screen's tabs and the Excel
 * workbook (one sheet per section) both read these, so they never drift apart.
 */
const money = (key, label) => ({ key, label, money: true });

const taxColumns = [money("taxable", "Taxable value"), money("igst", "IGST"), money("cgst", "CGST"), money("sgst", "SGST"), money("cess", "Cess")];

export const GSTR1_SECTIONS = [
  {
    key: "b2b", sheet: "b2b", label: "B2B", help: "Sales to customers with a GSTIN, invoice by invoice.",
    columns: [{ key: "gstin", label: "GSTIN of recipient" }, { key: "customer", label: "Receiver name" }, { key: "doc_no", label: "Invoice number" },
      { key: "doc_date", label: "Invoice date" }, money("doc_value", "Invoice value"), { key: "place_of_supply", label: "Place of supply" },
      { key: "reverse_charge", label: "Reverse charge" }, { key: "rate", label: "Rate %" }, ...taxColumns],
  },
  {
    key: "b2cl", sheet: "b2cl", label: "B2CL", help: "Inter-state sales without a GSTIN where the invoice is above ₹1,00,000.",
    columns: [{ key: "doc_no", label: "Invoice number" }, { key: "doc_date", label: "Invoice date" }, money("doc_value", "Invoice value"),
      { key: "place_of_supply", label: "Place of supply" }, { key: "rate", label: "Rate %" }, ...taxColumns],
  },
  {
    key: "b2cs", sheet: "b2cs", label: "B2CS", help: "All other sales without a GSTIN, by place of supply and rate, less their returns.",
    columns: [{ key: "type", label: "Type" }, { key: "place_of_supply", label: "Place of supply" }, { key: "rate", label: "Rate %" }, ...taxColumns],
  },
  {
    key: "cdnr", sheet: "cdnr", label: "CDNR", help: "Credit notes (returns) to customers with a GSTIN.",
    columns: [{ key: "gstin", label: "GSTIN of recipient" }, { key: "customer", label: "Receiver name" }, { key: "doc_no", label: "Note number" },
      { key: "doc_date", label: "Note date" }, { key: "original_no", label: "Original invoice" }, { key: "original_date", label: "Original date" },
      money("doc_value", "Note value"), { key: "place_of_supply", label: "Place of supply" }, { key: "rate", label: "Rate %" }, ...taxColumns],
  },
  {
    key: "cdnur", sheet: "cdnur", label: "CDNUR", help: "Credit notes on B2CL invoices (inter-state, no GSTIN, above ₹1,00,000).",
    columns: [{ key: "doc_no", label: "Note number" }, { key: "doc_date", label: "Note date" }, { key: "original_no", label: "Original invoice" },
      money("doc_value", "Note value"), { key: "place_of_supply", label: "Place of supply" }, { key: "rate", label: "Rate %" }, ...taxColumns],
  },
  {
    key: "hsn_b2b", sheet: "hsn(b2b)", label: "HSN (B2B)", help: "Summary by HSN code of sales to customers with a GSTIN.",
    columns: [{ key: "hsn", label: "HSN" }, { key: "description", label: "Description" }, { key: "uqc", label: "UQC" }, { key: "qty", label: "Total quantity" },
      money("total_value", "Total value"), { key: "rate", label: "Rate %" }, ...taxColumns],
  },
  {
    key: "hsn_b2c", sheet: "hsn(b2c)", label: "HSN (B2C)", help: "Summary by HSN code of sales without a GSTIN.",
    columns: [{ key: "hsn", label: "HSN" }, { key: "description", label: "Description" }, { key: "uqc", label: "UQC" }, { key: "qty", label: "Total quantity" },
      money("total_value", "Total value"), { key: "rate", label: "Rate %" }, ...taxColumns],
  },
  {
    key: "docs", sheet: "docs", label: "Documents", help: "Number ranges of invoices and credit notes issued, with cancelled counts.",
    columns: [{ key: "nature", label: "Nature of document" }, { key: "from", label: "Sr. no. from" }, { key: "to", label: "Sr. no. to" },
      { key: "total", label: "Total number" }, { key: "cancelled", label: "Cancelled" }, { key: "net_issued", label: "Net issued" }],
  },
];

/** "Nov 2026" from "2026-11". */
export const monthLabel = (month) => {
  const [year, number] = String(month || "").split("-").map(Number);
  return year && number ? new Date(year, number - 1, 1).toLocaleDateString("en-IN", { month: "short", year: "numeric" }) : "";
};

/** Last month, the one usually being filed, as "YYYY-MM". */
export const lastMonth = (today = new Date()) => {
  const date = new Date(today.getFullYear(), today.getMonth() - 1, 1);
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}`;
};
