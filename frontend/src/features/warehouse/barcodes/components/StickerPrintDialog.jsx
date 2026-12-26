import { useEffect, useMemo, useState } from "react";
import { Box, Button, CircularProgress, Dialog, IconButton, MenuItem, Stack, TextField, Typography, useMediaQuery } from "@mui/material";
import { ChevronLeft, ChevronRight, Printer, X } from "lucide-react";
import { usePrintContext } from "@/features/printing/context/PrintContext";
import { TYPE } from "@/shared/theme/typeScale";
import { buildBarcodeSheetPreviewHtml, buildLabelQrSources, printWarehouseBarcodeLabels } from "../BarcodeGeneration";
import PrintAsSelect from "./PrintAsSelect";

const PER_PAGE = 24;
const MAX_COPIES = 20;
/** The choice that opens the print window of Chrome or Windows instead of sending to a printer by name. */
const WINDOW = "window";
const REMEMBERED = "vynerix.stickerPrinter";

const nameOf = (printer) => String(typeof printer === "string" ? printer : printer?.name || printer?.printer_name || printer?.PrinterName || printer?.Name || "").trim();
const remembered = () => { try { return localStorage.getItem(REMEMBERED) || ""; } catch { return ""; } };
const whole = (value, min, max) => Math.min(max, Math.max(min, Math.floor(Number(value)) || min));

// Larger on screen than on paper: a sticker is a few centimetres wide. Printing does not use this copy.
const onScreen = (html) => html.replace("</head>", "<style>html{zoom:1.6;width:auto!important;background:#e2e8f0}body{margin:4mm auto!important;background:transparent!important}</style></head>");

/**
 * Prints stickers without leaving Vynerix: the preview is the sheet that prints, and the printer, range and copies
 * are chosen beside it. With the Print Service running, the stickers go straight to the chosen printer.
 * Mount it for one set of labels.
 */
