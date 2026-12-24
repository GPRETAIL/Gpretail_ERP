const names = (keys) => keys.map((key) => ({ key, label: key.replaceAll("_", " ").toUpperCase() })).sort((a, b) => a.label.localeCompare(b.label));

/** Kept on the item, its size or colour: every Analytical page can group by these. */
const ITEM = ["barcode", "brand", "colour", "company", "design", "hsn_code", "item", "product", "product_code", "product_group", "purchase_rate", "purchase_rate_range",
  "purchase_tax", "sale_margin_range", "sale_rate", "sale_rate_range", "sales_tax", "section", "size", "tax_percentage", "type"];
/** Known from the purchase or inventory entry the stock came in with. */
const PURCHASE = ["fit", "invoice_date", "invoice_no", "material", "pattern", "purchase_date", "purchase_month", "purchase_year", "sleeve", "stock_age_range", "style", "supplier", "supplier_city"];
/** Known from the bill. */
const BILL = ["customer", "sale_date", "sale_month", "sale_year"];

/** What each page can group by: the server's lists (AnalysisFields::of), which a server test compares with these. */
export const STOCK_FIELDS = names([...ITEM, ...PURCHASE]);
export const SALES_FIELDS = names([...ITEM, ...BILL]);
export const ITEM_FIELDS = names(ITEM);
