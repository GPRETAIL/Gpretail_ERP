// Existing store configuration keys remain unchanged during the editor migration.
export const SALES_BEHAVIOUR_KEYS = [
  "billNumberReset", "billNumberOverride", "settlementNumberReset", "settlementNumberOverride",
  "saleSaveAs", "posPaymentDialogVisible", "posSalespersonScan", "deliveryVerifyAll", "billingDateAfterClosing", "billingDateChangers", "reprintReasonAfter", "reprintCopyLabels", "requireCashOpening", "cashOpeningCheck", "creditNoteExpiryDays", "voucherExpiryDays", "giftCreditRedeemVisible", "couponRule", "paymentDialogPages",
];

export const salesSettingsSectionPatch = (settings, section) => Object.fromEntries(
  Object.entries(settings).filter(([key]) => section === "sales"
    ? SALES_BEHAVIOUR_KEYS.includes(key)
    : key !== "documentDesign" && !SALES_BEHAVIOUR_KEYS.includes(key)) // the design is saved by Document Invoices
);
