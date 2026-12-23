import {
  BILL_NUMBER_RESET_OPTIONS, CASH_OPENING_CHECKS, CREDIT_NOTE_EXPIRY_CHOICES, DEFAULT_SALES_RECEIPT_CUSTOMIZATION, PRINT_MODE_OPTIONS, RECEIPT_CODE_TYPE_OPTIONS,
  RECEIPT_FONT_OPTIONS, RECEIPT_FORMAT_OPTIONS, SALES_RECEIPT_SIZE_OPTIONS, SALE_SAVE_AS_OPTIONS, VOUCHER_EXPIRY_CHOICES, normalizeSalesReceiptCustomization,
} from "@/features/sales/customisation/utils/salesReceiptCustomisation";
import { couponRuleSummary, normalizeCouponRule } from "@/features/sales/customisation/utils/couponRule";
import {
  DEFAULT_WAREHOUSE_BARCODE_CUSTOMIZATION, WAREHOUSE_LABEL_FORMAT_OPTIONS, WAREHOUSE_PRINT_MODE_OPTIONS, normalizeWarehouseBarcodeCustomization,
} from "@/features/warehouse/barcodes/utils/barcodeCustomisation";

/**
 * Everything Application Settings lists: the name, one line of explanation, the page it is changed on and how its
 * value reads. The server sends the values as they are stored (ApplicationSettings.php, KEYS); the names, choices and
 * standard values come from the settings pages themselves, so a value reads the same here and there.
 */
export const TABS = [["all", "All"], ["sales", "Sales"], ["warehouse", "Warehouse and stock"], ["crm", "CRM"], ["hr", "HR"], ["printing", "Printing"], ["messaging", "Messaging"], ["backup", "Backup"]];

const money = (value) => `₹${Number(value || 0).toLocaleString("en-IN", { maximumFractionDigits: 2 })}`;
const yes = (value) => (value ? "Yes" : "No");
const on = (value) => (value ? "On" : "Off");
const plural = (value, word) => `${Number(value)} ${word}${Number(value) === 1 ? "" : "s"}`;
const labelOf = (options, value) => options.find((option) => option.value === value)?.label ?? String(value ?? "");
const daysOf = (options, value) => options.find((option) => option.value === Number(value))?.label ?? plural(value, "day");
const time = (value) => {
  const [hour, minute] = String(value || "00:00").split(":").map(Number);
  return `${hour % 12 || 12}:${String(minute).padStart(2, "0")} ${hour < 12 ? "AM" : "PM"}`;
};

const ROLES = { admin: "Admin", manager: "Manager", supervisor: "Supervisor", accountant: "Accountant", cashier: "Cashier" };
const DIALOG_PAGES = { pos_old: "POS Old", touch_sales: "Touch Sales", dealer_invoice: "Dealer Invoice" };
const WEEK_DAYS = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
const BACKUP_STANDARD = { schedule_enabled: false, schedule_frequency: "daily", schedule_time: "02:00", schedule_day_of_week: 1, schedule_day_of_month: 1,
  storage_mode: "local", encrypted: false, retention_daily: 7, retention_weekly: 4, retention_monthly: 12, auto_cleanup_enabled: true };

const paymentPages = (s) => [...(s.posPaymentDialogVisible ? ["POS Sales"] : []), ...(s.paymentDialogPages || []).map((page) => DIALOG_PAGES[page])].filter(Boolean).join(", ") || "No page";
const billingDate = { off: "Off: always today", auto: "Automatic: next day once the counter is closed", manual: "Manual: pick the date on POS" };
const dateChangers = (s) => {
  const { roles = [], users = [] } = s.billingDateChangers || {};
  return [...roles.map((role) => ROLES[role] || role), ...(users.length ? [`${plural(users.length, "chosen user")}`] : [])].join(", ") || "Only the company admin";
};
const reprint = (after) => (Number(after) ? `From the ${["", "2nd", "3rd", "4th"][after] || `${Number(after) + 1}th`} reprint` : "Never");
const schedule = (b) => {
  if (!b.schedule_enabled) return "Off";
  const day = { weekly: ` on ${WEEK_DAYS[b.schedule_day_of_week]}`, monthly: ` on day ${b.schedule_day_of_month}` }[b.schedule_frequency] || "";
  return `${{ daily: "Daily", weekly: "Weekly", monthly: "Monthly" }[b.schedule_frequency]}${day} at ${time(b.schedule_time)}`;
};

