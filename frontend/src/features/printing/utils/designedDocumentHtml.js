import { amountInWords } from "./amountInWords";
import { DOCUMENT_COLUMNS, TEMPLATE_COLORS, normalizeDocumentDesign, pageSetup } from "./documentDesign";

/**
 * Prints any full-page document in the store's design (documentDesign.js). The same HTML is the designer's preview,
 * the browser print, the PDF and the page images sent to the print connector.
 *
 * doc: { title, number, date, partyLabel,
 *   company: { name, address, phone, email, gstin, pan, state },
 *   party: { name, address, phone, gstin }, details: [[label, value]],
 *   lines: [{ name, detail, code, hsn, qty, rate, discount, taxable, gstRate, gst, total }],
 *   totals: [{ label, value, kind: "grand" | "strong" }], taxRows: [{ label, rate, taxable, cells: [[heading, amount]] }],
 *   wordsAmount, savings, notes: [text], message, cancelled,
 *   returned: { title, lines: [{ name, qty, total }] }, payment: { amount, text, allocations: [{ number, amount }] },
 *   paymentQrHtml, codeHtml, couponHtml }
 * Every field is optional except title and company; the *Html fields are markup the app built itself.
 */
const esc = (v) => String(v ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
const num = (v) => (Number.isFinite(Number(v)) ? Number(v) : 0);
const money = (v) => num(v).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const rupees = (v) => `${num(v) < 0 ? "-" : ""}₹${money(Math.abs(num(v)))}`;
const quantity = (v) => (Number.isInteger(num(v)) ? String(num(v)) : num(v).toFixed(3));
const percent = (v) => `${Math.round(num(v) * 100) / 100}%`;
const sum = (rows, key) => rows.reduce((total, row) => total + num(row[key]), 0);
const when = (test, html) => (test ? html : "");

const COLUMN_CELLS = {
  sn: { align: "center", value: (line, index) => index + 1 },
  item_name: { align: "left", value: (line) => `<b>${esc(line.name)}</b>${when(line.detail, `<div class="dz-soft">${esc(line.detail)}</div>`)}` },
  item_code: { align: "left", value: (line) => esc(line.code), filled: (line) => line.code },
  hsn_sac: { align: "center", value: (line) => esc(line.hsn), filled: (line) => line.hsn },
  qty: { align: "right", value: (line) => quantity(line.qty), total: (lines) => quantity(sum(lines, "qty")) },
  rate: { align: "right", value: (line) => money(line.rate) },
  discount: { align: "right", value: (line) => (num(line.discount) ? money(line.discount) : ""), filled: (line) => num(line.discount), total: (lines) => money(sum(lines, "discount")) },
  taxable_amt: { align: "right", value: (line) => money(line.taxable), total: (lines) => money(sum(lines, "taxable")) },
  gst_rate: { align: "right", value: (line) => (num(line.gstRate) ? percent(line.gstRate) : ""), filled: (line) => num(line.gstRate) },
  gst_amt: { align: "right", value: (line) => money(line.gst), filled: (line) => num(line.gst), total: (lines) => money(sum(lines, "gst")) },
  total_amt: { align: "right", value: (line) => `<b>${money(line.total)}</b>`, total: (lines) => money(sum(lines, "total")) },
};

// A5 portrait, or A4 portrait with lakhs in every column, has no room for a code column: the code goes under the item name.
const isTight = (design, lines) => design.orientation === "portrait" && (design.pageSize === "A5" || sum(lines, "total") >= 1000000);

const itemsTable = (allLines, design) => {
  const codeUnderName = isTight(design, allLines) && design.columns.item_code;
  const lines = codeUnderName ? allLines.map((line) => ({ ...line, code: "", detail: [line.detail, line.code].filter(Boolean).join(" / ") })) : allLines;
  const columns = DOCUMENT_COLUMNS
    .filter((column) => column.required || design.columns[column.id])
    .map((column) => ({ ...column, ...COLUMN_CELLS[column.id] }))
    .filter((column) => !column.filled || lines.some(column.filled));
  const cell = (tag, column, html) => `<${tag} class="dz-${column.align}">${html}</${tag}>`;
  const nameAt = columns.findIndex((column) => column.id === "item_name");
  return `<table class="dz-table dz-items"><thead><tr>${columns.map((c) => cell("th", c, esc(c.label))).join("")}</tr></thead>
<tbody>${lines.map((line, index) => `<tr>${columns.map((c) => cell("td", c, c.value(line, index))).join("")}</tr>`).join("") || `<tr><td class="dz-center" colspan="${columns.length}">No items</td></tr>`}
<tr class="dz-sum">${columns.map((c, index) => cell("td", c, index === nameAt ? "Total" : c.total?.(lines) ?? "")).join("")}</tr></tbody></table>`;
};

const smallTable = (title, headings, rows) => `<div class="dz-block"><div class="dz-label">${esc(title)}</div><table class="dz-table">
<thead><tr>${headings.map((h, i) => `<th class="${i ? "dz-right" : "dz-left"}">${esc(h)}</th>`).join("")}</tr></thead>
<tbody>${rows.map((row) => `<tr>${row.map((value, i) => `<td class="${i ? "dz-right" : "dz-left"}">${esc(value)}</td>`).join("")}</tr>`).join("")}</tbody></table></div>`;

const taxSummary = (rows) => {
  const headings = [...new Set(rows.flatMap((row) => row.cells.map(([heading]) => heading)))];
  return smallTable("GST Summary", ["GST", "Taxable", ...headings], rows.map((row) => [
    row.label || percent(row.rate), money(row.taxable), ...headings.map((h) => money(row.cells.find(([heading]) => heading === h)?.[1])),
  ]));
};

const hsnSummary = (lines) => {
  const groups = new Map();
  lines.filter((line) => line.hsn).forEach((line) => {
    const key = `${line.hsn}|${num(line.gstRate)}`;
    const group = groups.get(key) || { hsn: line.hsn, rate: num(line.gstRate), taxable: 0, gst: 0 };
    group.taxable += num(line.taxable);
    group.gst += num(line.gst);
    groups.set(key, group);
  });
  return groups.size ? smallTable("HSN / SAC Summary", ["HSN/SAC", "Taxable", "GST %", "GST"],
    [...groups.values()].map((g) => [g.hsn, money(g.taxable), percent(g.rate), money(g.gst)])) : "";
};

/** Store name, then only the details that are switched on and filled in. */
const companyParts = (company, header) => ({
  name: esc(company.name),
  address: when(company.address, `<div class="dz-lines">${esc(company.address)}</div>`),
  contact: [
    header.showMobile && company.phone && `Phone: ${esc(company.phone)}`,
    header.showEmail && company.email && `Email: ${esc(company.email)}`,
  ].filter(Boolean),
  tax: [
    header.showGstin && company.gstin && `GSTIN: <b>${esc(company.gstin)}</b>`,
    header.showPan && company.pan && `PAN: <b>${esc(company.pan)}</b>`,
    header.showState && company.state && `State: ${esc(company.state)}`,
  ].filter(Boolean),
});
const items = (parts) => when(parts.length, `<div class="dz-inline">${parts.map((part) => `<span>${part}</span>`).join("")}</div>`);

const detailRows = (rows) => rows.filter(([, value]) => String(value ?? "").trim())
  .map(([label, value]) => `<div class="dz-pair"><span>${esc(label)}</span><b>${esc(value)}</b></div>`).join("");

const partyHtml = (doc) => {
  const party = doc.party || {};
  return `<div class="dz-label">${esc(doc.partyLabel || "Bill To")}</div><div class="dz-party">${esc(party.name)}</div>
${when(party.address, `<div class="dz-lines">${esc(party.address)}</div>`)}
${items([party.phone && `Phone: ${esc(party.phone)}`, party.gstin && `GSTIN: <b>${esc(party.gstin)}</b>`].filter(Boolean))}`;
};

const headerHtml = (doc, design) => {
  const company = companyParts(doc.company, design.header);
  const title = `${esc(doc.title)}${when(doc.cancelled, " (CANCELLED)")}`;
  const store = `<div class="dz-store">${company.name}</div>${company.address}${items(company.contact)}${items(company.tax)}`;
  const main = [["No", doc.number], ["Date", doc.date]];
  const details = [...main, ...(doc.details || [])];
  const partyBox = (rows) => `<div class="dz-cols dz-box"><div class="dz-half">${partyHtml(doc)}</div>${when(detailRows(rows), `<div class="dz-half dz-side">${detailRows(rows)}</div>`)}</div>`;
  const rest = doc.details || [];

  switch (design.template) {
    case "glass":
      return `<div class="dz-round"><div class="dz-band dz-cols"><div class="dz-grow"><div class="dz-store">${company.name}</div>${company.address}</div>
<div class="dz-right"><div class="dz-title">${title}</div><div>${esc(doc.number)}</div><div>${esc(doc.date)}</div></div></div>
${when(company.contact.length + company.tax.length, `<div class="dz-pad dz-tint">${items([...company.contact, ...company.tax])}</div>`)}</div>${partyBox(rest)}`;
    case "gst":
      return `<div class="dz-heavy"><div class="dz-band dz-center dz-title">${title}</div><div class="dz-cols"><div class="dz-half">${store}</div><div class="dz-half dz-side">${detailRows(details)}</div></div>
<div class="dz-pad dz-top">${partyHtml(doc)}</div></div>`;
    case "tally":
      return `<div class="dz-heavy"><div class="dz-center dz-title dz-strip">${title}</div><div class="dz-cols"><div class="dz-half">${store}</div><div class="dz-half dz-side dz-grid">${detailRows(details)}</div></div>
<div class="dz-pad dz-top">${partyHtml(doc)}</div></div>`;
    case "classic":
      return `<div class="dz-cols dz-rule"><div class="dz-grow">${store}</div><div class="dz-right"><div class="dz-title">${title}</div><div>No: <b>${esc(doc.number)}</b></div><div>Date: <b>${esc(doc.date)}</b></div></div></div>${partyBox(rest)}`;
    case "indigo":
    case "emerald":
    case "sunset":
      return `<div class="dz-flag dz-cols"><div class="dz-grow"><span class="dz-chip">${title}</span>${store}</div>
<div class="dz-card dz-right"><div class="dz-label">Number</div><div class="dz-number">${esc(doc.number)}</div><div>${esc(doc.date)}</div></div></div>${partyBox(rest)}`;
    case "landscape_dual":
      return `<div class="dz-heavy"><div class="dz-band dz-cols"><b>${company.name}</b><b>${title}</b><b>${esc(doc.number)}</b></div>
<div class="dz-cols dz-thirds"><div>${store}</div><div>${partyHtml(doc)}</div><div>${detailRows(details)}</div></div></div>`;
    case "minimal":
      return `<div class="dz-cols dz-hair"><div class="dz-grow">${store}</div><div class="dz-right"><div class="dz-soft dz-title">${title}</div><div class="dz-number">${esc(doc.number)}</div><div class="dz-soft">${esc(doc.date)}</div></div></div>
<div class="dz-cols dz-hair"><div class="dz-grow">${partyHtml(doc)}</div><div class="dz-side">${detailRows(rest)}</div></div>`;
    default:
      return `<div class="dz-frame"><div class="dz-center dz-title dz-tint">${title}</div><div class="dz-cols"><div class="dz-half">${store}</div><div class="dz-half dz-side">${detailRows(details)}</div></div></div>
<div class="dz-box dz-pad">${partyHtml(doc)}</div>`;
  }
};

const totalsHtml = (totals) => `<div class="dz-totals">${totals.map(({ label, value, kind }) =>
  `<div class="dz-pair${kind ? ` dz-${kind}` : ""}"><span>${esc(label)}</span><b>${typeof value === "number" ? rupees(value) : esc(value)}</b></div>`).join("")}</div>`;

const paymentHtml = (payment) => `<div class="dz-received"><div><div>Amount Received</div><div class="dz-amount">${rupees(payment.amount)}</div></div><div>${esc(payment.text)}</div></div>
${when(payment.allocations?.length, smallTable("Paid Against", ["Invoice", "Amount"], (payment.allocations || []).map((a) => [a.number, rupees(a.amount)])))}`;

const bankHtml = (bank) => {
  const rows = [["Bank", bank.bankName], ["Branch", bank.branch], ["Account No", bank.accountNo], ["IFSC", bank.ifsc], ["UPI ID", bank.upiId]].filter(([, value]) => value.trim());
  return when(rows.length, `<div class="dz-block"><div class="dz-label">Bank Details</div>${rows.map(([label, value]) => `<div>${label}: <b>${esc(value)}</b></div>`).join("")}</div>`);
};

const css = (design, setup, tight) => {
  const color = TEMPLATE_COLORS[design.template] || design.accentColor;
  const plain = design.template === "tally" || design.template === "classic";
  const line = design.template === "tally" ? "#111111" : "#c5cad3";
  const m = setup.margins;
  return `@page{size:${setup.widthMm}mm ${setup.heightMm}mm;margin:${m.top}mm ${m.right}mm ${m.bottom}mm ${m.left}mm}
body{margin:0;background:#fff}
.dz{font-family:Arial,'Nirmala UI',sans-serif;font-size:${design.pageSize === "A5" ? 9.5 : 11.5}px;line-height:1.4;color:#111827;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.dz *{box-sizing:border-box}
.dz-cols{display:flex;justify-content:space-between;align-items:stretch}
.dz-grow{flex:1 1 0;min-width:0}
.dz-half{flex:1 1 0;min-width:0;padding:.7em .9em}
.dz-side{border-left:1px solid ${line}}
.dz-pad{padding:.6em .9em}
.dz-top{border-top:1px solid ${line}}
.dz-left{text-align:left}.dz-center{text-align:center}.dz-right{text-align:right}
.dz-lines{white-space:pre-line}
.dz-soft{color:#6b7280}
.dz-inline span{display:inline-block;margin-right:1.2em}
.dz-store{font-size:1.75em;font-weight:700;line-height:1.2;color:${plain ? "#111111" : color}}
.dz-title{font-size:1.15em;font-weight:700;letter-spacing:.05em;text-transform:uppercase}
.dz-label{font-size:.87em;font-weight:700;color:#4b5563;text-transform:uppercase;margin-bottom:.2em}
.dz-party{font-size:1.12em;font-weight:700}
.dz-pair{display:flex;justify-content:space-between;padding:.15em 0}
.dz-pair span{color:#4b5563;padding-right:1em}
.dz-pair b{text-align:right}
.dz-box,.dz-frame{border:1px solid ${line};margin-bottom:.7em}
.dz-heavy{border:2px solid ${color};margin-bottom:.7em}
.dz-round{border:1px solid ${line};border-radius:6px;overflow:hidden;margin-bottom:.7em}
.dz-frame .dz-title{padding:.35em;border-bottom:1px solid ${line};color:${color}}
.dz-tint{background:${color}14}
.dz-strip{padding:.35em;border-bottom:1px solid ${line};background:#ececec}
.dz-grid .dz-pair{border-bottom:1px solid ${line}}.dz-grid .dz-pair:last-child{border-bottom:0}
.dz-band{background:${color};color:#fff;padding:.6em .9em}
.dz-band .dz-store{color:#fff}
.dz-rule{border-bottom:2px solid #111;padding-bottom:.6em;margin-bottom:.7em}
.dz-hair{border-bottom:1px solid #d1d5db;padding-bottom:.7em;margin-bottom:.7em}
.dz-hair .dz-side{border-left:0;min-width:32%}
.dz-flag{border:1px solid ${color}40;border-top:4px solid ${color};background:${color}0d;padding:.8em;margin-bottom:.7em}
.dz-chip{display:inline-block;background:${color};color:#fff;font-weight:700;font-size:.9em;letter-spacing:.04em;text-transform:uppercase;padding:.15em .7em;border-radius:3px;margin-bottom:.3em}
.dz-card{background:#fff;border:1px solid ${color}40;border-radius:3px;padding:.6em .8em;margin-left:1em}
.dz-number{font-size:1.15em;font-weight:700;color:${plain ? "#111111" : color}}
.dz-thirds>div{flex:1 1 0;min-width:0;padding:.6em .8em}.dz-thirds>div+div{border-left:1px solid ${line}}
.dz-thirds .dz-store{font-size:1.2em}
.dz-table{width:100%;border-collapse:collapse}
.dz-table th{background:${plain ? "#ececec" : `${color}1a`};color:${plain ? "#111111" : color};font-size:.9em;font-weight:700;padding:.45em .5em;border:1px solid ${line};white-space:nowrap}
.dz-table td{padding:.38em .5em;border:1px solid ${line};vertical-align:top}
.dz-table td.dz-right,.dz-table td.dz-center{white-space:nowrap}
.dz-items{margin-bottom:.8em${tight ? ";font-size:.9em" : ""}}${tight ? ".dz-items th,.dz-items td{padding-left:.3em!important;padding-right:.3em!important}" : ""}
.dz-items thead{display:table-header-group}
.dz-table tr{break-inside:avoid}
.dz-sum td{font-weight:700;background:#f3f4f6}
.dz-after{align-items:flex-start}
.dz-after>.dz-grow{padding-right:1.2em}
.dz-block{margin-bottom:.8em;break-inside:avoid}
.dz-totals{width:42%;min-width:16em;border:1px solid ${line};padding:.5em .8em;break-inside:avoid}
.dz-strong{font-weight:700}
.dz-strong span{color:#111827}
.dz-grand{font-size:1.2em;font-weight:700;margin:.3em -.5em;padding:.35em .5em;${plain ? "border-top:2px solid #111;border-bottom:2px solid #111" : `background:${color};color:#fff`}}
.dz-grand span{color:inherit}
.dz-received{display:flex;justify-content:space-between;align-items:center;padding:.8em 1em;margin-bottom:.8em;${plain ? "border:2px solid #111" : `background:${color};color:#fff`}}
.dz-received>div+div{text-align:right;max-width:55%}
.dz-amount{font-size:1.8em;font-weight:700}
.dz-end{align-items:flex-end;flex-wrap:wrap;margin-top:.6em;break-inside:avoid}
.dz-sign{width:15em;text-align:center;margin-left:1.5em}
.dz-sign div+div{margin-top:3.6em;border-top:1px solid #111;padding-top:.2em}
.dz-qr{text-align:center;margin-left:1.5em}
.dz-qr img,.dz-qr svg{width:90px!important;height:90px!important}
.dz-code{text-align:center;margin-left:1.5em}
.dz-code img[src^="data:image/svg"]{width:200px!important}
.dz-foot{margin-top:.8em;padding-top:.3em;border-top:1px solid #d1d5db;text-align:center;font-size:.85em;color:#6b7280}
.dz-coupon{max-width:24em}.dz-coupon .totals-row{display:flex;justify-content:space-between}.dz-coupon .section-label{font-weight:700}
.dz-mark{position:fixed;left:0;top:0;width:100%;height:100%;display:flex;align-items:center;justify-content:center;pointer-events:none;overflow:hidden}
.dz-mark div{transform:rotate(-30deg);font-size:${WATERMARK_PX}px;font-weight:700;color:#6b7280;text-align:center;text-transform:uppercase;line-height:1.1}`;
};

export const WATERMARK_PX = 60;

/** The complete HTML page. `preview` shows the paper's margins on screen; printing takes them from @page. */
export const buildDesignedDocumentHtml = (doc, savedDesign, { preview = false } = {}) => {
  const design = normalizeDocumentDesign(savedDesign);
  if (!design) throw new Error("This store has no document design.");
  const setup = pageSetup(design);
  const lines = doc.lines || [];
  const { footer } = design;
  const m = setup.margins;
  const wordsAmount = doc.wordsAmount ?? doc.payment?.amount;

  const left = [
    when(footer.showInWords && wordsAmount != null, `<div class="dz-block"><div class="dz-label">Amount in Words</div><b>${esc(amountInWords(wordsAmount))}</b></div>`),
    when(footer.showTaxSummary && doc.taxRows?.length, taxSummary(doc.taxRows || [])),
    when(footer.showHsnSummary, hsnSummary(lines)),
    when(doc.returned?.lines?.length, smallTable(doc.returned?.title, ["Item", "Qty", "Amount"], (doc.returned?.lines || []).map((r) => [r.name, quantity(r.qty), money(r.total)]))),
    when(doc.couponHtml, `<div class="dz-block dz-coupon">${doc.couponHtml}</div>`),
    ...(doc.notes || []).filter(Boolean).map((note) => `<div class="dz-block">${esc(note)}</div>`),
    when(footer.showSavings && num(doc.savings) > 0, `<div class="dz-block"><b>You saved ${rupees(doc.savings)}.</b></div>`),
    when(footer.showBankDetails, bankHtml(footer.bankDetails)),
    when(footer.showTerms && footer.termsText.trim(), `<div class="dz-block"><div class="dz-label">Terms and Conditions</div><div class="dz-lines">${esc(footer.termsText.trim())}</div></div>`),
    when(doc.message, `<div class="dz-block dz-lines">${esc(doc.message)}</div>`),
  ].join("");

  return `<!doctype html><html><head><meta charset="utf-8"><title>${esc(doc.title)} ${esc(doc.number)}</title>
<meta name="vx-page" content="${esc(JSON.stringify(setup))}">
<style>${css(design, setup, isTight(design, lines))}${when(preview, `
@media screen{body{padding:${m.top}mm ${m.right}mm ${m.bottom}mm ${m.left}mm}}`)}</style></head>
<body><div class="invoice"><div class="dz">
${headerHtml(doc, design)}
${doc.payment ? paymentHtml(doc.payment) : itemsTable(lines, design)}
<div class="dz-cols dz-after"><div class="dz-grow">${left}</div>${when(doc.totals?.length, totalsHtml(doc.totals || []))}</div>
<div class="dz-cols dz-end"><div class="dz-grow">${when(footer.showCustomerSign, "Customer Signature: ______________________")}</div>
${when(doc.codeHtml, `<div class="dz-code">${doc.codeHtml}</div>`)}
${when(doc.paymentQrHtml, `<div class="dz-qr">${doc.paymentQrHtml}</div>`)}
${when(footer.showSignatory, `<div class="dz-sign"><div><b>For ${esc(doc.company.name)}</b></div><div>Authorised Signatory</div></div>`)}</div>
<div class="dz-foot">This is a computer-generated document.</div>
${when(setup.watermark, `<div class="dz-mark" data-html2canvas-ignore="true" style="opacity:${(setup.watermark?.opacity || 0) / 100}"><div>${esc(setup.watermark?.text)}</div></div>`)}
</div></div></body></html>`;
};
