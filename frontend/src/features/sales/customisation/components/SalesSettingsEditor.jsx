import { TYPE } from "@/shared/theme/typeScale";
import { NO_SCREEN_SCALE } from "@/shared/theme/uiScale";
import BillingDateChangers from "./BillingDateChangers";
import CouponRuleEditor from "./CouponRuleEditor";
import { isTenantAdmin } from "@/features/auth/utils/accessControl";
import React, { useCallback, useEffect, useMemo, useState } from "react";
import { Eye, RotateCcw, Save, Minus, Plus, X } from "lucide-react";
import { useSelector } from "react-redux";
import { toast } from "react-toastify";
import api from "@/shared/api/apiClient";
import { fetchReceiptCompanyInfo } from "@/features/printing/utils/receiptCompanyInfo";
import { readPageSetup } from "@/features/printing/utils/documentDesign";
import { buildPosSaleReceiptHtml } from "@/features/printing/utils/posReceiptHtml";
import { salesSettingsSectionPatch } from "@/features/sales/customisation/utils/salesSettingsSections";
import {
  buildSalesReceiptGeneralLayout,
  buildSalesReceiptTaxRows,
  buildReceiptCodeMarkupAsync,
  buildReceiptCodeMarkupSync,
  buildReceiptFormatCss,
  DEFAULT_SALES_RECEIPT_CUSTOMIZATION,
  DEFAULT_SALES_RECEIPT_GENERAL_FIELDS,
  DEFAULT_SALES_RECEIPT_PRODUCT_FIELDS,
  DEFAULT_SALES_RECEIPT_TAX_FIELDS,
  getVisibleSalesReceiptProductColumns,
  getVisibleSalesReceiptTaxColumns,
  getSalesReceiptFontCss,
  getSalesReceiptRateWithTax,
  getPosBillBarcodeValue,
  getSalesReceiptWidthCss,
  loadSalesReceiptCustomization,
  normalizeSalesReceiptCustomization,
  fetchSalesReceiptCustomization,
  SALES_RECEIPT_DISCOUNT_DISPLAY_OPTIONS,
  SALES_RECEIPT_GENERAL_FIELD_DEFINITIONS,
  SALES_RECEIPT_POSITION_OPTIONS,
  SALES_RECEIPT_PRODUCT_FIELD_DEFINITIONS,
  SALES_RECEIPT_SIZE_OPTIONS,
  SALES_RECEIPT_TAX_FIELD_DEFINITIONS,
  SETTLEMENT_NUMBER_RESET_OPTIONS,
  BILL_NUMBER_RESET_OPTIONS,
  RECEIPT_FONT_OPTIONS,
  RECEIPT_FORMAT_OPTIONS,
  SALE_SAVE_AS_OPTIONS,
  PRINT_MODE_OPTIONS,
  RECEIPT_CODE_TYPE_OPTIONS,
  PAYMENT_QR_MODE_OPTIONS,
  PAYMENT_QR_SIZE_MIN,
  PAYMENT_QR_SIZE_MAX,
  PAYMENT_QR_SIZE_STEP,
  buildPaymentQrMarkup,
  readPaymentQrImageFile,
  saveSalesReceiptCustomization,
  shouldShowSalesReceiptDiscountColumn,
  wrapSalesReceiptText,
  PAYMENT_DIALOG_PAGES,
  CASH_OPENING_CHECKS,
  CREDIT_NOTE_EXPIRY_CHOICES,
  VOUCHER_EXPIRY_CHOICES,
} from "@/features/sales/customisation/utils/salesReceiptCustomisation";
import { Box, Stack, Typography, TextField, Button, IconButton, Switch, FormControlLabel, Table, TableHead, TableBody, TableRow, TableCell, Dialog, DialogTitle, DialogContent, Tabs, Tab, MenuItem, alpha } from "@mui/material";
import { FIELD_HEIGHT, muiFieldSx } from "@/shared/theme/formControlSizes";
import InfoHint from "@/shared/components/InfoHint";

const fieldLabelSx = { mb: 0.5, display: "block", fontSize: TYPE.small, fontWeight: 700, textTransform: "uppercase", letterSpacing: 0.5, color: "text.secondary" };
const baseCardSx = { borderRadius: "14px", border: "1px solid", borderColor: "divider", bgcolor: "background.paper", boxShadow: 1 };
const radioPillSx = (active) => ({
  display: "flex",
  cursor: "pointer",
  alignItems: "center",
  gap: 1,
  borderRadius: "7px",
  border: "1px solid",
  borderColor: active ? "primary.main" : "divider",
  bgcolor: active ? (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.16 : 0.08) : "background.paper",
  color: active ? "primary.main" : "text.secondary",
  px: 2,
  py: 1,
  fontSize: 12.25,
});

const sampleItems = [
  { name: "Premium Cotton Shirt", qty: 1, rate: 1237.14, taxPerc: 5 },
  { name: "Slim Fit Trouser", qty: 1, rate: 1695.54, taxPerc: 12 },
  { name: "Casual Denim", qty: 2, rate: 973.21, taxPerc: 5 },
];

const formatMoney = (value) =>
  Number(value || 0).toLocaleString("en-IN", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });

const receiptTableHeadSx = { bgcolor: "#165da8", px: 1.5, py: 1.5, textAlign: "left", fontSize: 12.25, fontWeight: 600, color: "#fff" };
const receiptTableCellSx = { border: "1px solid", borderColor: "divider", px: 1.5, py: 1.5, verticalAlign: "middle", fontSize: 12.25, color: "text.secondary" };
const receiptTableInputSx = muiFieldSx;
const footerFieldKeys = new Set(["paid", "receivedAmount", "balanceAmt", "youSaved", "tax"]);

const RadioCell = ({ name, checked, onChange }) => (
  <Box component="label" sx={{ display: "flex", alignItems: "center", justifyContent: "center" }}>
    <Box component="input" type="radio" name={name} checked={checked} onChange={onChange} sx={{ height: 16, width: 16 }} />
  </Box>
);