/** [page name, page address, tab, area, settings]; each setting: [stored names, name, explanation, how the value reads]. */
const PAGES = [
  ["Sales Customisation", "/sales/customisation", "sales", "sales", [
    ["saleSaveAs", "Sale save as", "The status a new bill starts with. Unsettled bills stay open until they are settled on the Settlement screen.", (s) => labelOf(SALE_SAVE_AS_OPTIONS, s.saleSaveAs)],
    ["billNumberReset", "Sales number reset", "How often bill numbers start again. Saved bills keep their numbers.", (s) => labelOf(BILL_NUMBER_RESET_OPTIONS, s.billNumberReset)],
    ["billNumberOverride", "Custom next sales number", "The number the next new sale starts from, for example when moving from another system.", (s) => String(s.billNumberOverride || "Not set")],
    ["settlementNumberReset", "Settlement number reset", "How often settlement numbers start again.", (s) => labelOf(BILL_NUMBER_RESET_OPTIONS, s.settlementNumberReset)],
    ["settlementNumberOverride", "Custom next settlement number", "The number the next new settlement starts from.", (s) => String(s.settlementNumberOverride || "Not set")],
    [["posPaymentDialogVisible", "paymentDialogPages"], "Payment dialogue", "The billing pages that ask how the customer pays when a bill is saved.", paymentPages],
    ["posSalespersonScan", "Scan salesperson for every item", "POS asks for the employee sticker after each item, for incentives.", (s) => on(s.posSalespersonScan)],
    ["cashOpeningCheck", "Cash Opening before billing", "What POS does when the counter's cash has not been opened for the day.", (s) => labelOf(CASH_OPENING_CHECKS, s.cashOpeningCheck)],
    ["giftCreditRedeemVisible", "Redeem gift voucher, credit note or coupon", "Shows the box on the payment screen where the cashier enters the number.", (s) => on(s.giftCreditRedeemVisible)],
    ["creditNoteExpiryDays", "Credit note validity", "How long a new credit note can be used on bills.", (s) => daysOf(CREDIT_NOTE_EXPIRY_CHOICES, s.creditNoteExpiryDays)],
    ["voucherExpiryDays", "Gift voucher validity", "How long a new gift voucher can be used, unless the person selling it picks other days.", (s) => daysOf(VOUCHER_EXPIRY_CHOICES, s.voucherExpiryDays)],
    ["couponRule", "Coupons", "When a paid bill earns the customer a coupon for a later bill.", (s) => (s.couponRule?.enabled ? couponRuleSummary(normalizeCouponRule(s.couponRule)) : "Off")],
    ["billingDateAfterClosing", "Billing date after cash closing", "The date on bills made after the counter's cash is closed.", (s) => billingDate[s.billingDateAfterClosing] || billingDate.off],
    ["billingDateChangers", "Who may change the billing date", "Used when the billing date after closing is Manual. The company admin always can.", dateChangers],
    ["deliveryVerifyAll", "Delivery: \"Verify all\" in one click", "Who may mark every item of a delivery as checked without scanning each one.", (s) => ({ everyone: "Everyone", supervisor: "Supervisors and above", off: "Off (scan every item)" }[s.deliveryVerifyAll])],
    ["reprintReasonAfter", "Ask for a reprint reason", "When Bill Reprint asks why a bill is printed again.", (s) => reprint(s.reprintReasonAfter)],
    ["reprintCopyLabels", "Copy labels on reprints", "Offers labels such as Original for recipient and Duplicate for transporter.", (s) => on(s.reprintCopyLabels)],
  ]],
  ["Warehouse Customisation", "/warehouse/customisation", "warehouse", "warehouse", [
    ["allowSaleWithoutStock", "Allow sales when the item is out of stock", "On: a bill can take the stock below zero, and the next purchase settles it. Off: an item cannot be sold beyond its stock.", (w) => on(w.allowSaleWithoutStock)],
  ]],
  ["Invoice AI", "/warehouse/invoice/ai-import", "warehouse", "invoice", [
    ["selling_percent", "Selling price margin", "Added to the purchase rate for a new selling price. The last invoice's margin is kept for the next one.", (m) => `${m.selling_percent}%`],
    ["mrp_percent", "MRP margin", "Added to the purchase rate for a new MRP. The last invoice's margin is kept for the next one.", (m) => `${m.mrp_percent}%`],
  ]],
  ["Physical Stock Audit", "/store/physical-stock-audit", "warehouse", "audit", [
    ["approve_role", "Who can approve a stock audit", "The roles allowed to approve a count and correct the stock.", (a) => ({ supervisor: "Supervisor, manager or admin", manager: "Manager or admin", admin: "Admin only" }[a.approve_role] || a.approve_role)],
    ["uncounted", "Items nobody counted", "What approval does with them, unless the approver chooses otherwise.", (a) => (a.uncounted === "zero" ? "Set their stock to zero" : "Leave their stock as it is")],
    ["reason_required", "Ask for a reason when stock differs", "Approval needs a reason when the count and the system stock differ.", (a) => yes(a.reason_required)],
    ["blind", "Hide the system stock from the people counting", "They count without seeing what the system expects.", (a) => yes(a.blind)],
  ]],
  ["Loyalty Management", "/crm/loyalty-management?tab=settings", "crm", "loyalty", [
    ["enabled", "Loyalty points", "Customers earn points on bills and redeem them later.", (l) => on(l.enabled)],
    ["spend_per_point", "Spend per point", "1 point for every this much paid in money.", (l) => money(l.spend_per_point)],
    ["redeem_value", "Value of 1 point", "What a point is worth when redeemed at POS.", (l) => money(l.redeem_value)],
    ["min_points", "Minimum points to redeem", "Fewer than this cannot be redeemed at a time.", (l) => plural(l.min_points, "point")],
    ["max_percent", "Most of a bill paid by points", "The rest is paid in money.", (l) => `${l.max_percent}%`],
    ["expiry_months", "Points expire after", "Counted from the day they were earned.", (l) => plural(l.expiry_months, "month")],
    ["otp_required", "Customer approves each redemption with an OTP", "When none can be sent, a supervisor approves. Supervisors redeem without an OTP.", (l) => yes(l.otp_required)],
  ]],
  ["Loyalty Tiers", "/crm/loyalty-management?tab=tiers", "crm", "loyalty", [
    ["tiers", "Loyalty tiers", "Customers who spend more in 12 months earn points faster.", (l) => l.tiers.map((tier) => `${tier.name}: from ${money(tier.min_spend)}, ${tier.multiplier}x points`).join("; ") || "No tiers"],
  ]],
  ["CRM Analyser", "/crm/analyser", "crm", "crm", [
    ["groups", "Customer group rules", "The days and bills that decide which group a customer is in.", ({ groups: g }) => `New: under ${g.new_days} days. Needs attention: ${g.attention_days} days. At risk: ${g.risk_days} days. Lost: ${g.lost_days} days. Loyal: ${g.loyal_bills} bills. Champion: ${g.champion_bills} bills${g.champion_spend > 0 ? ` and ${money(g.champion_spend)}` : ""}`],
  ]],
  ["Attendance", "/hrms/employee-in-out", "hr", "attendance", [
    ["default_working_hour_id", "Default working hour", "The shift of employees who have none of their own.", (a) => a.default_working_hour || "Not set"],
    ["shift_start", "Shift starts", "Used when an employee has no shift and no default working hour is set.", (a) => time(a.shift_start)],
    ["late_cutoff", "Late after", "Used when an employee has no shift and no default working hour is set.", (a) => time(a.late_cutoff)],
    [["lat", "lng", "radius_m"], "Phone check-in location", "How near the store staff must be to check in from their phone.", (a) => (a.lat === null || a.lng === null || !a.radius_m ? "Anywhere" : `Within ${a.radius_m} m of the store`)],
    ["selfie_required", "Selfie with check-in", "Asks for a photo with every check in and check out from the phone.", (a) => on(a.selfie_required)],
  ]],
  ["Payroll Settings", "/hrms/payroll-settings", "hr", "payroll", [
    ["pf.enabled", "Deduct PF", "Applies from the employee's PF eligible date, or when they have a PF number or UAN.", (p) => yes(p["pf.enabled"])],
    [["pf.employee_pct", "pf.employer_pct"], "PF rates", "The share taken from the employee and paid by the store.", (p) => `Employee ${p["pf.employee_pct"]}%, employer ${p["pf.employer_pct"]}%`],
    [["pf.cap_wages", "pf.wage_ceiling"], "PF wage ceiling", "The most Basic that PF is worked out on.", (p) => (p["pf.cap_wages"] ? money(p["pf.wage_ceiling"]) : "No ceiling")],
    ["esi.enabled", "Deduct ESI", "Taken from employees within the gross salary limit.", (p) => yes(p["esi.enabled"])],
    [["esi.employee_pct", "esi.employer_pct", "esi.gross_limit"], "ESI rates and limit", "The shares, and the highest gross salary ESI applies to.", (p) => `Employee ${p["esi.employee_pct"]}%, employer ${p["esi.employer_pct"]}%, up to ${money(p["esi.gross_limit"])}`],
    ["pt", "Professional tax", "The state whose slabs are used.", (p) => p.pt_state],
    [["ot.multiplier", "ot.hours_per_day"], "Overtime rate", "Paid to employees with OT ticked, for time beyond their shift.", (p) => `${p["ot.multiplier"]}x the hourly pay, ${p["ot.hours_per_day"]} hours in a day`],
    ["ot.requires_approval", "Overtime needs approval", "Overtime is approved in OT Approvals before it is paid.", (p) => yes(p["ot.requires_approval"])],
    ["batta.per_day", "Batta per day", "Paid per day present to employees with Beta ticked.", (p) => money(p["batta.per_day"])],
    ["exit.notice_days", "Notice period", "An employee's own Notice Period wins over this.", (p) => plural(p["exit.notice_days"] ?? 0, "day")],
    [["gratuity.enabled", "gratuity.min_years", "gratuity.days", "gratuity.divisor", "gratuity.cap"], "Gratuity", "Worked out when an employee leaves.", (p) => (p["gratuity.enabled"] ? `From ${plural(p["gratuity.min_years"], "year")} of service, ${p["gratuity.days"]} days' wages a year, up to ${money(p["gratuity.cap"])}` : "Off")],
  ]],
  ["Thermal Receipts", "/sales/receipt-formats?section=thermal", "printing", "sales", [
    ["receiptWidthInches", "Receipt size", "The paper width of printed bills.", (s) => labelOf(SALES_RECEIPT_SIZE_OPTIONS, s.receiptWidthInches) || "Not chosen"],
    ["receiptFormat", "Receipt format", "The overall look of the printed receipt.", (s) => labelOf(RECEIPT_FORMAT_OPTIONS, s.receiptFormat)],
    ["receiptFontFamily", "Receipt font", "The letters used on the printed receipt.", (s) => labelOf(RECEIPT_FONT_OPTIONS, s.receiptFontFamily)],
    ["printMode", "Receipt printing mode", "Print straight to the printer, or open the browser's print preview first.", (s) => labelOf(PRINT_MODE_OPTIONS, s.printMode)],
    ["posReceiptPrintCopies", "Receipt copies", "Copies printed for each POS bill when printing directly.", (s) => String(s.posReceiptPrintCopies)],
    [["showBarcodeOnBill", "showBarcodeOnReturnSlip"], "Code on bill and return slip", "The code that is scanned to find the bill again.", (s) => [s.showBarcodeOnBill && "Bill", s.showBarcodeOnReturnSlip && "Return slip"].filter(Boolean).join(" and ") || "Not printed"],
    ["receiptCodeType", "Barcode or QR code", "The kind of code printed on them.", (s) => labelOf(RECEIPT_CODE_TYPE_OPTIONS, s.receiptCodeType)],
    ["showDiscountOnReceipt", "Show discount on receipt", "Prints the discount given on the bill.", (s) => yes(s.showDiscountOnReceipt)],
    ["showTaxTableOnReceipt", "Show GST table on receipt", "Prints the tax split at the end of the bill.", (s) => yes(s.showTaxTableOnReceipt)],
    ["paymentQrMode", "Payment QR", "The \"Scan to Pay\" code at the end of the receipt.", (s) => ({ upi: "From the UPI ID", image: "Uploaded picture" }[s.paymentQrMode] || "None")],
    ["thankYouMessage", "Receipt footer message", "Printed at the end of the POS receipt.", (s) => s.thankYouMessage],
  ]],
  ["Document Invoices", "/sales/receipt-formats?section=documents", "printing", "sales", [
    ["documentDesign", "Invoice design", "The layout of full-page invoices.", (s) => (s.documentDesign ? "Your own design" : "Standard layout")],
  ]],
  ["Warehouse Customisation", "/warehouse/customisation", "printing", "warehouse", [
    ["printMode", "Sticker printing mode", "Print stickers straight to the printer, or open the browser's print preview first.", (w) => labelOf(WAREHOUSE_PRINT_MODE_OPTIONS, w.printMode)],
    ["codeType", "Sticker code", "The kind of code printed on item stickers.", (w) => (w.codeType === "code" ? "QR code" : "Barcode")],
    ["labelFormat", "Sticker format", "The overall look of the sticker.", (w) => labelOf(WAREHOUSE_LABEL_FORMAT_OPTIONS, w.labelFormat)],
    [["labelWidthMm", "labelHeightMm"], "Sticker size", "Width and height of one sticker.", (w) => `${w.labelWidthMm} x ${w.labelHeightMm} mm`],
  ]],
  ["Printing Configuration", "/settings/printing-configuration", "printing", "printers", [
    [[], "Printers", "Each computer keeps its own printers, so open the page on that computer to see them.", () => "Set on each computer"],
  ]],
  ["Messaging", "/settings/messaging", "messaging", "messaging", [
    ["sms", "SMS", "Sends OTPs and points reminders through your SMS account.", (m) => on(m.sms)],
    ["whatsapp", "WhatsApp", "Sends OTPs and points reminders through your WhatsApp account.", (m) => on(m.whatsapp)],
    ["email", "Email", "Sends OTPs, reminders and scheduled reports.", (m) => on(m.email)],
  ]],
  ["Backup", "/settings/backup", "backup", "backup", [
    [["schedule_enabled", "schedule_frequency", "schedule_time", "schedule_day_of_week", "schedule_day_of_month"], "Automatic backup", "When a backup is made by itself.", schedule],
    ["storage_mode", "Backup storage", "Where backups are kept.", (b) => ({ local: "Local Storage", cloud: "Cloud Storage", hybrid: "Hybrid (local and cloud)" }[b.storage_mode] || b.storage_mode)],
    ["encryption_password_encrypted", "Password on automatic backups", "Locks backups made by the schedule with your password.", (b) => (b.encrypted ? "Set" : "Not set")],
    [["auto_cleanup_enabled", "retention_daily", "retention_weekly", "retention_monthly"], "Automatic backups kept", "Older automatic backups are deleted. Backups you make yourself stay.", (b) => (b.auto_cleanup_enabled ? `The latest ${b[`retention_${b.schedule_frequency}`]}` : "All of them")],
  ]],
];

