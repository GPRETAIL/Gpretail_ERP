import { escapeHtml } from "@/shared/utils/escapeHtml";

const money = (value) => (Number(value) || 0).toFixed(2);

/** "2026-12-20T00:00:00.000000Z" as 20/12/2026. */
export const returnDay = (value) => {
  const [, year, month, day] = String(value || "").match(/^(\d{4})-(\d{2})-(\d{2})/) || [];
  return year ? `${day}/${month}/${year}` : "-";
};
export const returnQty = (row) => (row?.items || []).reduce((sum, item) => sum + (Number(item.quantity) || 0), 0);

/** What a saved return says about itself, in the order the opened return and its print show it. */
export const returnDetails = (row) => [
  ["Return No", row.return_no],
  ["Date", returnDay(row.return_date)],
  ["Type", row.type],
  ["Company", row.store?.name],
  ["Supplier", row.supplier?.name],
  ["Ship To", row.ship_to?.name],
  ["Agent", row.agent?.name],
  ["Stock Location", row.stock_location],
  ["Transport", row.transport?.name],
  ["LR No", row.lr_no],
  ["LR Date", row.lr_date && returnDay(row.lr_date)],
  ["Remarks", row.reason],
].filter(([, value]) => value);

/** The label sent back; a line entered without one shows the product's own code. */
export const returnLines = (row) => (row.items || []).map((item) => ({
  id: item.id,
  barcode: item.barcode?.barcode || item.product?.barcode || "-",
  product: item.barcode?.product_name || item.product?.name || "-",
  design: item.barcode?.design_no || "-",
  qty: Number(item.quantity) || 0,
  rate: money(item.rate),
  discount: money(item.discount_amount),
  tax: money(item.tax_amount),
  amount: money(item.total),
}));

/** A return from before the total held them has no tax_amount: only its total is known. */
export const returnTotals = (row) => [
  ["Total Qty", returnQty(row)],
  ...(row.tax_amount == null ? [] : [
    ["Goods", money(row.subtotal)],
    ["Discount", money(row.discount_amount)],
    ["Packing Price", money(row.packing_price)],
    ["GST", money(row.tax_amount)],
  ]),
  ["Total Amount", money(row.total_amount)],
];

export const LINE_COLUMNS = [["barcode", "Barcode"], ["product", "Product"], ["design", "Design"], ["qty", "Qty", true], ["rate", "Rate", true],
  ["discount", "Discount", true], ["tax", "GST", true], ["amount", "Amount", true]];

export const printPurchaseReturn = (printHtml, row) => {
  const pairs = (list) => list.map(([label, value]) => `<div><strong>${label}:</strong> ${escapeHtml(value)}</div>`).join("");
  const cell = (tag, right, value) => `<${tag}${right ? ' class="right"' : ""}>${escapeHtml(value)}</${tag}>`;
  const html = `
      <html>
        <head>
          <title>Purchase Return ${escapeHtml(row.return_no)}</title>
          <style>
            body { font-family: Arial, sans-serif; padding: 24px; }
            h2 { margin: 0 0 8px 0; }
            .meta { margin-bottom: 16px; font-size: 14px; }
            table { width: 100%; border-collapse: collapse; font-size: 13px; }
            th, td { border: 1px solid #ddd; padding: 8px; }
            th { background: #f3f4f6; text-align: left; }
            .right { text-align: right; }
            .totals { margin-top: 16px; font-size: 14px; text-align: right; }
          </style>
        </head>
        <body>
          <h2>Purchase Return</h2>
          <div class="meta">${pairs(returnDetails(row))}</div>
          <table>
            <thead><tr><th>#</th>${LINE_COLUMNS.map(([, label, right]) => cell("th", right, label)).join("")}</tr></thead>
            <tbody>${returnLines(row).map((line, index) => `<tr><td>${index + 1}</td>${LINE_COLUMNS.map(([key, , right]) => cell("td", right, line[key])).join("")}</tr>`).join("")}</tbody>
          </table>
          <div class="totals">${pairs(returnTotals(row))}</div>
        </body>
      </html>
    `;
  printHtml(html, {
    label: `PurchaseReturn-${row.return_no || row.id || "print"}`,
    docType: "purchase_return",
    companyId: Number(row.store_id || row.store?.id || 0) || undefined,
    copies: 1,
  });
};
