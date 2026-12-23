import { DEFAULT_DOCUMENT_DESIGN, normalizeDocumentDesign } from "@/features/printing/utils/documentDesign";

// The choices offered in Print Formats > Document Invoices.
export const DOCUMENT_TEMPLATE_CHOICES = [
  {
    id: "general",
    name: "General Template",
    badge: "Standard",
    badgeColor: { bg: "#dbeafe", color: "#1e40af", darkBg: "rgba(30,58,138,0.4)", darkColor: "#93c5fd" },
    description: "Clean borders, with the store and bill details side by side",
  },
  {
    id: "glass",
    name: "Glass Template",
    badge: "Modern",
    badgeColor: { bg: "#cffafe", color: "#155e75", darkBg: "rgba(22,78,99,0.4)", darkColor: "#67e8f9" },
    description: "Coloured header bar with rounded corners",
  },
  {
    id: "gst",
    name: "GST Tax Invoice",
    badge: "GST Focus",
    badgeColor: { bg: "#e0e7ff", color: "#3730a3", darkBg: "rgba(49,46,129,0.4)", darkColor: "#a5b4fc" },
    description: "Boxed layout with a dark title bar, store and bill details side by side",
  },
  {
    id: "classic",
    name: "Classic Template",
    badge: "Classic",
    badgeColor: { bg: "#fef3c7", color: "#92400e", darkBg: "rgba(120,53,15,0.4)", darkColor: "#fcd34d" },
    description: "Black and white, compact, one heavy rule under the header",
  },
  {
    id: "tally",
    name: "Tally Template",
    badge: "Tally Style",
    badgeColor: { bg: "#e2e8f0", color: "#1e293b", darkBg: "#334155", darkColor: "#e2e8f0" },
    description: "Black grid and bold headings, like a Tally voucher",
  },
  {
    id: "indigo",
    name: "Indigo Template",
    badge: "Colour",
    badgeColor: { bg: "#f3e8ff", color: "#6b21a8", darkBg: "rgba(88,28,135,0.4)", darkColor: "#d8b4fe" },
    description: "Indigo header, table headings and total",
  },
  {
    id: "emerald",
    name: "Emerald Template",
    badge: "Emerald",
    badgeColor: { bg: "#d1fae5", color: "#065f46", darkBg: "rgba(6,78,59,0.4)", darkColor: "#6ee7b7" },
    description: "Green header, table headings and total",
  },
  {
    id: "sunset",
    name: "Sunset Template",
    badge: "Sunset",
    badgeColor: { bg: "#ffedd5", color: "#9a3412", darkBg: "rgba(124,45,18,0.4)", darkColor: "#fdba74" },
    description: "Orange header, table headings and total",
  },
  {
    id: "landscape_dual",
    name: "Landscape Dual-Column",
    badge: "Wide Format",
    badgeColor: { bg: "#ccfbf1", color: "#115e59", darkBg: "rgba(19,78,74,0.4)", darkColor: "#5eead4" },
    description: "Landscape page: store, customer and bill details in three columns above a wide table",
  },
  {
    id: "minimal",
    name: "Minimalist Clean",
    badge: "Minimal",
    badgeColor: { bg: "#e5e7eb", color: "#1f2937", darkBg: "#374151", darkColor: "#d1d5db" },
    description: "Thin dividers and no boxes around the header",
  },
];

export const ACCENT_COLOR_PALETTES = [
  { name: "Royal Blue", hex: "#2563eb" },
  { name: "Emerald Green", hex: "#059669" },
  { name: "Coral Red", hex: "#dc2626" },
  { name: "Sky Cyan", hex: "#0284c7" },
  { name: "Deep Indigo", hex: "#4f46e5" },
  { name: "Amethyst Purple", hex: "#7c3aed" },
  { name: "Slate Charcoal", hex: "#1e293b" },
];

export const DESIGN_PANELS = [
  { id: "template", label: "Invoice Template" },
  { id: "customise", label: "Colour, Margins and Watermark" },
  { id: "header", label: "Header Settings" },
  { id: "table", label: "Table Settings" },
  { id: "footer", label: "Footer Settings" },
];

export const HEADER_CHOICES = [
  { key: "showMobile", label: "Phone Number" },
  { key: "showEmail", label: "Email Address" },
  { key: "showGstin", label: "GSTIN" },
  { key: "showPan", label: "PAN" },
  { key: "showState", label: "State" },
];

export const FOOTER_CHOICES = [
  { key: "showInWords", label: "Amount in Words" },
  { key: "showTaxSummary", label: "GST Summary" },
  { key: "showHsnSummary", label: "HSN / SAC Summary" },
  { key: "showSavings", label: "You Saved (when there is a discount)" },
  { key: "showSignatory", label: "Authorised Signatory" },
  { key: "showCustomerSign", label: "Customer Signature Line" },
];

export const BANK_FIELDS = [
  { key: "bankName", label: "Bank Name" },
  { key: "branch", label: "Branch" },
  { key: "accountNo", label: "Account Number" },
  { key: "ifsc", label: "IFSC" },
  { key: "upiId", label: "UPI ID" },
];

// Before designs were saved for the store, this page kept them in the browser and nothing printed from them.
const BROWSER_KEY = "vynerix_print_format_settings_v1";
const readBrowserDraft = () => {
  try { return JSON.parse(localStorage.getItem(BROWSER_KEY) || "null"); } catch { return null; }
};

/** True when this browser last had the old page on its thermal paper choice: open Thermal Receipts first. */
export const lastChoiceWasThermal = () => readBrowserDraft()?.pdfFormat === "thermal";

/** A starting point for a store with no design: this browser's old draft without its sample bank, terms and watermark, else the defaults. */
export const startingDesign = () => {
  const draft = readBrowserDraft();
  if (!draft || draft.pdfFormat === "thermal") return DEFAULT_DOCUMENT_DESIGN;
  const bank = draft.footer?.bankDetails;
  const realBank = Boolean(bank?.accountNo) && bank.accountNo !== "50200034981245";
  return normalizeDocumentDesign({
    ...draft,
    margins: null,
    watermark: { ...draft.watermark, text: draft.watermark?.text === "VYNERIX ERP" ? "" : draft.watermark?.text },
    header: { ...DEFAULT_DOCUMENT_DESIGN.header, ...draft.header },
    columns: Object.fromEntries((Array.isArray(draft.columns) ? draft.columns : []).map((column) => [column.id, column.enabled])),
    footer: {
      ...draft.footer,
      showBankDetails: realBank && draft.footer?.showBankDetails !== false,
      bankDetails: realBank ? bank : null,
      termsText: /Subject to local jurisdiction/.test(draft.footer?.termsText || "") ? "" : draft.footer?.termsText,
    },
  });
};

export const clearBrowserDraft = () => {
  try { localStorage.removeItem(BROWSER_KEY); } catch { /* storage blocked */ }
};