/** Stored names per area, for the test that keeps this list and the server's in step. */
export const USED_KEYS = PAGES.flatMap(([, , , area, settings]) => settings.flatMap(([keys]) => [keys].flat().map((key) => `${area}.${key}`)));

/** Stored values with the standard ones filled in, the way each settings page fills them in. */
const complete = (values = {}) => ({
  ...values,
  sales: { ...normalizeSalesReceiptCustomization({ ...DEFAULT_SALES_RECEIPT_CUSTOMIZATION, ...values.sales }), documentDesign: values.sales?.documentDesign },
  warehouse: normalizeWarehouseBarcodeCustomization({ ...DEFAULT_WAREHOUSE_BARCODE_CUSTOMIZATION, ...values.warehouse }),
  backup: { ...BACKUP_STANDARD, ...values.backup },
  printers: {},
});

/** The latest change of a setting. A first save that kept the standard value is not shown as a change. */
const lastChange = (changes, area, keys, isStandard) => keys.map((key) => changes[`${area}.${key}`])
  .filter((change) => change && !(change.first && isStandard)).sort((a, b) => b.at.localeCompare(a.at))[0] || null;

/** The answer from the server as rows to show. */
export const settingRows = ({ values, changes = {} }) => {
  const current = complete(values);
  const standard = complete();
  return PAGES.flatMap(([page, path, tab, area, settings]) => settings.map(([names, label, help, read]) => {
    const keys = [names].flat();
    const value = read(current[area]);
    return { id: `${area}.${label}`, page, path, tab, label, help, value, change: lastChange(changes, area, keys, standard[area] !== undefined && value === read(standard[area])) };
  }));
};

/** Every word typed must appear in the name, explanation, value, page or tab. */
export const searchRows = (rows, text) => {
  const words = text.trim().toLowerCase().split(/\s+/).filter(Boolean);
  const tabs = Object.fromEntries(TABS);
  return rows.filter((row) => {
    const all = `${row.label} ${row.help} ${row.value} ${row.page} ${tabs[row.tab]}`.toLowerCase();
    return words.every((word) => all.includes(word));
  });
};
