import { GSTR1_SECTIONS, monthLabel } from "./gstr1Sections";

/**
 * The GSTR-1 workbook: one sheet per section, named as in the GST offline tool (b2b, b2cl, b2cs, cdnr, cdnur, hsn(b2b),
 * hsn(b2c), docs), with the store, GSTIN and month on top. Amounts stay numbers so totals can be checked in Excel.
 */
export async function buildGstr1Workbook(data) {
  const { default: ExcelJS } = await import("exceljs");
  const workbook = new ExcelJS.Workbook();
  workbook.creator = "Vynerix";
  workbook.created = new Date();

  for (const section of GSTR1_SECTIONS) {
    const rows = data?.[section.key] || [];
    const sheet = workbook.addWorksheet(section.sheet);
    sheet.addRow([`GSTR-1 ${monthLabel(data?.month)} · ${data?.store?.name || ""} · GSTIN ${data?.store?.gstin || "not set"}`]).font = { bold: true };
    sheet.addRow([section.help]).font = { italic: true, size: 9 };
    const header = sheet.addRow(section.columns.map((column) => column.label));
    header.font = { bold: true };
    header.eachCell((cell) => {
      cell.fill = { type: "pattern", pattern: "solid", fgColor: { argb: "FFE8EEF7" } };
    });
    rows.forEach((row) => {
      sheet.addRow(section.columns.map((column) => {
        const value = row[column.key];
        return column.money || column.key === "rate" || column.key === "qty" ? Number(value || 0) : value ?? "";
      }));
    });
    section.columns.forEach((column, index) => {
      const sheetColumn = sheet.getColumn(index + 1);
      sheetColumn.width = Math.min(Math.max(column.label.length + 2, column.money ? 14 : 12), 40);
      if (column.money) sheetColumn.numFmt = "#,##0.00";
    });
    sheet.views = [{ state: "frozen", ySplit: 3 }];
  }

  const buffer = await workbook.xlsx.writeBuffer();
  return new Blob([buffer], { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" });
}

export function downloadBlob(blob, fileName) {
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = fileName;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