const ReceiptFieldTable = ({
  title,
  rows,
  onToggleVisible,
  onPositionChange,
  onLineChange,
}) => (
  <Box sx={{ ...baseCardSx, overflow: "hidden" }}>
    <Box sx={{ borderBottom: 1, borderColor: "divider", px: 2.5, py: 2 }}>
      <Typography sx={{ fontSize: 17.5, fontWeight: 600, color: "text.primary" }}>{title}</Typography>
    </Box>
    <Box sx={{ overflowX: "auto" }}>
      <Table sx={{ minWidth: "100%", borderCollapse: "collapse" }}>
        <TableHead>
          <TableRow>
            <TableCell sx={receiptTableHeadSx}>Title</TableCell>
            <TableCell sx={receiptTableHeadSx}>Position</TableCell>
            <TableCell sx={{ ...receiptTableHeadSx, width: 96, textAlign: "center" }}>Hide</TableCell>
            <TableCell sx={{ ...receiptTableHeadSx, width: 96, textAlign: "center" }}>Show</TableCell>
            <TableCell sx={receiptTableHeadSx}>Line</TableCell>
          </TableRow>
        </TableHead>
        <TableBody>
          {rows.map((row, index) => (
            <TableRow key={row.key} sx={{ bgcolor: index % 2 === 0 ? "action.hover" : "background.paper" }}>
              <TableCell sx={receiptTableCellSx}>{row.label}</TableCell>
              <TableCell sx={receiptTableCellSx}>
                {row.hasPosition ? (
                  <TextField
                    select
                    value={row.position}
                    onChange={(event) => onPositionChange(row.key, event.target.value)}
                    size="small"
                    fullWidth
                    slotProps={{ select: { native: true } }}
                    sx={receiptTableInputSx}
                  >
                    {SALES_RECEIPT_POSITION_OPTIONS.map((option) => (
                      <option key={option.value} value={option.value}>
                        {option.label.toLowerCase()}
                      </option>
                    ))}
                  </TextField>
                ) : (
                  <Box sx={{ height: FIELD_HEIGHT, borderRadius: "2px", bgcolor: "action.hover" }} />
                )}
              </TableCell>
              <TableCell sx={receiptTableCellSx}>
                <RadioCell
                  name={`${title}-${row.key}`}
                  checked={!row.visible}
                  onChange={() => onToggleVisible(row.key, false)}
                />
              </TableCell>
              <TableCell sx={receiptTableCellSx}>
                <RadioCell
                  name={`${title}-${row.key}`}
                  checked={row.visible}
                  onChange={() => onToggleVisible(row.key, true)}
                />
              </TableCell>
              <TableCell sx={receiptTableCellSx}>
                {row.hasLine ? (
                  <TextField
                    type="text"
                    slotProps={{ htmlInput: { inputMode: "numeric" } }}
                    value={row.line}
                    onChange={(event) => onLineChange(row.key, event.target.value)}
                    size="small"
                    fullWidth
                    sx={receiptTableInputSx}
                  />
                ) : (
                  <Box sx={{ height: FIELD_HEIGHT, borderRadius: "2px", bgcolor: "action.hover" }} />
                )}
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </Box>
  </Box>
);

const ReceiptVisibilityTable = ({ title, rows, onToggleVisible }) => (
  <Box sx={{ ...baseCardSx, overflow: "hidden" }}>
    <Box sx={{ borderBottom: 1, borderColor: "divider", px: 2.5, py: 2 }}>
      <Typography sx={{ fontSize: 17.5, fontWeight: 600, color: "text.primary" }}>{title}</Typography>
    </Box>
    <Box sx={{ overflowX: "auto" }}>
      <Table sx={{ minWidth: "100%", borderCollapse: "collapse" }}>
        <TableHead>
          <TableRow>
            <TableCell sx={receiptTableHeadSx}>Title</TableCell>
            <TableCell sx={{ ...receiptTableHeadSx, width: 96, textAlign: "center" }}>Hide</TableCell>
            <TableCell sx={{ ...receiptTableHeadSx, width: 96, textAlign: "center" }}>Show</TableCell>
          </TableRow>
        </TableHead>
        <TableBody>
          {rows.map((row, index) => (
            <TableRow key={row.key} sx={{ bgcolor: index % 2 === 0 ? "action.hover" : "background.paper" }}>
              <TableCell sx={receiptTableCellSx}>{row.label}</TableCell>
              <TableCell sx={receiptTableCellSx}>
                <RadioCell
                  name={`${title}-${row.key}`}
                  checked={!row.visible}
                  onChange={() => onToggleVisible(row.key, false)}
                />
              </TableCell>
              <TableCell sx={receiptTableCellSx}>
                <RadioCell
                  name={`${title}-${row.key}`}
                  checked={row.visible}
                  onChange={() => onToggleVisible(row.key, true)}
                />
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </Box>
  </Box>
);

/** Same chrome as Product table: Title + one radio per copy count (1–3). */
const PosReceiptCopiesTable = ({ copies, onChangeCopies }) => (
  <Box sx={{ ...baseCardSx, overflow: "hidden" }}>
    <Box sx={{ borderBottom: 1, borderColor: "divider", px: 2.5, py: 2 }}>
      <Typography sx={{ fontSize: 17.5, fontWeight: 600, color: "text.primary" }}>Copies</Typography>
    </Box>
    <Box sx={{ overflowX: "auto" }}>
      <Table sx={{ minWidth: "100%", borderCollapse: "collapse" }}>
        <TableHead>
          <TableRow>
            <TableCell sx={receiptTableHeadSx}>Title</TableCell>
            <TableCell sx={{ ...receiptTableHeadSx, width: 96, textAlign: "center" }}>1</TableCell>
            <TableCell sx={{ ...receiptTableHeadSx, width: 96, textAlign: "center" }}>2</TableCell>
            <TableCell sx={{ ...receiptTableHeadSx, width: 96, textAlign: "center" }}>3</TableCell>
          </TableRow>
        </TableHead>
        <TableBody>
          <TableRow sx={{ bgcolor: "action.hover" }}>
            <TableCell sx={receiptTableCellSx}>Receipt prints</TableCell>
            {[1, 2, 3].map((n) => (
              <TableCell key={n} sx={receiptTableCellSx}>
                <RadioCell
                  name="pos-receipt-copies-table"
                  checked={Number(copies ?? 1) === n}
                  onChange={() => onChangeCopies(n)}
                />
              </TableCell>
            ))}
          </TableRow>
        </TableBody>
      </Table>
    </Box>
  </Box>
);

const DiscountDisplayCard = ({ value, onChange }) => (
  <Box sx={{ ...baseCardSx, p: 2.5 }}>
    <Typography component="label" sx={fieldLabelSx}>Show Discount As</Typography>
    <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1.5 }}>
      {SALES_RECEIPT_DISCOUNT_DISPLAY_OPTIONS.map((option) => (
        <Stack
          component="label"
          key={option.value}
          direction="row"
          spacing={1}
          sx={radioPillSx(value === option.value)}
        >
          <Box
            component="input"
            type="radio"
            name="sales-discount-display"
            value={option.value}
            checked={value === option.value}
            onChange={() => onChange(option.value)}
            sx={{ height: 16, width: 16 }}
          />
          <Box component="span">{option.label}</Box>
        </Stack>
      ))}
    </Stack>
  </Box>
);

const ToggleCard = ({ label, hint, checked, onChange }) => (
  <Stack
    component="label"
    direction="row"
    spacing={2}
    sx={{
      cursor: "pointer",
      alignItems: "flex-start",
      justifyContent: "space-between",
      borderRadius: "10.5px",
      border: "1px solid",
      borderColor: "divider",
      bgcolor: "action.hover",
      px: 2,
      py: 1.5,
      "&:hover": { borderColor: "primary.light", bgcolor: (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.12 : 0.06) },
    }}
  >
    <Box sx={{ minWidth: 0 }}>
      <Typography sx={{ fontSize: 12.25, fontWeight: 600, color: "text.primary" }}>{label}</Typography>
      <Typography sx={{ mt: 0.5, fontSize: TYPE.small, lineHeight: 1.4, color: "text.secondary" }}>{hint}</Typography>
    </Box>
    <Box sx={{ pt: 0.25 }}>
      <Switch checked={checked} onChange={(event) => onChange(event.target.checked)} size="small" />
    </Box>
  </Stack>
);

const SizeOption = ({ option, selected, onSelect }) => (
  <Button
    type="button"
    onClick={() => onSelect(selected ? "" : option.value)}
    sx={{
      display: "block",
      textAlign: "left",
      textTransform: "none",
      borderRadius: "10.5px",
      border: "1px solid",
      borderColor: selected ? "primary.main" : "divider",
      bgcolor: selected ? (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.16 : 0.08) : "background.paper",
      boxShadow: selected ? 1 : 0,
      color: selected ? "primary.main" : "text.secondary",
      px: 2,
      py: 1.5,
      "&:hover": { borderColor: selected ? "primary.main" : "primary.light", bgcolor: selected ? undefined : (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.12 : 0.06) },
    }}
  >
    <Typography sx={{ fontSize: 12.25, fontWeight: 600, color: "inherit" }}>{option.label}</Typography>
    <Typography sx={{ mt: 0.5, fontSize: TYPE.small, color: selected ? "primary.main" : "text.secondary" }}>{option.description || "Receipt size"}</Typography>
  </Button>
);

const PreviewMetaInlineGroup = ({ items, align = "left" }) => {
  // Always render the wrapper, even with zero items: this is one of three fixed CSS Grid columns
  // (see PreviewMetaLine below). Returning null here removes the DOM node entirely, which drops it
  // out of the grid's auto-placement -- the next group then slides into this one's column instead
  // of its own (e.g. a line with only a left + right item, no center, was rendering "right" in the
  // middle column because the empty center group vanished and right auto-placed into column 2).
  const justifyContent = align === "right" ? "flex-end" : align === "center" ? "center" : "flex-start";
  const textAlign = align === "right" ? "right" : align === "center" ? "center" : "left";

  return (
    <Box sx={{ display: "flex", flexWrap: "wrap", columnGap: "10.5px", rowGap: "1.75px", justifyContent, textAlign }}>
      {items.map((item) => (
        <Box component="span" key={item.key} sx={{ whiteSpace: "nowrap" }}>
          <span>{item.label}: </span>
          <Box component="span" sx={item.key === "salesNo" ? { fontFamily: "monospace", fontWeight: 600 } : undefined}>
            {item.value}
          </Box>
        </Box>
      ))}
    </Box>
  );
};

const PreviewMetaLine = ({ line }) => {
  const items = Array.isArray(line?.items) ? line.items : [];
  const positions = Array.from(new Set(items.map((item) => item.position || "left")));

  if (positions.length <= 1) {
    return <PreviewMetaInlineGroup items={items} align={positions[0] || "left"} />;
  }

  const leftItems = items.filter((item) => item.position === "left");
  const centerItems = items.filter((item) => item.position === "center");
  const rightItems = items.filter((item) => item.position === "right");

  return (
    <Box sx={{ display: "grid", gridTemplateColumns: "repeat(3, 1fr)", alignItems: "flex-start", gap: "7px" }}>
      <PreviewMetaInlineGroup items={leftItems} align="left" />
      <PreviewMetaInlineGroup items={centerItems} align="center" />
      <PreviewMetaInlineGroup items={rightItems} align="right" />
    </Box>
  );
};

const PX_PER_MM = 96 / 25.4;
const STANDARD_A4 = { widthMm: 210, heightMm: 297, margins: { top: 14, right: 14, bottom: 14, left: 14 } }; // the standard invoice's @page

/** The invoice that prints, shown as a whole sheet shrunk to the width available. */
const A4InvoicePreview = ({ html }) => {
  const { widthMm, heightMm, margins: m } = readPageSetup(html) || STANDARD_A4;
  const page = { width: Math.round(widthMm * PX_PER_MM), height: Math.round(heightMm * PX_PER_MM) };
  const [width, setWidth] = useState(0);
  const measure = useCallback((node) => {
    if (!node || typeof ResizeObserver === "undefined") return undefined;
    const observer = new ResizeObserver(([entry]) => setWidth(entry.contentRect.width));
    observer.observe(node);
    return () => observer.disconnect();
  }, []);
  const scale = width ? Math.min(1, width / page.width) : 0.5;

  return (
    <Box sx={{ ...baseCardSx, height: "100%", minHeight: 0, display: "flex", flexDirection: "column", overflow: "hidden" }}>
      <Box sx={{ flexShrink: 0, borderBottom: 1, borderColor: "divider", bgcolor: "action.hover", px: 2, py: 1.5 }}>
        <Typography sx={{ fontSize: 12.25, fontWeight: 600, color: "text.primary" }}>Receipt Preview</Typography>
        <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>Sample bill ({widthMm} x {heightMm} mm)</Typography>
      </Box>
      <Box role="region" aria-label="Receipt preview contents" tabIndex={0} sx={{ flex: 1, minHeight: 0, overflow: "auto", bgcolor: "action.hover", p: "14px" }}>
        <Box ref={measure} sx={{ width: "100%" }}>
          <Box sx={{ ...NO_SCREEN_SCALE, width: page.width * scale, height: page.height * scale, mx: "auto", overflow: "hidden", boxShadow: 2, bgcolor: "#ffffff" }}>
            <Box
              component="iframe"
              title="A4 invoice preview"
              sandbox=""
              srcDoc={html.replace("</style>", `@media screen { body { padding: ${m.top}mm ${m.right}mm ${m.bottom}mm ${m.left}mm !important; } }</style>`)}
              sx={{ width: page.width, height: page.height, border: 0, transform: `scale(${scale})`, transformOrigin: "0 0" }}
            />
          </Box>
        </Box>
      </Box>
    </Box>
  );
};

const ReceiptPreview = ({ companyInfo, settings }) => {
  const billBarcode = getPosBillBarcodeValue("29");
  const widthCss = getSalesReceiptWidthCss(settings.receiptWidthInches);
  const [billCodeMarkup, setBillCodeMarkup] = useState("");

  useEffect(() => {
    let cancelled = false;
    const loadBillCodeMarkup = async () => {
      if (!settings.showBarcodeOnBill) {
        if (!cancelled) setBillCodeMarkup("");
        return;
      }
      try {
        const markup = await buildReceiptCodeMarkupAsync(billBarcode, settings, "bill");
        if (!cancelled) setBillCodeMarkup(markup);
      } catch {
        if (!cancelled) {
          setBillCodeMarkup(buildReceiptCodeMarkupSync(billBarcode, settings, "bill"));
        }
      }
    };
    void loadBillCodeMarkup();
    return () => {
      cancelled = true;
    };
  }, [billBarcode, settings]);

  const [paymentQrMarkup, setPaymentQrMarkup] = useState("");
  const sampleStoreName = companyInfo.storeName || "Vynerix";
  const sampleAddress = companyInfo.storeAddress || "";
  const samplePhone = companyInfo.storePhone || "";
  const sampleGst = companyInfo.storeGstNo || "";
  const lineDiscountEnabled = settings.discountDisplayMode === "column";
  const previewItems = sampleItems.map((item, index) => {
    const subtotal = item.qty * item.rate;
    const taxAmount = (subtotal * item.taxPerc) / 100;
    const discountAmount = lineDiscountEnabled ? [40, 35, 45][index] || 0 : 0;
    return {
      ...item,
      discountAmount,
      amount: subtotal + taxAmount - discountAmount,
      taxAmount,
      taxName: "GST",
      taxType: "GST",
    };
  });
  const discount = 120;
  const grossTotal = previewItems.reduce((sum, item) => sum + item.amount + Number(item.discountAmount || 0), 0);
  const total = lineDiscountEnabled ? previewItems.reduce((sum, item) => sum + item.amount, 0) : grossTotal;
  const taxRows = buildSalesReceiptTaxRows(previewItems);
  const generalFields = settings.generalFields || DEFAULT_SALES_RECEIPT_GENERAL_FIELDS;
  const sampleDate = new Date("2026-05-01T12:45:00");
  const paymentMethod = "Cash";
  const paidAmount = total - discount;
  const receivedAmount = total - discount;
  const balanceAmount = 0;
  const youSavedAmount = discount;
  const taxAmountTotal = taxRows.reduce((sum, row) => sum + Number(row.taxAmount || 0), 0);
  const generalContent = {
    logo: "LOGO",
    header: "RETAIL INVOICE",
    company: sampleStoreName,
    address: sampleAddress,
    gst: `GST No: ${sampleGst}`,
    salesNo: getPosBillBarcodeValue("29"),
    cashier: "Admin",
    counter: "Main Counter",
    paymentMethod,
    date: sampleDate.toLocaleDateString("en-IN"),
    time: sampleDate.toLocaleTimeString(),
    customer: "Walking customer",
    paid: formatMoney(paidAmount),
    receivedAmount: formatMoney(receivedAmount),
    balanceAmt: formatMoney(balanceAmount),
    youSaved: formatMoney(youSavedAmount),
    tax: `Tax: ${formatMoney(taxAmountTotal)}`,
  };
  const { topRows: topGeneralRows, groupedLines: groupedGeneralLines } = buildSalesReceiptGeneralLayout(
    settings,
    generalContent
  );
  const showDiscountColumn = shouldShowSalesReceiptDiscountColumn(settings, previewItems);
  const visibleProductColumns = getVisibleSalesReceiptProductColumns(settings, {
    includeDiscountColumn: showDiscountColumn,
  });
  const visibleTaxColumns = getVisibleSalesReceiptTaxColumns(settings);
  const previewProductCellValue = (item, key) => {
    if (key === "productName") return wrapSalesReceiptText(item.name);
    if (key === "qty") return item.qty;
    if (key === "mrp") return formatMoney(getSalesReceiptRateWithTax(item.rate, item.taxPerc));
    if (key === "rate") return formatMoney(item.rate);
    if (key === "discount") return formatMoney(item.discountAmount || 0);
    if (key === "amount") return formatMoney(showDiscountColumn ? item.amount : item.amount + Number(item.discountAmount || 0));
    if (key === "tax") return formatMoney(item.taxPerc);
    return "";
  };
  const previewTaxCellValue = (row, key) => {
    if (key === "taxName") return row.label;
    if (key === "percent") return formatMoney(row.taxPerc);
    if (key === "amount") return formatMoney(row.baseAmount);
    if (key === "total") return formatMoney(row.taxAmount);
    return "";
  };
  const previewTotals = [
    { key: "billAmount", label: "Bill Amount", value: formatMoney(showDiscountColumn ? total : grossTotal) },
    ...(settings.showDiscountOnReceipt && !showDiscountColumn
      ? [{ key: "discount", label: "Discount", value: formatMoney(discount) }]
      : []),
    { key: "netAmount", label: "Net Amount", value: formatMoney(showDiscountColumn ? total : grossTotal - discount), grand: true },
    ...(generalFields.tax?.visible ? [{ key: "tax", label: "Tax", value: formatMoney(taxAmountTotal) }] : []),
    ...(generalFields.paid?.visible ? [{ key: "paid", label: "Paid", value: formatMoney(paidAmount) }] : []),
    ...(generalFields.receivedAmount?.visible
      ? [{ key: "receivedAmount", label: "Received Amount", value: formatMoney(receivedAmount) }]
      : []),
    ...(generalFields.balanceAmt?.visible
      ? [{ key: "balanceAmt", label: "Balance Amount", value: formatMoney(balanceAmount) }]
      : []),
    ...(generalFields.youSaved?.visible
      ? [{ key: "youSaved", label: "You Saved", value: formatMoney(youSavedAmount) }]
      : []),
  ];

  const previewNetAmount = showDiscountColumn ? total : grossTotal - discount;
  useEffect(() => {
    let cancelled = false;
    const loadPaymentQrMarkup = async () => {
      try {
        // The same call the real receipt makes, so the preview shows exactly what prints --
        // including rendering nothing while the chosen mode's required field is still blank.
        const markup = await buildPaymentQrMarkup(settings, {
          billAmount: previewNetAmount,
          billNo: billBarcode,
          storeName: companyInfo.storeName || "",
        });
        if (!cancelled) setPaymentQrMarkup(markup);
      } catch {
        if (!cancelled) setPaymentQrMarkup("");
      }
    };
    void loadPaymentQrMarkup();
    return () => {
      cancelled = true;
    };
  }, [billBarcode, companyInfo.storeName, previewNetAmount, settings]);

  if (String(settings.receiptWidthInches || "").toUpperCase() === "A4") {
    const taxable = previewItems.map((item) => ({ ...item, baseAmount: item.amount - item.taxAmount }));
    const sum = (key) => taxable.reduce((value, item) => value + Number(item[key] || 0), 0);
    return (
      <A4InvoicePreview
        html={buildPosSaleReceiptHtml({
          storeName: sampleStoreName, storeAddress: sampleAddress, storePhone: samplePhone, storeGstNo: sampleGst, storeDetails: companyInfo,
          billNo: billBarcode, billBarcode, billCodeMarkup, paymentQrMarkup, dateTime: sampleDate,
          cashierName: "Admin", counterName: "Main Counter", customerName: "Walking customer", paymentMethod,
          items: taxable, billAmount: sum("baseAmount") + sum("discountAmount"), discountAmount: sum("discountAmount"),
          taxAmount: sum("taxAmount"), total: sum("amount"), paidAmount: sum("amount"), message: settings.thankYouMessage,
        }, settings)}
      />
    );
  }

  return (
    <Box sx={{ ...baseCardSx, height: "100%", minHeight: 0, display: "flex", flexDirection: "column", overflow: "hidden" }}>
      <Box sx={{ flexShrink: 0, borderBottom: 1, borderColor: "divider", bgcolor: "action.hover", px: 2, py: 1.5 }}>
        <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between", gap: 1.5 }}>
          <Box>
            <Typography sx={{ fontSize: 12.25, fontWeight: 600, color: "text.primary" }}>Receipt Preview</Typography>
            <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>
              Sample bill at {settings.receiptWidthInches || "default"} size
            </Typography>
          </Box>
          <Eye size={16} style={{ color: "#9ca3af" }} />
        </Stack>
      </Box>

      <Box role="region" aria-label="Receipt preview contents" tabIndex={0} sx={{ flex: 1, minHeight: 0, overflow: "auto", bgcolor: (theme) => (theme.palette.mode === "dark" ? alpha("#111827", 0.4) : "#eef2f7"), p: "14px" }}>
        <style>{buildReceiptFormatCss(settings.receiptFormat)}</style>
        {/* This element's own "receipt"/"space-y-1"/"line"/"title"/"totals-row"/"grand" classNames are
            NOT Tailwind -- they're selector hooks for buildReceiptFormatCss's injected <style> above
            (an unlayered stylesheet that always wins over any Tailwind utility on the same property,
            e.g. .receipt's own border-radius rule already made rounded-2xl fully inert). Kept verbatim;
            only the genuinely-functional Tailwind fragments (no property overlap with that CSS) were
            converted to sx below. */}
        <Box
          className="receipt"
          sx={{
            mx: "auto",
            maxWidth: "none",
            border: "1px solid #d1d5db",
            bgcolor: "#ffffff",
            p: "14px",
            boxShadow: "0 10px 15px -3px rgba(0,0,0,0.1), 0 4px 6px -4px rgba(0,0,0,0.1)",
            width: widthCss,
            fontFamily: getSalesReceiptFontCss(settings.receiptFontFamily),
          }}
        >
          <Box sx={{ "& > * + *": { mt: "3.5px" } }}>
            {topGeneralRows.map((row) => (
              <Box
                key={row.key}
                sx={{
                  fontSize: TYPE.small,
                  lineHeight: "14px",
                  color: "#4b5563",
                  textAlign:
                    generalFields[row.key]?.position === "left"
                      ? "left"
                      : generalFields[row.key]?.position === "right"
                        ? "right"
                        : "center",
                }}
              >
                {row.key === "logo" ? (
                  <Box
                    sx={{
                      display: "inline-flex",
                      height: 40,
                      minWidth: 84,
                      alignItems: "center",
                      justifyContent: "center",
                      borderRadius: "7px",
                      border: "1px dashed #d1d5db",
                      px: "14px",
                      fontSize: TYPE.small,
                      fontWeight: 600,
                      letterSpacing: "0.18em",
                      color: "#6b7280",
                    }}
                  >
                    {generalContent.logo}
                  </Box>
                ) : row.key === "company" ? (
                  <Box className="title" sx={{ fontSize: 14, fontWeight: 800, letterSpacing: "0.18em", color: "#111827" }}>
                    {generalContent.company}
                  </Box>
                ) : (
                  generalContent[row.key]
                )}
              </Box>
            ))}
            {!topGeneralRows.some((row) => row.key === "company") ? (
              <Box className="title" sx={{ textAlign: "center", fontSize: 14, fontWeight: 800, letterSpacing: "0.18em", color: "#111827" }}>
                {sampleStoreName}
              </Box>
            ) : null}
            {!topGeneralRows.some((row) => row.key === "address") ? (
              <Box sx={{ textAlign: "center", fontSize: TYPE.small, lineHeight: "14px", color: "#6b7280" }}>{sampleAddress}</Box>
            ) : null}
            {!topGeneralRows.some((row) => row.key === "gst") ? (
              <Box sx={{ textAlign: "center", fontSize: TYPE.small, lineHeight: "14px", color: "#6b7280" }}>GST No: {sampleGst}</Box>
            ) : null}
            <Box sx={{ textAlign: "center", fontSize: TYPE.small, lineHeight: "14px", color: "#6b7280" }}>Contact: {samplePhone}</Box>
          </Box>

          <Box className="line" />

          <Box sx={{ "& > * + *": { mt: "3.5px" }, fontSize: TYPE.small, color: "#374151" }}>
            {groupedGeneralLines.map((line) => (
              <PreviewMetaLine key={line.lineNumber} line={line} />
            ))}
          </Box>

          <Box className="line" />

          <Box sx={{ overflow: "hidden", borderRadius: "7px", border: "1px solid #e5e7eb" }}>
            {visibleProductColumns.length > 0 ? (
              <Box
                sx={{
                  display: "grid",
                  bgcolor: "#f9fafb",
                  fontSize: TYPE.small,
                  fontWeight: 700,
                  textTransform: "uppercase",
                  letterSpacing: "0.025em",
                  color: "#6b7280",
                  gridTemplateColumns: `repeat(${Math.max(visibleProductColumns.length, 1)}, minmax(0, 1fr))`,
                }}
              >
                {visibleProductColumns.map((column) => (
                  <Box key={column.key} sx={{ px: "7px", py: "7px", textAlign: column.key === "productName" ? "left" : "right" }}>
                    {column.label}
                  </Box>
                ))}
              </Box>
            ) : null}
            {previewItems.map((item) => (
              <Box
                key={item.name}
                sx={{
                  display: "grid",
                  borderTop: "1px solid #f3f4f6",
                  fontSize: TYPE.small,
                  color: "#374151",
                  gridTemplateColumns: `repeat(${Math.max(visibleProductColumns.length, 1)}, minmax(0, 1fr))`,
                }}
              >
                {visibleProductColumns.map((column) => (
                  <Box
                    key={`${item.name}-${column.key}`}
                    sx={{
                      px: "7px",
                      py: "7px",
                      textAlign: column.key === "productName" ? "left" : "right",
                      whiteSpace: column.key === "productName" ? "pre-line" : "normal",
                      lineHeight: column.key === "productName" ? "14px" : "normal",
                    }}
                  >
                    {previewProductCellValue(item, column.key)}
                  </Box>
                ))}
              </Box>
            ))}
          </Box>

          <Box sx={{ my: "10.5px", "& > * + *": { mt: "3.5px" }, fontSize: TYPE.small, color: "#374151" }}>
            {previewTotals.map((row) => (
              <Box
                key={row.key}
                className={`totals-row${row.grand ? " grand" : ""}`}
                sx={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: "10.5px" }}
              >
                <span>{row.label}</span>
                <Box component="span" sx={row.grand ? { fontSize: 12.25, fontWeight: 700, color: "#111827" } : undefined}>
                  {row.value}
                </Box>
              </Box>
            ))}
          </Box>

          {settings.showTaxTableOnReceipt && taxRows.length > 0 && visibleTaxColumns.length > 0 ? (
            <Box sx={{ mb: "10.5px", overflow: "hidden", borderRadius: "7px", border: "1px solid #e5e7eb" }}>
              <Box
                sx={{
                  display: "grid",
                  bgcolor: "#f9fafb",
                  fontSize: TYPE.small,
                  fontWeight: 700,
                  textTransform: "uppercase",
                  letterSpacing: "0.025em",
                  color: "#6b7280",
                  gridTemplateColumns: `repeat(${visibleTaxColumns.length}, minmax(0, 1fr))`,
                }}
              >
                {visibleTaxColumns.map((column) => (
                  <Box key={column.key} sx={{ px: "7px", py: "7px", textAlign: column.key === "taxName" ? "left" : "right" }}>
                    {column.label}
                  </Box>
                ))}
              </Box>
              {taxRows.map((row) => (
                <Box
                  key={`${row.label}-${row.taxPerc}`}
                  sx={{
                    display: "grid",
                    borderTop: "1px solid #f3f4f6",
                    fontSize: TYPE.small,
                    color: "#374151",
                    gridTemplateColumns: `repeat(${visibleTaxColumns.length}, minmax(0, 1fr))`,
                  }}
                >
                  {visibleTaxColumns.map((column) => (
                    <Box
                      key={`${row.label}-${row.taxPerc}-${column.key}`}
                      sx={{
                        px: "7px",
                        py: "7px",
                        textAlign: column.key === "taxName" ? "left" : "right",
                        overflow: column.key === "taxName" ? "hidden" : "visible",
                        textOverflow: column.key === "taxName" ? "ellipsis" : "clip",
                        whiteSpace: column.key === "taxName" ? "nowrap" : "normal",
                      }}
                    >
                      {previewTaxCellValue(row, column.key)}
                    </Box>
                  ))}
                </Box>
              ))}
            </Box>
          ) : null}

          {billCodeMarkup ? (
            <>
              <Box className="line" />
              <Box
                sx={{
                  display: "flex",
                  flexDirection: "column",
                  alignItems: "center",
                  justifyContent: "center",
                  overflow: "hidden",
                  "& img": { height: 84, width: 84, maxWidth: "100%", objectFit: "contain" },
                  "& svg": { height: "auto", width: "100%", maxWidth: "100%" },
                }}
                dangerouslySetInnerHTML={{ __html: billCodeMarkup }}
              />
            </>
          ) : null}

          {paymentQrMarkup ? (
            <>
              <Box className="line" />
              <Box
                role="region" aria-label="Payment QR preview"
                sx={{
                  display: "flex",
                  flexDirection: "column",
                  alignItems: "center",
                  justifyContent: "center",
                  overflow: "hidden",
                  "& img": { maxWidth: "100%", objectFit: "contain" },
                  "& svg": { height: "auto", width: "100%", maxWidth: "100%" },
                }}
                dangerouslySetInnerHTML={{ __html: paymentQrMarkup }}
              />
            </>
          ) : null}

          <Box sx={{ mt: "14px", whiteSpace: "pre-line", textAlign: "center", fontSize: TYPE.small, fontWeight: 500, lineHeight: "17.5px", color: "#374151" }}>
            {settings.thankYouMessage}
          </Box>
        </Box>
      </Box>
    </Box>
  );
};

export default function SalesSettingsEditor({ section = "sales", onDirtyChange }) {
  const receiptOnly = section === "receipt";
  const authUser = useSelector((state) => state.auth.user);
  const companyId = sessionStorage.getItem("activeStoreId") || authUser?.company_id || "default";
  const [settings, setSettings] = useState(DEFAULT_SALES_RECEIPT_CUSTOMIZATION);
  const [savedSettings, setSavedSettings] = useState(DEFAULT_SALES_RECEIPT_CUSTOMIZATION);
  const [loadedCompanyId, setLoadedCompanyId] = useState(null);
  const [saving, setSaving] = useState(false);
  const [previewOpen, setPreviewOpen] = useState(false);
  const [receiptTab, setReceiptTab] = useState("template");
  const [companyInfo, setCompanyInfo] = useState({
    storeName: "",
    storeAddress: "",
    storePhone: "",
    storeGstNo: "",
  });

  useEffect(() => {
    let cancelled = false;
    const cid = companyId === "default" ? null : companyId;
    const storageKey = cid || companyId;

    const loadSettings = async () => {
      const local = loadSalesReceiptCustomization(storageKey);
      if (!cancelled) {
        setSettings(local);
        setSavedSettings(local);
      }
      if (!cid) return;

      const synced = await fetchSalesReceiptCustomization(api, cid);
      if (!cancelled) {
        setSettings(synced);
        setSavedSettings(synced);
        setLoadedCompanyId(storageKey);
      }
    };

    loadSettings();
    return () => {
      cancelled = true;
    };
  }, [companyId]);

  useEffect(() => {
    if (!receiptOnly) return;
    let active = true;
    fetchReceiptCompanyInfo(companyId).then(info => { if (active) setCompanyInfo(info); });
    return () => { active = false; };
  }, [companyId, receiptOnly]);
  const hasUnsavedChanges = useMemo(
    () => JSON.stringify(settings) !== JSON.stringify(savedSettings),
    [savedSettings, settings]
  );
  useEffect(() => { onDirtyChange?.(hasUnsavedChanges); }, [hasUnsavedChanges, onDirtyChange]);
  const generalFieldRows = useMemo(
    () =>
      SALES_RECEIPT_GENERAL_FIELD_DEFINITIONS.map((definition) => ({
        ...definition,
        ...(settings.generalFields?.[definition.key] || {}),
      })),
    [settings.generalFields]
  );
  const taxFieldRows = useMemo(
    () =>
      SALES_RECEIPT_TAX_FIELD_DEFINITIONS
        .filter((definition) => definition.key !== "title")
        .map((definition) => ({
          ...definition,
          ...(settings.taxFields?.[definition.key] || {}),
        })),
    [settings.taxFields]
  );
  const productFieldRows = useMemo(
    () =>
      SALES_RECEIPT_PRODUCT_FIELD_DEFINITIONS
        .filter((definition) => definition.key !== "title")
        .map((definition) => ({
          ...definition,
          ...(settings.productFields?.[definition.key] || {}),
        })),
    [settings.productFields]
  );

  const handlePaymentQrImageChange = async (event) => {
    const file = event.target.files?.[0];
    // Clear the input either way, so re-picking the same file after a failure still fires onChange.
    event.target.value = "";
    if (!file) return;
    try {
      const dataUrl = await readPaymentQrImageFile(file);
      updateSetting({ paymentQrImageUrl: dataUrl });
    } catch (err) {
      toast.error(err?.message || "Could not read that image.");
    }
  };

  const handlePaymentQrSizeStep = (delta) => {
    const current = Number(settings.paymentQrSize) || PAYMENT_QR_SIZE_MIN;
    const next = current + delta;
    if (next > PAYMENT_QR_SIZE_MAX) {
      toast.info(`Maximum recommended QR size is ${PAYMENT_QR_SIZE_MAX}px. Larger may not fit on narrower receipt paper.`);
      return;
    }
    if (next < PAYMENT_QR_SIZE_MIN) {
      toast.info(`Minimum recommended QR size is ${PAYMENT_QR_SIZE_MIN}px. Smaller QR codes may not scan reliably on thermal printers.`);
      return;
    }
    updateSetting({ paymentQrSize: next });
  };

  const updateSetting = (patch) => {
    setSettings((prev) => {
      const nextPatch = { ...patch };
      const nextSaleSaveAs = nextPatch.saleSaveAs ?? prev.saleSaveAs;

      if (nextSaleSaveAs === "unsettled") {
        nextPatch.posPaymentDialogVisible = false;
      } else if (
        Object.prototype.hasOwnProperty.call(nextPatch, "posPaymentDialogVisible")
        && Boolean(nextPatch.posPaymentDialogVisible)
        && prev.saleSaveAs === "unsettled"
      ) {
        nextPatch.saleSaveAs = "paid_settled";
      }

      return normalizeSalesReceiptCustomization({ ...prev, ...nextPatch });
    });
  };
  const updateGeneralField = (key, patch) => {
    setSettings((prev) =>
      normalizeSalesReceiptCustomization({
        ...prev,
        generalFields: {
          ...prev.generalFields,
          [key]: {
            ...prev.generalFields?.[key],
            ...patch,
          },
        },
      })
    );
  };
  const updateTaxField = (key, patch) => {
    setSettings((prev) =>
      normalizeSalesReceiptCustomization({
        ...prev,
        taxFields: {
          ...prev.taxFields,
          [key]: {
            ...prev.taxFields?.[key],
            ...patch,
          },
        },
      })
    );
  };
  const updateProductField = (key, patch) => {
    setSettings((prev) =>
      normalizeSalesReceiptCustomization({
        ...prev,
        productFields: {
          ...prev.productFields,
          [key]: {
            ...prev.productFields?.[key],
            ...patch,
          },
        },
      })
    );
  };

  const handleSave = async () => {
    if (saving || loadedCompanyId !== companyId) return;
    setSaving(true);
    let next = normalizeSalesReceiptCustomization(settings);
    try {
      if (companyId !== "default") {
        const response = await api.put("/sales-customization", {
          companyId,
          settingsSection: section,
          ...salesSettingsSectionPatch(next, section),
        });
        if (response.data?.data) next = normalizeSalesReceiptCustomization(response.data.data);
      } else {
        toast.error("Select a store before saving settings.");
        setSaving(false);
        return;
      }
    } catch (err) {
      toast.error(err?.response?.data?.message || "Failed to save sales customisation on server");
      setSaving(false);
      return;
    }
    saveSalesReceiptCustomization(companyId, next);
    setSettings(next);
    setSavedSettings(next);
    setSaving(false);
    toast.success(receiptOnly ? "Thermal receipt format saved" : "Sales customisation saved");
  };

  const handleReset = () => {
    setSettings(previous => normalizeSalesReceiptCustomization({
      ...previous, ...salesSettingsSectionPatch(DEFAULT_SALES_RECEIPT_CUSTOMIZATION, section),
    }));
  };

  return (
    <Box sx={{ height: "100%", minHeight: 0, overflow: "hidden", bgcolor: "background.default", px: 2, py: 2, color: "text.primary" }}>
      <Box sx={{ display: "grid", height: "100%", minHeight: 0, gridTemplateRows: "minmax(0,1fr)", gap: 2, gridTemplateColumns: { xs: "minmax(0,1fr)", lg: receiptOnly ? "minmax(0,1fr) minmax(300px,420px)" : "minmax(0,1fr)" } }}>
        {/* Children must not shrink: this is a scrolling flex column, and the receipt field tables use
            overflow:hidden (for their rounded corners), which drops their automatic min-height to 0 --
            so flexbox squeezed them to a 2px border line instead of letting the column scroll. */}
        <Stack spacing={2} role="region" aria-label={receiptOnly ? "Thermal receipt settings" : "Sales settings"} tabIndex={0} sx={{ minHeight: 0, minWidth: 0, overflowY: "auto", pr: 0.5, "& > *": { flexShrink: 0 } }}>
          {/* Sticky so the header - title, description, and Save/Reset - stays reachable while
              scrolling through the settings below, instead of scrolling away with them. */}
          <Box sx={{ ...baseCardSx, position: "sticky", top: 0, zIndex: 20, px: 2.5, py: 2.5 }}>
            <Stack direction="row" sx={{ flexWrap: "wrap", alignItems: "flex-start", justifyContent: "space-between", gap: 2 }}>
              <Box>
                <Box sx={{ display: "flex", alignItems: "center" }}>
                  <Typography sx={{ fontSize: 17.5, fontWeight: 600, color: "text.primary" }}>{receiptOnly ? "Thermal Receipts" : "Sales Customisation"}</Typography>
                  <InfoHint label={receiptOnly ? "About Thermal Receipts" : "About Sales Customisation"}>{receiptOnly ? "Store receipt size, layout, fonts, print mode and payment QR settings used by POS printing." : "Manage sales numbering, settlement numbering, default sale status and checkout behaviour."}</InfoHint>
                </Box>
              </Box>
              <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1 }}>
                {receiptOnly && <Button type="button" onClick={() => setPreviewOpen(true)} startIcon={<Eye size={16} />} variant="outlined">Preview Receipt</Button>}
                <Button
                  type="button"
                  onClick={handleReset}
                  startIcon={<RotateCcw size={16} />}
                  sx={{ borderRadius: "7px", border: "1px solid", borderColor: "divider", bgcolor: "background.paper", px: 1.5, py: 1, fontSize: 12.25, fontWeight: 500, color: "text.secondary", textTransform: "none", "&:hover": { borderColor: "text.disabled" } }}
                >
                  Reset Draft
                </Button>
                <Button
                  type="button"
                  onClick={handleSave}
                  disabled={saving || loadedCompanyId !== companyId}
                  variant="contained"
                  startIcon={<Save size={16} />}
                  sx={{ borderRadius: "7px", px: 1.5, py: 1, fontSize: 12.25, fontWeight: 500, textTransform: "none" }}
                >
                  Save
                </Button>
              </Stack>
            </Stack>
            {receiptOnly && <Tabs value={receiptTab} onChange={(_event, value) => setReceiptTab(value)} variant="scrollable" scrollButtons="auto" aria-label="Thermal receipt customization" sx={{ mt: 2, minHeight: 40 }}>
              <Tab value="template" id="thermal-tab-template" aria-controls="thermal-panel-template" label="Receipt Template" sx={{ textTransform: "none", minHeight: 40 }} />
              <Tab value="customise" id="thermal-tab-customise" aria-controls="thermal-panel-customise" label="Customize Format" sx={{ textTransform: "none", minHeight: 40 }} />
              <Tab value="header" id="thermal-tab-header" aria-controls="thermal-panel-header" label="Header Settings" sx={{ textTransform: "none", minHeight: 40 }} />
              <Tab value="table" id="thermal-tab-table" aria-controls="thermal-panel-table" label="Table Settings" sx={{ textTransform: "none", minHeight: 40 }} />
              <Tab value="footer" id="thermal-tab-footer" aria-controls="thermal-panel-footer" label="Footer Settings" sx={{ textTransform: "none", minHeight: 40 }} />
            </Tabs>}
          </Box>

          {!receiptOnly ? <>
          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" sx={fieldLabelSx}>Sales number reset</Typography>
              <InfoHint label="About Sales number reset">Applies only to new sales. Numbers already saved stay unchanged if you switch between daily, weekly, monthly, or yearly.</InfoHint>
            </Box>
            <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1.5 }}>
              {BILL_NUMBER_RESET_OPTIONS.map((option) => (
                <Stack
                  component="label"
                  key={option.value}
                  direction="row"
                  spacing={1}
                  sx={radioPillSx(settings.billNumberReset === option.value)}
                >
                  <Box
                    component="input"
                    type="radio"
                    name="bill-number-reset"
                    value={option.value}
                    checked={settings.billNumberReset === option.value}
                    onChange={() => updateSetting({ billNumberReset: option.value })}
                    sx={{ height: 16, width: 16 }}
                  />
                  <Box component="span">{option.label}</Box>
                </Stack>
              ))}
            </Stack>
            <Box sx={{ mt: 2 }}>
              <Box sx={{ display: "flex", alignItems: "center" }}>
                <Typography component="label" htmlFor="sales-number-override" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Custom next sales number (optional)</Typography>
                <InfoHint label="About Custom next sales number">Set the next new sale to start from this number (e.g. continuing from another system). Leave blank for normal numbering.</InfoHint>
              </Box>
              <TextField
                id="sales-number-override"
                type="number"
                slotProps={{ htmlInput: { min: 1, step: 1 } }}
                value={settings.billNumberOverride || ""}
                onChange={(event) => updateSetting({ billNumberOverride: event.target.value })}
                placeholder="e.g. 5001"
                size="small"
                sx={[muiFieldSx, { width: "100%", maxWidth: 320 }]}
              />
            </Box>
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" sx={fieldLabelSx}>Settlement number reset</Typography>
              <InfoHint label="About Settlement number reset">Applies only to new settlements. Numbers already saved stay unchanged if you switch between daily, weekly, monthly, or yearly.</InfoHint>
            </Box>
            <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1.5 }}>
              {SETTLEMENT_NUMBER_RESET_OPTIONS.map((option) => (
                <Stack
                  component="label"
                  key={option.value}
                  direction="row"
                  spacing={1}
                  sx={radioPillSx(settings.settlementNumberReset === option.value)}
                >
                  <Box
                    component="input"
                    type="radio"
                    name="settlement-number-reset"
                    value={option.value}
                    checked={settings.settlementNumberReset === option.value}
                    onChange={() => updateSetting({ settlementNumberReset: option.value })}
                    sx={{ height: 16, width: 16 }}
                  />
                  <Box component="span">{option.label}</Box>
                </Stack>
              ))}
            </Stack>
            <Box sx={{ mt: 2 }}>
              <Box sx={{ display: "flex", alignItems: "center" }}>
                <Typography component="label" htmlFor="settlement-number-override" sx={{ mb: 0.5, display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary" }}>Custom next settlement number (optional)</Typography>
                <InfoHint label="About Custom next settlement number">Set the next new settlement to start from this sequence number within the current period. Leave blank for normal numbering.</InfoHint>
              </Box>
              <TextField
                id="settlement-number-override"
                type="number"
                slotProps={{ htmlInput: { min: 1, step: 1 } }}
                value={settings.settlementNumberOverride || ""}
                onChange={(event) => updateSetting({ settlementNumberOverride: event.target.value })}
                placeholder="e.g. 101"
                size="small"
                sx={[muiFieldSx, { width: "100%", maxWidth: 320 }]}
              />
            </Box>
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" sx={fieldLabelSx}>Sale save as</Typography>
              <InfoHint label="About Sale save as">Default bill status for new sales from POS Sale, POS Old, and Touch Sale. Unsettled bills stay open until you settle them on the Settlement screen.</InfoHint>
            </Box>
            <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1.5 }}>
              {SALE_SAVE_AS_OPTIONS.map((option) => (
                <Stack
                  component="label"
                  key={option.value}
                  direction="row"
                  spacing={1}
                  sx={radioPillSx(settings.saleSaveAs === option.value)}
                >
                  <Box
                    component="input"
                    type="radio"
                    name="sale-save-as"
                    value={option.value}
                    checked={settings.saleSaveAs === option.value}
                    onChange={() => updateSetting({ saleSaveAs: option.value })}
                    sx={{ height: 16, width: 16 }}
                  />
                  <Box component="span">{option.label}</Box>
                </Stack>
              ))}
            </Stack>
          </Box>

          <ReceiptVisibilityTable
            title="POS checkout"
            rows={[
              {
                key: "paymentDialog",
                label: "Payment dialogue: POS Sales",
                visible: settings.posPaymentDialogVisible !== false,
              },
              ...PAYMENT_DIALOG_PAGES.map((page) => ({
                key: `paymentDialog:${page}`,
                label: `Payment dialogue: ${{ pos_old: "POS Old", touch_sales: "Touch Sales", dealer_invoice: "Dealer Invoice" }[page]}`,
                visible: (settings.paymentDialogPages || []).includes(page),
              })),
              {
                key: "salespersonScan",
                label: "Scan salesperson for every item (employee sticker, for incentives)",
                visible: settings.posSalespersonScan === true,
              },
            ]}
            onToggleVisible={(key, visible) => {
              if (key === "paymentDialog") {
                updateSetting({ posPaymentDialogVisible: visible });
              }
              if (key.startsWith("paymentDialog:")) {
                const page = key.slice("paymentDialog:".length);
                const pages = new Set(settings.paymentDialogPages || []);
                if (visible) pages.add(page); else pages.delete(page);
                updateSetting({ paymentDialogPages: PAYMENT_DIALOG_PAGES.filter((p) => pages.has(p)) });
              }
              if (key === "salespersonScan") {
                updateSetting({ posSalespersonScan: visible });
              }
            }}
          />

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" htmlFor="cash-opening-check" sx={fieldLabelSx}>Cash Opening before billing</Typography>
              <InfoHint label="About Cash Opening before billing">What POS does when a bill is made on a counter whose cash has not been opened for the day (Sales &gt; Cash Opening). A counter is always needed to bill.</InfoHint>
            </Box>
            <TextField id="cash-opening-check" select size="small" value={settings.cashOpeningCheck || "warn"} sx={{ minWidth: 320 }}
              onChange={(e) => updateSetting({ cashOpeningCheck: e.target.value })}>
              {CASH_OPENING_CHECKS.map((option) => <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>)}
            </TextField>
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" htmlFor="gift-credit-redeem" sx={fieldLabelSx}>Redeem gift voucher, credit note or coupon</Typography>
              <InfoHint label="About Redeem gift voucher, credit note or coupon">Shows a Number box with a Check button on the payment screen of POS Sales, POS Old and Touch Sales. The cashier types or scans the number, and the amount is taken off the bill. When this is off the box is hidden, so no voucher, credit note or coupon can be used on a bill. Vouchers, credit notes and coupons already issued are not affected.</InfoHint>
            </Box>
            <FormControlLabel
              control={<Switch id="gift-credit-redeem" checked={settings.giftCreditRedeemVisible === true} onChange={(e) => updateSetting({ giftCreditRedeemVisible: e.target.checked })} />}
              label="Show the redeem box on the payment screen" />
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" htmlFor="credit-note-expiry-days" sx={fieldLabelSx}>Credit note validity</Typography>
              <InfoHint label="About Credit note validity">A return can be refunded as a credit note: a numbered note with a balance that bills use as a payment, in parts. This is how long a new credit note can be used.</InfoHint>
            </Box>
            <TextField id="credit-note-expiry-days" select size="small" value={settings.creditNoteExpiryDays ?? 90} sx={{ minWidth: 320 }}
              onChange={(e) => updateSetting({ creditNoteExpiryDays: Number(e.target.value) })}>
              {[...CREDIT_NOTE_EXPIRY_CHOICES, ...(CREDIT_NOTE_EXPIRY_CHOICES.some((c) => c.value === Number(settings.creditNoteExpiryDays ?? 90)) ? [] : [{ value: Number(settings.creditNoteExpiryDays), label: `${settings.creditNoteExpiryDays} days` }])]
                .map((option) => <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>)}
            </TextField>
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" htmlFor="voucher-expiry-days" sx={fieldLabelSx}>Gift voucher validity</Typography>
              <InfoHint label="About Gift voucher validity">A gift voucher is sold at the counter and used later as a payment on a bill, in parts. This is how long a new gift voucher can be used. The person selling it can choose a different number of days for one voucher.</InfoHint>
            </Box>
            <TextField id="voucher-expiry-days" select size="small" value={settings.voucherExpiryDays ?? 365} sx={{ minWidth: 320 }}
              onChange={(e) => updateSetting({ voucherExpiryDays: Number(e.target.value) })}>
              {[...VOUCHER_EXPIRY_CHOICES, ...(VOUCHER_EXPIRY_CHOICES.some((c) => c.value === Number(settings.voucherExpiryDays ?? 365)) ? [] : [{ value: Number(settings.voucherExpiryDays), label: `${settings.voucherExpiryDays} days` }])]
                .map((option) => <MenuItem key={option.value} value={option.value}>{option.label}</MenuItem>)}
            </TextField>
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <CouponRuleEditor value={settings.couponRule} onChange={(couponRule) => updateSetting({ couponRule })} fieldLabelSx={fieldLabelSx}
              helpSx={{ fontSize: TYPE.small, color: "text.secondary", mb: 1.5 }} />
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" htmlFor="billing-date-after-closing" sx={fieldLabelSx}>Billing date after cash closing</Typography>
              <InfoHint label="About Billing date after cash closing">Bills made after a counter's Cash Closing can go on the next day, so the closed day's sales and cash stay as counted. They are counted in the counter's next cash session; the bill keeps its real time too.</InfoHint>
            </Box>
            <TextField id="billing-date-after-closing" select size="small" value={settings.billingDateAfterClosing || "off"} sx={{ minWidth: 320 }}
              onChange={(e) => updateSetting({ billingDateAfterClosing: e.target.value })}>
              <MenuItem value="off">Off: always today</MenuItem>
              <MenuItem value="auto">Automatic: next day once the counter is closed</MenuItem>
              <MenuItem value="manual">Manual: pick the date on POS (today up to 7 days ahead)</MenuItem>
            </TextField>
            {settings.billingDateAfterClosing === "manual" ? (
              <BillingDateChangers value={settings.billingDateChangers} editable={isTenantAdmin(authUser)}
                onChange={(billingDateChangers) => updateSetting({ billingDateChangers })} />
            ) : null}
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" htmlFor="delivery-verify-all" sx={fieldLabelSx}>Delivery: "Verify all" in one click</Typography>
              <InfoHint label={'About Delivery: "Verify all" in one click'}>On Sales &gt; Delivery, marks every item of the bill as checked without scanning each one. The delivery register shows which bills were verified by click.</InfoHint>
            </Box>
            <TextField id="delivery-verify-all" select size="small" value={settings.deliveryVerifyAll || "everyone"} sx={{ minWidth: 260 }}
              onChange={(e) => updateSetting({ deliveryVerifyAll: e.target.value })}>
              <MenuItem value="everyone">Everyone</MenuItem>
              <MenuItem value="supervisor">Supervisors and above</MenuItem>
              <MenuItem value="off">Off (scan every item)</MenuItem>
            </TextField>
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" htmlFor="reprint-reason-after" sx={fieldLabelSx}>Bill reprint</Typography>
              <InfoHint label="About Bill reprint">Sales &gt; Bill Reprint prints any bill again with a small &quot;DUPLICATE&quot; mark and logs who reprinted it. Cashiers reprint today&apos;s bills; an earlier day&apos;s bill needs a supervisor&apos;s approval.</InfoHint>
            </Box>
            <Stack direction={{ xs: "column", sm: "row" }} spacing={2} sx={{ alignItems: { sm: "center" } }}>
              <TextField id="reprint-reason-after" select size="small" value={settings.reprintReasonAfter ?? 1} sx={{ minWidth: 260 }}
                onChange={(e) => updateSetting({ reprintReasonAfter: Number(e.target.value) })}>
                <MenuItem value={0}>Never ask for a reason</MenuItem>
                <MenuItem value={1}>Ask for a reason from the 2nd reprint</MenuItem>
                <MenuItem value={2}>Ask for a reason from the 3rd reprint</MenuItem>
                <MenuItem value={3}>Ask for a reason from the 4th reprint</MenuItem>
              </TextField>
              <FormControlLabel control={<Switch checked={Boolean(settings.reprintCopyLabels)} onChange={(e) => updateSetting({ reprintCopyLabels: e.target.checked })} />}
                label="Offer copy labels (Original for recipient, Duplicate for transporter, ...)" />
            </Stack>
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}><Typography sx={{ mb: 1 }}>Receipt sizes, layout, fonts, barcode and payment QR settings are managed in Print Formats.</Typography><Button href="/sales/receipt-formats?section=thermal" variant="outlined">Edit Receipt Format</Button></Box>
          </> : null}
          {receiptOnly ? <>
          <Stack role="tabpanel" id="thermal-panel-template" aria-labelledby="thermal-tab-template" hidden={receiptTab !== "template"} spacing={2} sx={{ display: receiptTab === "template" ? "flex" : "none", "& > *": { flexShrink: 0 } }}>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Typography component="label" sx={fieldLabelSx}>Receipt Size</Typography>
            <Box sx={{ display: "grid", gap: 1.5, gridTemplateColumns: { sm: "1fr 1fr", xl: "repeat(5, 1fr)" } }}>
              {SALES_RECEIPT_SIZE_OPTIONS.map((option) => (
                <SizeOption
                  key={option.value}
                  option={option}
                  selected={settings.receiptWidthInches === option.value}
                  onSelect={(value) => updateSetting({ receiptWidthInches: value })}
                />
              ))}
            </Box>
            <Typography sx={{ mt: 1.5, borderRadius: "10.5px", border: "1px dashed", borderColor: "divider", bgcolor: "action.hover", px: 2, py: 1.5, fontSize: TYPE.small, lineHeight: 1.4, color: "text.secondary" }}>
              {settings.receiptWidthInches === "A4"
                ? `Bills print as a full-page tax invoice, in ${settings.documentDesign ? "the design saved in Document Invoices" : "the standard A4 layout. To change it, save a design in Document Invoices"}. Receipt / Invoice Format and the column choices apply to the inch sizes only. To print without the print dialog, set your A4 printer's function to A4 size in Settings > Printing Configuration.`
                : "Leave all sizes unselected to keep the current default receipt size."}
            </Typography>
          </Box>

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" sx={fieldLabelSx}>Receipt / Invoice Format</Typography>
              <InfoHint label="About Receipt / Invoice Format">Choose the overall look of the printed receipt: border and divider style, spacing, and how the header and total are emphasised. Applies to the preview on the right and every POS print.</InfoHint>
            </Box>
            <Box sx={{ display: "grid", gap: 1.5, gridTemplateColumns: { sm: "1fr 1fr", xl: "repeat(5, 1fr)" } }}>
              {RECEIPT_FORMAT_OPTIONS.map((option) => (
                <Stack
                  component="label"
                  key={option.value}
                  spacing={0.5}
                  sx={{ cursor: "pointer", borderRadius: "7px", border: "1px solid", borderColor: settings.receiptFormat === option.value ? "primary.main" : "divider", bgcolor: settings.receiptFormat === option.value ? (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.16 : 0.08) : "background.paper", color: settings.receiptFormat === option.value ? "primary.main" : "text.secondary", px: 2, py: 1.5, fontSize: TYPE.small }}
                >
                  <Stack direction="row" spacing={1} sx={{ alignItems: "center", fontWeight: 500 }}>
                    <Box
                      component="input"
                      type="radio"
                      name="receipt-format"
                      value={option.value}
                      checked={settings.receiptFormat === option.value}
                      onChange={() => updateSetting({ receiptFormat: option.value })}
                      sx={{ height: 16, width: 16 }}
                    />
                    {option.label}
                  </Stack>
                  <Box component="span" sx={{ fontSize: TYPE.small, lineHeight: 1.4, color: "text.secondary" }}>{option.description}</Box>
                </Stack>
              ))}
            </Box>
          </Box>


          </Stack>
          <Stack role="tabpanel" id="thermal-panel-customise" aria-labelledby="thermal-tab-customise" hidden={receiptTab !== "customise"} spacing={2} sx={{ display: receiptTab === "customise" ? "flex" : "none", "& > *": { flexShrink: 0 } }}>
          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" sx={fieldLabelSx}>Printing Mode (Direct / Silent vs Browser Default)</Typography>
              <InfoHint label="About Printing Mode (Direct / Silent vs Browser Default)">Choose whether sales receipts, return slips, and settlement summaries print directly to your thermal printer in the background (no popup) or open the browser print preview dialog.</InfoHint>
            </Box>
            <Box sx={{ display: "grid", gap: 1.5, gridTemplateColumns: { sm: "1fr 1fr" } }}>
              {PRINT_MODE_OPTIONS.map((option) => (
                <Stack
                  component="label"
                  key={option.value}
                  spacing={0}
                  sx={{
                    cursor: "pointer",
                    justifyContent: "space-between",
                    borderRadius: "10.5px",
                    border: "1px solid",
                    borderColor: settings.printMode === option.value ? "primary.main" : "divider",
                    bgcolor: settings.printMode === option.value ? (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.16 : 0.08) : "background.paper",
                    boxShadow: settings.printMode === option.value ? 1 : 0,
                    p: 2,
                    "&:hover": { borderColor: settings.printMode === option.value ? "primary.main" : "text.disabled" },
                  }}
                >
                  <Stack direction="row" spacing={1.5} sx={{ alignItems: "center" }}>
                    <Box
                      component="input"
                      type="radio"
                      name="sales-print-mode"
                      value={option.value}
                      checked={settings.printMode === option.value}
                      onChange={() => updateSetting({ printMode: option.value })}
                      sx={{ height: 16, width: 16, accentColor: "primary.main" }}
                    />
                    <Typography sx={{ fontSize: 12.25, fontWeight: 600, color: "text.primary" }}>
                      {option.label}
                    </Typography>
                  </Stack>
                  <Typography sx={{ mt: 1, fontSize: TYPE.small, lineHeight: 1.4, color: "text.secondary" }}>
                    {option.description}
                  </Typography>
                </Stack>
              ))}
            </Box>
          </Box>

          <PosReceiptCopiesTable
            copies={settings.posReceiptPrintCopies ?? 1}
            onChangeCopies={(n) => updateSetting({ posReceiptPrintCopies: n })}
          />

          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" sx={fieldLabelSx}>Receipt Font</Typography>
              <InfoHint label="About Receipt Font">Applies to the printed receipt (and thermal printers) as well as the preview on the right. The monospace options keep amount columns aligned on narrow thermal paper.</InfoHint>
            </Box>
            <Stack direction="row" sx={{ flexWrap: "wrap", gap: 2 }}>
              {RECEIPT_FONT_OPTIONS.map((option) => (
                <Stack
                  component="label"
                  key={option.value}
                  direction="row"
                  spacing={1}
                  sx={{ ...radioPillSx(settings.receiptFontFamily === option.value), fontFamily: option.cssStack }}
                >
                  <Box
                    component="input"
                    type="radio"
                    name="receipt-font-family"
                    value={option.value}
                    checked={settings.receiptFontFamily === option.value}
                    onChange={() => updateSetting({ receiptFontFamily: option.value })}
                    sx={{ height: 16, width: 16 }}
                  />
                  <Box component="span">{option.label}</Box>
                </Stack>
              ))}
            </Stack>
          </Box>


          </Stack>
          <Stack role="tabpanel" id="thermal-panel-header" aria-labelledby="thermal-tab-header" hidden={receiptTab !== "header"} spacing={2} sx={{ display: receiptTab === "header" ? "flex" : "none", "& > *": { flexShrink: 0 } }}>
          <ReceiptFieldTable
            title="Header and Bill Details"
            rows={generalFieldRows.filter((row) => !footerFieldKeys.has(row.key))}
            onToggleVisible={(key, visible) => updateGeneralField(key, { visible })}
            onPositionChange={(key, position) => updateGeneralField(key, { position })}
            onLineChange={(key, line) => updateGeneralField(key, { line })}
          />


          </Stack>
          <Stack role="tabpanel" id="thermal-panel-table" aria-labelledby="thermal-tab-table" hidden={receiptTab !== "table"} spacing={2} sx={{ display: receiptTab === "table" ? "flex" : "none", "& > *": { flexShrink: 0 } }}>
          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Typography component="label" sx={fieldLabelSx}>Receipt Barcode</Typography>
            <Stack spacing={1.5}>
              <ToggleCard
                label="Show barcode on bill"
                hint="Print a scannable barcode at the bottom of the POS bill using the formatted bill number, for example SB/29."
                checked={settings.showBarcodeOnBill}
                onChange={(checked) => updateSetting({ showBarcodeOnBill: checked })}
              />
              <ToggleCard
                label="Show barcode on return slip"
                hint="Store a separate preference for return-slip barcode printing inside the sales module."
                checked={settings.showBarcodeOnReturnSlip}
                onChange={(checked) => updateSetting({ showBarcodeOnReturnSlip: checked })}
              />
              <Box sx={{ pt: 0.5 }}>
                <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
                  <Typography sx={fieldLabelSx}>Show barcode or QR code</Typography>
                  <InfoHint label="About Show barcode or QR code">Applies to sale and return slips when the barcode options above are enabled.</InfoHint>
                </Box>
                <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1.5 }}>
                  {RECEIPT_CODE_TYPE_OPTIONS.map((option) => (
                    <Stack
                      component="label"
                      key={option.value}
                      direction="row"
                      spacing={1}
                      sx={radioPillSx(settings.receiptCodeType === option.value)}
                    >
                      <Box
                        component="input"
                        type="radio"
                        name="receipt-code-type"
                        value={option.value}
                        checked={settings.receiptCodeType === option.value}
                        onChange={() => updateSetting({ receiptCodeType: option.value })}
                        sx={{ height: 16, width: 16 }}
                      />
                      <Box component="span">{option.label}</Box>
                    </Stack>
                  ))}
                </Stack>
              </Box>
              <ToggleCard
                label="Show discount on receipt"
                hint="Show the discount row in the printed POS receipt totals section."
                checked={settings.showDiscountOnReceipt}
                onChange={(checked) => updateSetting({ showDiscountOnReceipt: checked })}
              />
              <ToggleCard
                label="Show GST table on receipt"
                hint="Print a grouped tax summary table near the end of the POS receipt."
                checked={settings.showTaxTableOnReceipt}
                onChange={(checked) => updateSetting({ showTaxTableOnReceipt: checked })}
              />
            </Stack>
          </Box>

          <DiscountDisplayCard
            value={settings.discountDisplayMode}
            onChange={(discountDisplayMode) => updateSetting({ discountDisplayMode })}
          />

          <ReceiptVisibilityTable
            title="Tax"
            rows={taxFieldRows}
            onToggleVisible={(key, visible) => {
              updateTaxField(key, { visible });
              if (key === "title") {
                updateSetting({ showTaxTableOnReceipt: visible });
              }
            }}
          />

          <ReceiptVisibilityTable
            title="Item Table Columns"
            rows={productFieldRows}
            onToggleVisible={(key, visible) => updateProductField(key, { visible })}
          />


          </Stack>
          <Stack role="tabpanel" id="thermal-panel-footer" aria-labelledby="thermal-tab-footer" hidden={receiptTab !== "footer"} spacing={2} sx={{ display: receiptTab === "footer" ? "flex" : "none", "& > *": { flexShrink: 0 } }}>
          <ReceiptFieldTable
            title="Footer Totals"
            rows={generalFieldRows.filter((row) => footerFieldKeys.has(row.key))}
            onToggleVisible={(key, visible) => updateGeneralField(key, { visible })}
            onPositionChange={(key, position) => updateGeneralField(key, { position })}
            onLineChange={(key, line) => updateGeneralField(key, { line })}
          />
          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Box sx={{ display: "flex", alignItems: "center", mb: 1.5 }}>
              <Typography component="label" sx={fieldLabelSx}>Payment QR</Typography>
              <InfoHint label="About Payment QR">Prints a &ldquo;Scan to Pay&rdquo; QR at the end of the receipt. Only the UPI ID option can carry the bill amount. An uploaded image is a fixed picture, so the customer types the amount themselves.</InfoHint>
            </Box>
            <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1.5 }}>
              {PAYMENT_QR_MODE_OPTIONS.map((option) => (
                <Stack
                  component="label"
                  key={option.value}
                  direction="row"
                  spacing={1}
                  sx={radioPillSx(settings.paymentQrMode === option.value)}
                >
                  <Box
                    component="input"
                    type="radio"
                    name="payment-qr-mode"
                    value={option.value}
                    checked={settings.paymentQrMode === option.value}
                    onChange={() => updateSetting({ paymentQrMode: option.value })}
                    sx={{ height: 16, width: 16 }}
                  />
                  <Box component="span">{option.label}</Box>
                </Stack>
              ))}
            </Stack>

            {settings.paymentQrMode !== "none" ? (
              <Box sx={{ mt: 2 }}>
                <Typography component="label" sx={fieldLabelSx}>QR Size</Typography>
                <Stack direction="row" spacing={1.5} sx={{ alignItems: "center" }}>
                  <IconButton
                    type="button"
                    onClick={() => handlePaymentQrSizeStep(-PAYMENT_QR_SIZE_STEP)}
                    disabled={settings.paymentQrSize <= PAYMENT_QR_SIZE_MIN}
                    sx={{ height: 36, width: 36, borderRadius: "7px", border: "1px solid", borderColor: "divider", color: "text.secondary" }}
                    aria-label="Decrease QR size"
                  >
                    <Minus size={16} />
                  </IconButton>
                  <Typography sx={{ minWidth: 64, textAlign: "center", fontSize: 12.25, fontWeight: 500, color: "text.primary" }}>
                    {settings.paymentQrSize}px
                  </Typography>
                  <IconButton
                    type="button"
                    onClick={() => handlePaymentQrSizeStep(PAYMENT_QR_SIZE_STEP)}
                    disabled={settings.paymentQrSize >= PAYMENT_QR_SIZE_MAX}
                    sx={{ height: 36, width: 36, borderRadius: "7px", border: "1px solid", borderColor: "divider", color: "text.secondary" }}
                    aria-label="Increase QR size"
                  >
                    <Plus size={16} />
                  </IconButton>
                  <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>
                    Recommended: {PAYMENT_QR_SIZE_MIN}-{PAYMENT_QR_SIZE_MAX}px
                  </Typography>
                </Stack>
              </Box>
            ) : null}

            {settings.paymentQrMode === "upi" ? (
              <Box sx={{ mt: 2 }}>
                <Typography component="label" htmlFor="sales-payment-upi-id" sx={fieldLabelSx}>
                  UPI ID
                </Typography>
                <TextField
                  id="sales-payment-upi-id"
                  type="text"
                  value={settings.paymentUpiId}
                  onChange={(event) => updateSetting({ paymentUpiId: event.target.value })}
                  placeholder="yourstore@okicici"
                  slotProps={{ htmlInput: { autoComplete: "off", spellCheck: false } }}
                  sx={[muiFieldSx, { width: "100%", maxWidth: 448 }]}
                />
                {settings.paymentUpiId.trim() ? null : (
                  <Typography sx={{ mt: 1, fontSize: TYPE.small, lineHeight: 1.4, color: "warning.dark" }}>
                    Enter your store’s UPI ID to display and print a payment QR.
                  </Typography>
                )}
              </Box>
            ) : null}

            {settings.paymentQrMode === "image" ? (
              <Box sx={{ mt: 2 }}>
                <Typography component="label" htmlFor="sales-payment-qr-image" sx={fieldLabelSx}>
                  QR Image
                </Typography>
                <Stack direction="row" sx={{ flexWrap: "wrap", alignItems: "flex-start", gap: 2 }}>
                  <Box
                    component="input"
                    id="sales-payment-qr-image"
                    type="file"
                    accept="image/*"
                    onChange={handlePaymentQrImageChange}
                    sx={{ maxWidth: 448, fontSize: 12.25, color: "text.secondary" }}
                  />
                  {settings.paymentQrImageUrl ? (
                    <Stack direction="row" spacing={1.5} sx={{ alignItems: "center" }}>
                      <Box
                        component="img"
                        src={settings.paymentQrImageUrl}
                        alt="Payment QR preview"
                        sx={{ height: 96, width: 96, borderRadius: "7px", border: "1px solid", borderColor: "divider", bgcolor: "background.paper", objectFit: "contain", p: 0.5 }}
                      />
                      <Button
                        type="button"
                        onClick={() => updateSetting({ paymentQrImageUrl: "" })}
                        sx={{ borderRadius: "7px", border: "1px solid", borderColor: "divider", px: 1.5, py: 0.75, fontSize: TYPE.small, fontWeight: 500, color: "text.secondary", textTransform: "none" }}
                      >
                        Remove
                      </Button>
                    </Stack>
                  ) : (
                    <Typography sx={{ fontSize: TYPE.small, lineHeight: 1.4, color: "warning.dark" }}>
                      Upload a QR image -- without one, no QR is printed and this setting saves as &ldquo;None&rdquo;.
                    </Typography>
                  )}
                </Stack>
                <Box sx={{ display: "flex", justifyContent: "flex-end", mt: 0.5 }}><InfoHint label="About the payment QR image">The image is resized to 512px and stored with these settings. Thermal printers render QR codes best in plain black on white.</InfoHint></Box>
              </Box>
            ) : null}
          </Box>


          <Box sx={{ ...baseCardSx, p: 2.5 }}>
            <Typography component="label" htmlFor="sales-thank-you-message" sx={fieldLabelSx}>
              Receipt Thank You Message
            </Typography>
            <TextField
              id="sales-thank-you-message"
              value={settings.thankYouMessage}
              onChange={(event) => updateSetting({ thankYouMessage: event.target.value })}
              multiline
              rows={5}
              fullWidth
              placeholder="Enter the closing message shown at the end of the receipt"
              sx={muiFieldSx}
            />
            <Box sx={{ display: "flex", justifyContent: "flex-end", mt: 0.5 }}><InfoHint label="About the receipt footer message">This message is printed at the end of the POS receipt. Line breaks entered here are preserved in the preview and on print.</InfoHint></Box>
          </Box>


          </Stack>
          </> : null}
          {hasUnsavedChanges ? (
            <Typography sx={{ borderRadius: "10.5px", border: "1px solid", borderColor: (theme) => alpha(theme.palette.warning.main, 0.4), bgcolor: (theme) => alpha(theme.palette.warning.main, theme.palette.mode === "dark" ? 0.16 : 0.08), px: 2, py: 1.5, fontSize: 12.25, color: "warning.dark" }}>
              You have unsaved changes.
            </Typography>
          ) : null}
        </Stack>

        {receiptOnly ? <Box sx={{ display: { xs: "none", lg: "block" }, height: "100%", minHeight: 0, minWidth: 0, overflow: "hidden" }}>
          <ReceiptPreview companyInfo={companyInfo} settings={settings} />
        </Box> : null}
      </Box>
      <Dialog open={previewOpen} onClose={() => setPreviewOpen(false)} fullWidth maxWidth="sm" slotProps={{ paper: { sx: { height: "90dvh", maxHeight: "90dvh", minHeight: 0 } } }}>
        <DialogTitle sx={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>Receipt Preview<IconButton aria-label="Close receipt preview" onClick={() => setPreviewOpen(false)}><X size={18} /></IconButton></DialogTitle>
        <DialogContent sx={{ p: 0, minHeight: 0, overflow: "hidden" }}><ReceiptPreview companyInfo={companyInfo} settings={settings} /></DialogContent>
      </Dialog>
    </Box>
  );
}
