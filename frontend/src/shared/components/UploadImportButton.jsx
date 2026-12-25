import { TYPE } from "@/shared/theme/typeScale";
/**
 * UploadImportButton — reusable CSV/XLSX bulk-import button.
 *
 * Props:
 *   endpoint     {string}   — API path, e.g. "/sizes/bulk"
 *   fieldConfig  {object}   — { aliases, required, boolFields }
 *                              aliases:    { normalizedHeader: formFieldName }
 *                              required:   [formFieldName, ...]
 *                              boolFields: [formFieldName, ...]
 *   transform    {function} — (mappedRow) => dbRow  (converts form-field names → DB shape)
 *   className    {string}   — extra classes on the button
 *   onDone       {function} — called after a successful import (optional)
 */

import { useMemo, useRef, useState } from "react";
import { Upload, X } from "lucide-react";
import { useLocation } from "react-router-dom";
import { toast } from "react-toastify";
import { Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Typography } from "@mui/material";
import { useTheme } from "@mui/material/styles";
import api from "@/shared/api/apiClient";
import { apiErrorMessage } from "@/shared/api/apiErrorMessage";
import { ALLOWED_IMPORT_EXTENSIONS, MAX_IMPORT_FILE_BYTES, MAX_IMPORT_ROWS, isSafeImportKey } from "@/shared/utils/importSafety";
import { useTransferActivity } from "@/features/store/context/TransferActivityContext";

const two = (n) => String(n).padStart(2, "0");
/** The day written in a date cell. toISOString() would give the day before for every time zone east of London. */
const cellDay = (date) => {
  const day = new Date(date.getTime() + 30000); // the reader can be a few seconds short of midnight
  return `${day.getFullYear()}-${two(day.getMonth() + 1)}-${two(day.getDate())}`;
};

/** The text of a .csv. Old Excel saves it in the Windows code page: those bytes are not valid UTF-8. */
const csvText = (buffer) => {
  const bytes = new Uint8Array(buffer);
  if (bytes[0] === 0xff && bytes[1] === 0xfe) return new TextDecoder("utf-16le").decode(bytes);
  try {
    return new TextDecoder("utf-8", { fatal: true }).decode(bytes); // leaves out the UTF-8 mark, if there is one
  } catch {
    return new TextDecoder("windows-1252").decode(bytes);
  }
};

/** Excel keeps a cell that shows 18% as 0.18. Every rate in the app is the 18. */
const readPercentCells = (sheet) => (sheet["!data"] || []).forEach((row) => (row || []).forEach((cell) => {
  if (cell?.t === "n" && /%\s*$/.test(cell.w || "")) cell.v = Number((cell.v * 100).toPrecision(12));
}));

/** Rows the server left out, as plain lines: it sends either texts or { row, message }. */
const skippedLines = (body) => {
  const list = body?.data?.skipped || body?.data?.errors || body?.skipped || [];
  return (Array.isArray(list) ? list : []).map((item) => (typeof item === "string" ? item
    : [item?.row ? `Row ${item.row}` : "", item?.message || ""].filter(Boolean).join(": "))).filter(Boolean);
};

/** Strip spaces, underscores, dashes, parens, slashes → lowercase for fuzzy matching */
const norm = (h) => String(h).toLowerCase().replace(/[\s_\-()./]+/g, "");

