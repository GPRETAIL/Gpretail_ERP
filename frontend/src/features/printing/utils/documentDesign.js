/**
 * The store's design for full-page documents (Print Formats > Document Invoices): POS bills on A4, dealer invoices,
 * dealer returns, dealer receipts and customer orders. It is kept with the store's receipt settings as
 * `documentDesign`; null means no design was saved, and documents print in the standard layout.
 * The server applies the same limits (App\Support\DocumentDesign).
 */
export const DOCUMENT_TEMPLATES = ["general", "glass", "gst", "classic", "tally", "indigo", "emerald", "sunset", "landscape_dual", "minimal"];

/** Templates with a colour of their own; the accent colour applies to the others. */
export const TEMPLATE_COLORS = { gst: "#312e81", tally: "#111111", indigo: "#4f46e5", emerald: "#047857", sunset: "#c2410c", landscape_dual: "#047857" };

/** Portrait sizes in mm. */
export const PAGE_SIZES = { A4: [210, 297], A5: [148, 210] };

export const MARGIN_LIMITS = { min: 5, max: 40 };
export const TERMS_MAX_LENGTH = 1500;

/** The item table, in print order. Item and Amount always print. A column with nothing to show on a document is left out. */
export const DOCUMENT_COLUMNS = [
  { id: "sn", label: "SN" },
  { id: "item_name", label: "Item", required: true },
  { id: "item_code", label: "Item Code" },
  { id: "hsn_sac", label: "HSN/SAC" },
  { id: "qty", label: "Qty" },
  { id: "rate", label: "Rate" },
  { id: "discount", label: "Disc" },
  { id: "taxable_amt", label: "Taxable" },
  { id: "gst_rate", label: "GST %" },
  { id: "gst_amt", label: "GST" },
  { id: "total_amt", label: "Amount", required: true },
];

export const DEFAULT_DOCUMENT_DESIGN = {
  template: "general",
  pageSize: "A4",
  orientation: "portrait",
  accentColor: "#2563eb",
  watermark: { enabled: false, text: "", opacity: 12 },
  margins: { top: 10, bottom: 10, left: 10, right: 10 },
  header: { showMobile: true, showEmail: true, showGstin: true, showPan: false, showState: true },
  columns: { sn: true, item_code: false, hsn_sac: true, qty: true, rate: true, discount: true, taxable_amt: true, gst_rate: true, gst_amt: true },
  footer: {
    showTaxSummary: true, showHsnSummary: false, showInWords: true, showSavings: true,
    showBankDetails: false, bankDetails: { bankName: "", accountNo: "", ifsc: "", branch: "", upiId: "" },
    showTerms: true, termsText: "", showSignatory: true, showCustomerSign: false,
  },
};

const isObject = (value) => Boolean(value) && typeof value === "object" && !Array.isArray(value);
const flags = (defaults, value) => Object.fromEntries(Object.entries(defaults).map(([key, fallback]) =>
  [key, typeof value?.[key] === "boolean" ? value[key] : fallback]));
const within = (value, min, max, fallback) => {
  const number = value === "" || value === null ? NaN : Number(value);
  return Number.isFinite(number) ? Math.min(max, Math.max(min, number)) : fallback;
};
const text = (value, max) => (typeof value === "string" ? value.slice(0, max) : "");

/** A complete, valid design; null when the store has none. */
export const normalizeDocumentDesign = (value) => {
  if (!isObject(value)) return null;
  const base = DEFAULT_DOCUMENT_DESIGN;
  const { bankDetails, termsText: _terms, ...footerFlags } = base.footer;
  const template = DOCUMENT_TEMPLATES.includes(value.template) ? value.template : base.template;
  return {
    template,
    pageSize: PAGE_SIZES[value.pageSize] ? value.pageSize : base.pageSize,
    orientation: template === "landscape_dual" || value.orientation === "landscape" ? "landscape" : "portrait",
    accentColor: /^#[0-9a-f]{6}$/i.test(value.accentColor || "") ? value.accentColor : base.accentColor,
    watermark: {
      enabled: value.watermark?.enabled === true,
      text: text(value.watermark?.text, 40),
      opacity: within(value.watermark?.opacity, 5, 40, base.watermark.opacity),
    },
    margins: Object.fromEntries(Object.entries(base.margins).map(([side, fallback]) =>
      [side, within(value.margins?.[side], MARGIN_LIMITS.min, MARGIN_LIMITS.max, fallback)])),
    header: flags(base.header, value.header),
    columns: flags(base.columns, value.columns),
    footer: {
      ...flags(footerFlags, value.footer),
      bankDetails: Object.fromEntries(Object.keys(bankDetails).map((key) => [key, text(value.footer?.bankDetails?.[key], 100)])),
      termsText: text(value.footer?.termsText, TERMS_MAX_LENGTH),
    },
  };
};

/** The printed sheet in mm, and the watermark that goes on each one. */
export const pageSetup = (design) => {
  const [short, long] = PAGE_SIZES[design.pageSize];
  const landscape = design.orientation === "landscape";
  return {
    widthMm: landscape ? long : short,
    heightMm: landscape ? short : long,
    margins: design.margins,
    watermark: design.watermark.enabled && design.watermark.text.trim() ? { text: design.watermark.text.trim(), opacity: design.watermark.opacity } : null,
  };
};

/** Reads the sheet a designed document was built for out of its HTML; null for every other bill and document. */
export const readPageSetup = (html) => {
  const source = String(html || "");
  if (!source.includes('name="vx-page"')) return null;
  const content = new DOMParser().parseFromString(source, "text/html").querySelector('meta[name="vx-page"]')?.getAttribute("content");
  try { return content ? JSON.parse(content) : null; } catch { return null; }
};