export default function StickerPrintDialog({ labels, title, note = "", jobName, customization, storeName, printAs: startAs = "", onClose, onPrinted }) {
  const { printHtml: queuePrintHtml, printer: service, connected } = usePrintContext();
  const fullScreen = useMediaQuery("(max-width:767.95px)");
  const [printAs, setPrintAs] = useState(startAs);
  const [from, setFrom] = useState("1");
  const [to, setTo] = useState(String(labels.length));
  const [copies, setCopies] = useState("1");
  const [page, setPage] = useState(0);
  const [chosen, setChosen] = useState(remembered);
  const [preview, setPreview] = useState({ of: null, html: "" });
  const [printing, setPrinting] = useState(false);
  const [error, setError] = useState("");

  const printers = useMemo(() => (connected ? [...new Set((service?.printers || []).map(nameOf).filter(Boolean))] : []), [connected, service]);
  // The label printer set in Printing Configuration comes first, unless another was used here last time.
  const route = nameOf((service?.printerRoutes || []).find((row) => String(row?.printer_function || "").toLowerCase() === "barcode"));
  const target = chosen === WINDOW || printers.includes(chosen) ? chosen
    : [route, String(service?.selectedPrinterName || "").trim()].find((name) => printers.includes(name)) || printers[0] || WINDOW;

  const first = whole(from, 1, labels.length);
  const last = whole(to, first, labels.length);
  const times = whole(copies, 1, MAX_COPIES);
  const picked = useMemo(() => labels.slice(first - 1, last).map((label) => (printAs ? { ...label, codeType: printAs } : label)), [labels, first, last, printAs]);
  const pages = Math.max(1, Math.ceil(picked.length / PER_PAGE));
  const at = Math.min(page, pages - 1);
  const shown = useMemo(() => picked.slice(at * PER_PAGE, (at + 1) * PER_PAGE), [picked, at]);
  const total = picked.length * times;

  useEffect(() => {
    let cancelled = false;
    buildLabelQrSources(shown)
      .then((qrSources) => { if (!cancelled) setPreview({ of: shown, html: onScreen(buildBarcodeSheetPreviewHtml({ labels: shown, customization, storeName, qrSources })) }); })
      .catch(() => { if (!cancelled) setError("The preview could not be drawn."); });
    return () => { cancelled = true; };
  }, [shown, customization, storeName]);

  const choosePrinter = (name) => {
    setChosen(name);
    try { localStorage.setItem(REMEMBERED, name); } catch { /* Only remembered for next time. */ }
  };

  const print = async () => {
    setPrinting(true);
    setError("");
    try {
      const all = times === 1 ? picked : picked.flatMap((label) => Array(times).fill(label));
      const result = await printWarehouseBarcodeLabels({
        labels: all,
        qrSources: await buildLabelQrSources(picked),
        customization: { ...customization, printMode: target === WINDOW ? "browser" : "direct" },
        printerName: target === WINDOW ? "" : target,
        storeName,
        queuePrintHtml,
        jobName,
      });
      if (result.ok) onPrinted(target === WINDOW ? "" : `${all.length} sticker${all.length === 1 ? "" : "s"} sent to ${target}.`);
      else setError(result.message || "The stickers were not printed. Try again.");
    } catch (err) {
      setError(err?.message || "The stickers were not printed. Try again.");
    } finally {
      setPrinting(false);
    }
  };

  const number = (label, value, set, max) => (
    <TextField label={label} type="number" size="small" fullWidth value={value} onChange={(event) => set(event.target.value)}
      onBlur={() => set(String(whole(value, 1, max)))} slotProps={{ htmlInput: { min: 1, max } }} />
  );

  return (
    <Dialog open onClose={printing ? undefined : onClose} fullScreen={fullScreen} maxWidth="lg" fullWidth aria-labelledby="sticker-print-title"
      slotProps={{ paper: { sx: fullScreen ? {} : { height: "88vh" } } }}>
      <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between", borderBottom: 1, borderColor: "divider", px: 2, py: 1.25 }}>
        <Box sx={{ minWidth: 0 }}>
          <Typography id="sticker-print-title" component="h2" sx={{ fontSize: 15, fontWeight: 700 }}>Print stickers</Typography>
          <Typography noWrap sx={{ fontSize: TYPE.small, color: "text.secondary" }}>{title}</Typography>
        </Box>
        <IconButton onClick={onClose} disabled={printing} aria-label="Close"><X size={18} /></IconButton>
      </Stack>

      <Stack direction={{ xs: "column", md: "row" }} sx={{ flex: 1, minHeight: 0 }}>
        <Stack sx={{ flex: 1, minWidth: 0, minHeight: { xs: 220, md: 0 }, bgcolor: "#e2e8f0" }}>
          <Box sx={{ flex: 1, minHeight: 0, position: "relative" }}>
            {preview.html && <Box component="iframe" title="Sticker preview" srcDoc={preview.html} sx={{ width: "100%", height: "100%", border: 0, display: "block" }} />}
            {preview.of !== shown && !error && <Box sx={{ position: "absolute", inset: 0, display: "grid", placeItems: "center" }}><CircularProgress size={28} /></Box>}
          </Box>
          {pages > 1 && (
            <Stack direction="row" spacing={1} sx={{ alignItems: "center", justifyContent: "center", py: 0.5, bgcolor: "background.paper", borderTop: 1, borderColor: "divider" }}>
              <IconButton size="small" onClick={() => setPage(at - 1)} disabled={at === 0} aria-label="Previous stickers"><ChevronLeft size={18} /></IconButton>
              <Typography sx={{ fontSize: 12.5 }}>
                Stickers {first + at * PER_PAGE} to {first + at * PER_PAGE + shown.length - 1} of {labels.length}
              </Typography>
              <IconButton size="small" onClick={() => setPage(at + 1)} disabled={at >= pages - 1} aria-label="Next stickers"><ChevronRight size={18} /></IconButton>
            </Stack>
          )}
        </Stack>

        <Stack spacing={2} sx={{ width: { xs: "100%", md: 300 }, flexShrink: 0, p: 2, overflowY: "auto", borderLeft: { md: 1 }, borderColor: { md: "divider" } }}>
          <TextField select size="small" label="Printer" fullWidth value={target} onChange={(event) => choosePrinter(event.target.value)}
            helperText={target !== WINDOW ? "Prints straight away, with no other window."
              : printers.length ? "Opens the print window of this computer." : "Start the Print Service on this computer to print without another window."}>
            {printers.map((name) => <MenuItem key={name} value={name}>{name}</MenuItem>)}
            <MenuItem value={WINDOW}>This computer&apos;s print window</MenuItem>
          </TextField>
          <PrintAsSelect value={printAs} onChange={setPrintAs} fullWidth />
          <Stack direction="row" spacing={1}>
            {number("From sticker", from, setFrom, labels.length)}
            {number("To sticker", to, setTo, labels.length)}
          </Stack>
          {number("Copies of each", copies, setCopies, MAX_COPIES)}
          {note && <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>{note}</Typography>}
          {error && <Typography role="alert" sx={{ fontSize: 12.5, color: "error.main" }}>{error}</Typography>}
          <Box sx={{ flex: 1 }} />
          <Typography sx={{ fontSize: 12.5, color: "text.secondary" }}>Check that the printer has {total} label{total === 1 ? "" : "s"}.</Typography>
          <Stack direction="row" spacing={1}>
            <Button onClick={onClose} disabled={printing} variant="outlined" sx={{ flex: 1 }}>Cancel</Button>
            <Button onClick={print} disabled={printing || !labels.length} variant="contained" startIcon={<Printer size={16} />} sx={{ flex: 1.4 }}>
              {printing ? "Printing..." : `Print ${total}`}
            </Button>
          </Stack>
        </Stack>
      </Stack>
    </Dialog>
  );
}