export default function UploadImportButton({
  endpoint,
  fieldConfig,
  transform,
  className = "",
  onDone,
}) {
  const theme = useTheme();
  const isDark = theme.palette.mode === "dark";
  const inputRef = useRef(null);
  const [open, setOpen] = useState(false);
  const [leftOut, setLeftOut] = useState([]); // reasons for the rows of the last file that were not added
  const location = useLocation();
  const { startActivity, updateActivity, finishActivity, TYPE: ACTIVITY, STATUS } = useTransferActivity();

  const sampleHeaders = useMemo(() => {
    if (Array.isArray(fieldConfig?.sampleHeaders) && fieldConfig.sampleHeaders.length > 0) {
      return fieldConfig.sampleHeaders;
    }
    return [...new Set(Object.values(fieldConfig?.aliases || {}))];
  }, [fieldConfig]);

  const sampleFileName = fieldConfig?.sampleFileName || `${endpoint.replace(/\//g, "_")}_sample.xlsx`;

  const downloadSample = async () => {
    if (!sampleHeaders.length) {
      toast.error("Sample headers are not configured for this screen.");
      return;
    }
    try {
      const XLSX = await import("xlsx");
      const ws = XLSX.utils.aoa_to_sheet([sampleHeaders]);
      const wb = XLSX.utils.book_new();
      XLSX.utils.book_append_sheet(wb, ws, "Sample");
      XLSX.writeFile(wb, sampleFileName);
    } catch {
      toast.error("Could not download the sample spreadsheet. Please retry.");
    }
  };

  const handleFile = async (e) => {
    const file = e.target.files[0];
    if (!file) return;
    e.target.value = ""; // allow re-picking same file
    setOpen(false);
    if (!ALLOWED_IMPORT_EXTENSIONS.test(file.name)) {
      toast.error("Only .xlsx and .csv files are supported for import.");
      return;
    }
    if (file.size > MAX_IMPORT_FILE_BYTES) {
      toast.error("Import file exceeds the 5 MB maximum size limit.");
      return;
    }
    const activityId = startActivity({
      type: ACTIVITY.IMPORT,
      label: file.name || "Import",
      path: location.pathname,
      progressPercent: 5,
      statusMessage: "Reading file...",
    });

    try {
      const [buffer, XLSX] = await Promise.all([file.arrayBuffer(), import("xlsx")]);
      updateActivity(activityId, { progressPercent: 20, statusMessage: "Parsing spreadsheet..." });
      const readOptions = { cellFormula: false, cellHTML: false, dense: true, sheetRows: MAX_IMPORT_ROWS + 2 };
      // A .csv has no cell types. Guessing them turns 05-01-2026 into 1 May and drops the 0 of a mobile number,
      // so every cell stays as typed (raw) and the server reads the dates and amounts.
      const wb = /\.csv$/i.test(file.name)
        ? XLSX.read(csvText(buffer), { ...readOptions, type: "string", raw: true })
        : XLSX.read(buffer, { ...readOptions, type: "array", cellDates: true });
      const ws = wb.Sheets[wb.SheetNames[0]];
      if (!ws) throw new Error("File does not contain a worksheet.");
      // A truncated worksheet must be rejected rather than partially imported.
      if (ws["!fullref"] && ws["!fullref"] !== ws["!ref"]) {
        throw new Error(`Import supports a maximum of ${MAX_IMPORT_ROWS.toLocaleString("en-US")} rows. Split the file and retry.`);
      }
      readPercentCells(ws);
      const rawRows = XLSX.utils.sheet_to_json(ws, { defval: "" });
      if (rawRows.length > MAX_IMPORT_ROWS) {
        throw new Error(`Import supports a maximum of ${MAX_IMPORT_ROWS.toLocaleString("en-US")} rows. Split the file and retry.`);
      }

      if (rawRows.length === 0) {
        finishActivity(activityId, {
          status: STATUS.FAILED,
          progressPercent: 100,
          statusMessage: "File is empty",
        });
        toast.error("File is empty. Nothing to import");
        return;
      }

      // Build mapping:  fileColumnKey → formFieldName
      const aliasMap = Object.create(null);
      for (const [key, value] of Object.entries(fieldConfig.aliases || {})) {
        if (isSafeImportKey(key) && isSafeImportKey(value)) aliasMap[norm(key)] = value;
      }
      sampleHeaders.forEach((h) => {
        if (!isSafeImportKey(h)) return;
        const key = norm(h);
        if (!aliasMap[key]) aliasMap[key] = h;
      });

      const headerMap = Object.create(null);
      for (const rawKey of Object.keys(rawRows[0])) {
        if (!isSafeImportKey(rawKey)) continue;
        const mapped = aliasMap[norm(rawKey)] || (fieldConfig.preserveUnknown
          ? String(rawKey).trim().replace(/([a-z0-9])([A-Z])/g, "$1_$2").replace(/[\s-]+/g, "_").toLowerCase()
          : null);
        if (mapped && isSafeImportKey(mapped)) headerMap[rawKey] = mapped;
      }
      updateActivity(activityId, { progressPercent: 35, statusMessage: "Validating headers..." });

      // Check every required field is covered by at least one file column
      const coveredFields = new Set(Object.values(headerMap));
      const missing = (fieldConfig.required || []).filter((f) => !coveredFields.has(f));
      if (missing.length > 0) {
        finishActivity(activityId, {
          status: STATUS.FAILED,
          progressPercent: 100,
          statusMessage: `Missing columns: ${missing.join(", ")}`,
        });
        toast.error(`Required column(s) not found in file: ${missing.join(", ")}`);
        return;
      }

      // Parse each row
      const parsedRows = rawRows.map((rawRow) => {
        const row = Object.create(null);
        for (const [rawKey, fieldName] of Object.entries(headerMap)) {
          let val = rawRow[rawKey];
          if (val == null || String(val).trim() === "") continue;
          // A time cell (fieldConfig.timeFields) arrives as a Date on 30 Dec 1899; keep its clock time, not the date.
          if (val instanceof Date) val = (fieldConfig.timeFields || []).includes(fieldName)
            ? `${two(val.getHours())}:${two(val.getMinutes())}`
            : cellDay(val);
          if ((fieldConfig.boolFields || []).includes(fieldName)) {
            val =
              val === 1 ||
              val === "1" ||
              String(val).toLowerCase() === "true" ||
              String(val).toLowerCase() === "yes";
          }
          row[fieldName] = val;
        }
        return row;
      });

      const validRows = parsedRows.filter((row) => Object.keys(row).length > 0);
      const invalidIndex = validRows.findIndex((row) =>
        (fieldConfig.required || []).some((f) => row[f] == null || String(row[f]).trim() === "")
      );
      if (invalidIndex >= 0) {
        throw new Error(`Excel row ${parsedRows.indexOf(validRows[invalidIndex]) + 2}: fill all required fields (${fieldConfig.required.join(", ")}).`);
      }

      if (validRows.length === 0) {
        finishActivity(activityId, {
          status: STATUS.FAILED,
          progressPercent: 100,
          statusMessage: "No valid rows found",
        });
        toast.error("No valid rows found. Required fields are blank in every row");
        return;
      }

      const dbRows = transform ? validRows.map(transform) : validRows;
      updateActivity(activityId, { progressPercent: 55, statusMessage: "Uploading records..." });

      const res = await api.post(endpoint, dbRows, {
        onUploadProgress: (progressEvent) => {
          const total = Number(progressEvent.total || 0);
          const loaded = Number(progressEvent.loaded || 0);
          const uploadProgress = total > 0 ? loaded / total : 0;
          updateActivity(activityId, {
            progressPercent: Math.round(55 + uploadProgress * 35),
            statusMessage: "Uploading records...",
          });
        },
      });
      // Only the server knows how many it kept: never show this page's own row count as "imported".
      const body = res.data || {};
      const count = body.created ?? body.data?.imported ?? body.data?.added ?? (Array.isArray(body.data) ? body.data.length : null);
      const lines = skippedLines(body);
      const blank = rawRows.length - validRows.length;
      const done = count === null ? body.message || "File uploaded." : `Imported ${count} record${count !== 1 ? "s" : ""}`;
      const message = `${done}${lines.length ? `, ${lines.length} not added` : ""}${blank > 0 ? ` (${blank} blank row${blank !== 1 ? "s" : ""} left out)` : ""}`;

      finishActivity(activityId, { status: STATUS.SUCCESS, progressPercent: 100, statusMessage: message });
      if (lines.length) toast.warning(message);
      else toast.success(message);
      setLeftOut(lines);
      onDone?.();
    } catch (err) {
      finishActivity(activityId, {
        status: STATUS.FAILED,
        progressPercent: 100,
        statusMessage: apiErrorMessage(err, err.message || "Import failed"),
      });
      toast.error(apiErrorMessage(err, err.message || "Import failed"));
    }
  };

  const linkBlue = isDark ? "#60a5fa" : "#2563eb";
  const linkBlueHover = isDark ? "#93c5fd" : "#1d4ed8";

  return (
    <>
      <Box
        component="input"
        ref={inputRef}
        type="file"
        accept=".xlsx,.csv"
        sx={{ display: "none" }}
        onChange={handleFile}
      />
      <Box
        component="button"
        type="button"
        onClick={() => setOpen(true)}
        className={`topbar-action-btn topbar-action-upload ${className}`}
      >
        <Upload size={12} style={{ marginRight: 4 }} /> Upload
      </Box>

      <Dialog open={leftOut.length > 0} onClose={() => setLeftOut([])} maxWidth="sm" fullWidth>
        <DialogTitle sx={{ fontSize: 14, fontWeight: 600 }}>{leftOut.length === 1 ? "1 row was not added" : `${leftOut.length} rows were not added`}</DialogTitle>
        <DialogContent dividers sx={{ maxHeight: 360 }}>
          <Typography component="p" sx={{ fontSize: TYPE.small, color: "text.secondary", mb: 1 }}>Correct these rows in the file, then upload only them.</Typography>
          <Box component="ul" sx={{ m: 0, pl: 2.5, fontSize: TYPE.small }}>{leftOut.map((line, i) => <li key={i}>{line}</li>)}</Box>
        </DialogContent>
        <DialogActions><Button onClick={() => setLeftOut([])}>Close</Button></DialogActions>
      </Dialog>

      {open && (
        <Box
          sx={{ position: "fixed", inset: 0, zIndex: 50, bgcolor: "rgba(0,0,0,0.3)", display: "flex", alignItems: "center", justifyContent: "center", p: 2 }}
          onClick={() => setOpen(false)}
        >
          <Box
            sx={{ width: "100%", maxWidth: 448, bgcolor: "background.paper", borderRadius: "8px", border: "1px solid", borderColor: "divider", boxShadow: 8 }}
            onClick={(e) => e.stopPropagation()}
          >
            <Box sx={{ display: "flex", alignItems: "center", justifyContent: "space-between", px: 2, py: 1.5, borderBottom: "1px solid", borderColor: "divider" }}>
              <Typography component="h3" sx={{ fontSize: 12.25, fontWeight: 600, color: "text.primary" }}>Upload Excel File</Typography>
              <Box
                component="button"
                type="button"
                onClick={() => setOpen(false)}
                sx={{ color: "text.secondary", "&:hover": { color: "text.primary" } }}
              >
                <X size={16} />
              </Box>
            </Box>
            <Box sx={{ px: 2, py: 2 }}>
              <Box
                component="button"
                type="button"
                onClick={downloadSample}
                sx={{ fontSize: 12.25, fontWeight: 500, textDecoration: "underline", color: linkBlue, "&:hover": { color: linkBlueHover } }}
              >
                Download Sample
              </Box>
              <Typography component="p" sx={{ fontSize: TYPE.small, color: "text.secondary", mt: 1 }}>
                Download the sample, fill it, then upload the file.
              </Typography>
            </Box>
            <Box sx={{ px: 2, py: 1.5, borderTop: "1px solid", borderColor: "divider", display: "flex", justifyContent: "flex-end", gap: 1 }}>
              <Box
                component="button"
                type="button"
                onClick={() => setOpen(false)}
                sx={{ px: 1.5, py: 0.75, fontSize: TYPE.small, border: "1px solid", borderColor: "divider", borderRadius: "2px", color: "text.secondary", "&:hover": { bgcolor: "action.hover" } }}
              >
                Cancel
              </Box>
              <Box
                component="button"
                type="button"
                onClick={() => inputRef.current?.click()}
                sx={{ px: 1.5, py: 0.75, fontSize: TYPE.small, bgcolor: "#3b82f6", color: "#fff", borderRadius: "2px", "&:hover": { bgcolor: "#2563eb" } }}
              >
                Choose File
              </Box>
            </Box>
          </Box>
        </Box>
      )}
    </>
  );
}
