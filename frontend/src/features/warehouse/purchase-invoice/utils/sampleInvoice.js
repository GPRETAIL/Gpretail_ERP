// The made-up bill behind "Test with Sample Purchase Invoice Data": the same rows as public/sample_invoice.jpg.
const ROWS = [
  ["STEEL TUMBLER", 24, 35], ["10 PLATE SET", 6, 220], ["SOUP BOWL", 12, 65], ["2 NO TRAY", 10, 85],
  ["GLASS JAR 1KG", 8, 145], ["COFFEE MUG", 36, 40], ["LUNCH BOX", 5, 310], ["WATER BOTTLE 750", 12, 175],
  ["SERVING SPOON", 48, 22], ["KADAI SMALL", 4, 480], ["CUP SAUCER", 18, 95], ["ICE CREAM BOWL", 20, 55],
];
const items = ROWS.map(([description, quantity, rate], i) => ({
  sr_no: i + 1, description, hsn: null, quantity, unit: "Pcs", rate, discount: 0, tax_percent: 0, amount: quantity * rate, selling_price: null, mrp: null, check: null, product: null,
}));
const total = items.reduce((sum, item) => sum + item.amount, 0);

// Raise the number when the picture changes: browsers and the web host keep a copy for a week.
export const SAMPLE_PHOTO = "/sample_invoice.jpg?v=2";

/** The answer /v1/invoice-ai/extract gives for the sample bill. */
export const SAMPLE_READING = {
  success: true,
  ocr_engine: "sample",
  warnings: [],
  invoice: {
    supplier: { name: "SAMPLE TRADERS", gstin: null, phone: null, address: null },
    invoice: { number: "SAMPLE-1", date: null, due_date: null },
    transport: {},
    items,
    tax: {},
    totals: { subtotal: total, total_tax: 0, grand_total: total, adds_up: true },
  },
};
