/** Words for the change log: the changes of an entry on one line, and the copy of a document as tables. */

export const ACTION_COLORS = { deleted: "error", cancelled: "error", switched_off: "warning", changed: "info", restored: "warning", added: "success", switched_on: "success" };

export const when = (value) => (value ? new Date(value).toLocaleString("en-IN", { day: "2-digit", month: "short", year: "numeric", hour: "numeric", minute: "2-digit" }) : "-");

export const money = (value) => (value === null || value === undefined ? "" : Number(value).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 }));

export function changeText({ field, from, to }) {
  if (from === null && to === "changed") return `${field} changed`;
  if (from === null) return `${field}: ${to}`;
  if (to === null) return `${field}: ${from} removed`;
  return `${field}: ${from} to ${to}`;
}

/** The first changes in one line, for the list. */
export function summary(changes = [], most = 2) {
  const more = changes.length - most;
  return changes.slice(0, most).map(changeText).join(". ") + (more > 0 ? `, and ${more} more` : "");
}

const LABELS = {
  mrp: "MRP", unit_mrp: "MRP", hsn_code: "HSN code", igst: "IGST", gstin: "GSTIN", lr_no: "LR number", lr_date: "LR date", po_no: "PO number", s_no: "No.", so_no: "SO number", qty: "Quantity",
  margin_perc: "Margin %", dis_perc: "Discount %", pur_discount: "Purchase discount", pur_discount_perc: "Purchase discount %", variant_id: "Size", created_by: "Made by", created_at: "Made on", updated_at: "Last saved",
};
// Numbers the app keeps for itself.
const INTERNAL = new Set(["id", "uuid", "stock_applied", "workflow", "invoice_workflow_status", "voucher_date", "source_id", "sync_review", "jump_change_price", "last_movement_id"]);

export function labelOf(column) {
  if (LABELS[column]) return LABELS[column];
  const words = column.replace(/_id$/, "").replace(/_no$/, "_number").replaceAll("_", " ");
  return words.charAt(0).toUpperCase() + words.slice(1);
}

function plain(value) {
  if (Array.isArray(value)) return value.map(plain).filter(Boolean).join("; ");
  if (value && typeof value === "object") return Object.values(value).map(plain).filter(Boolean).join(" ");
  return value === null || value === undefined || value === false ? "" : String(value);
}

/** One value of a copy as people read it: the name for a number that points at something, and dates in the shop's time. */
export function valueOf(column, value, names = {}) {
  const name = names[column]?.[value];
  if (name) return name;
  if (value === null || value === undefined || value === "" || (/_(id|by)$/.test(column) && /^\d+$/.test(String(value)))) return "";
  const text = plain(value);
  if (column === "igst" || /^is_/.test(column)) return text === "1" || text === "true" ? "Yes" : "";
  if (/^-?\d+\.\d{3,}$/.test(text)) return String(Number(text)); // a quantity: 2.000 is 2
  const date = /^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}:\d{2}))?/.exec(text);
  if (date && text.length <= 27) {
    return date[2] && date[2] !== "00:00:00" ? when(`${date[1]}T${date[2]}Z`) : new Date(`${date[1]}T00:00:00`).toLocaleDateString("en-IN", { day: "2-digit", month: "short", year: "numeric" });
  }
  return text;
}

// A column and the one that says the same in words or under an older name.
const SAME = { product_id: "product_name", variant_id: "size", counter_id: "counter_name", company_id: "store_id", billed_at: "sale_date", qty: "quantity", cost: "cost_price", total_price: "amount" };
const NAMED = new Set(["product_id", "variant_id", "counter_id"]);

/** True when another column of every row already shows this. */
function shownElsewhere(column, rows, names) {
  const other = SAME[column];
  return Boolean(other) && rows.every((row) => {
    const text = valueOf(other, row[other], names);
    return text !== "" && (NAMED.has(column) || text === valueOf(column, row[column], names));
  });
}

const empty = (text) => text === "" || (/^-?[\d.]+$/.test(text) && Number(text) === 0);

/** The heading of a document as [label, value] pairs. What was empty or zero is left out. */
export function headingRows({ record = {}, names = {} }) {
  const { master_details: more, ...own } = record;
  const seen = new Set();
  const all = { ...(more && !Array.isArray(more) ? more : {}), ...own };
  return Object.entries(all)
    .filter(([column]) => !INTERNAL.has(column) && !shownElsewhere(column, [all], names))
    .map(([column, value]) => [labelOf(column), valueOf(column, value, names)])
    .filter(([label, value]) => !empty(value) && !seen.has(label) && seen.add(label));
}

/** The lines of a document as tables, without the columns that are empty or zero in every line. */
export function lineTables({ lines = {}, names = {} }) {
  return Object.entries(lines).map(([title, rows]) => {
    const columns = [...new Set(rows.flatMap((row) => Object.keys(row)))].filter((column) => !INTERNAL.has(column))
      .filter((column) => rows.some((row) => !empty(valueOf(column, row[column], names))) && !shownElsewhere(column, rows, names));
    const numeric = new Set(columns.filter((column) => rows.every((row) => row[column] === undefined || (/^-?[\d.]+$/.test(String(row[column])) && !names[column]))));
    return { title, columns: columns.map((column) => ({ key: column, label: labelOf(column), numeric: numeric.has(column) })), rows: rows.map((row) => columns.map((column) => valueOf(column, row[column], names))) };
  });
}
