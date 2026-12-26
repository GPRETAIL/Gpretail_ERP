import { useCallback, useEffect, useMemo, useState } from "react";
import { useSelector } from "react-redux";
import { toast } from "react-toastify";
import { Alert, Box, Button, IconButton, MenuItem, Stack, TextField, ToggleButton, ToggleButtonGroup, Typography } from "@mui/material";
import { ChevronRight, Printer, RotateCcw, Save, ZoomIn, ZoomOut } from "lucide-react";
import api from "@/shared/api/apiClient";
import ErrorBoundary from "@/shared/components/ErrorBoundary";
import InfoHint from "@/shared/components/InfoHint";
import { TYPE } from "@/shared/theme/typeScale";
import { NO_SCREEN_SCALE } from "@/shared/theme/uiScale";
import { DEFAULT_DOCUMENT_DESIGN, normalizeDocumentDesign, pageSetup } from "@/features/printing/utils/documentDesign";
import { buildDesignedDocumentHtml } from "@/features/printing/utils/designedDocumentHtml";
import { browserPrintHtml } from "@/features/printing/utils/posSaleReceiptPrinter";
import { fetchReceiptCompanyInfo } from "@/features/printing/utils/receiptCompanyInfo";
import DocumentDesignPanel, { DesignDrawer } from "./components/DocumentDesignPanels";
import { DOCUMENT_PREVIEWS, SAMPLE_TOTAL, samplePreview } from "./utils/documentPreviewSamples";
import { clearBrowserDraft, DESIGN_PANELS, startingDesign } from "./utils/printFormatDefaults";
import { applyServerSalesReceiptCustomization, buildPaymentQrMarkup } from "./utils/salesReceiptCustomisation";

const PX_PER_MM = 96 / 25.4;
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

/** The sheet that prints, at the chosen zoom. */
const PagePreview = ({ html, setup, zoom }) => {
  const width = Math.round(setup.widthMm * PX_PER_MM);
  const height = Math.round(setup.heightMm * PX_PER_MM);
  return <Box sx={{ ...NO_SCREEN_SCALE, width: width * zoom, height: height * zoom, mx: "auto", overflow: "hidden", boxShadow: 6, bgcolor: "#ffffff" }}>
    <Box component="iframe" title="Document preview" sandbox="" srcDoc={html} sx={{ width, height, border: 0, transform: `scale(${zoom})`, transformOrigin: "0 0" }} />
  </Box>;
};

export default function DocumentFormatsDesigner({ onDirtyChange }) {
  const authUser = useSelector((state) => state.auth.user);
  const storeId = sessionStorage.getItem("activeStoreId") || authUser?.company_id || "";
  const [store, setStore] = useState(null);
  const [settings, setSettings] = useState(null); // the store's receipt settings, once loaded
  const [loadError, setLoadError] = useState(storeId ? "" : "Select a store to design its documents.");
  const [attempt, setAttempt] = useState(0);
  const [design, setDesign] = useState(DEFAULT_DOCUMENT_DESIGN);
  const [baseline, setBaseline] = useState(DEFAULT_DOCUMENT_DESIGN); // what is saved, or where a store without a design starts
  const [previewType, setPreviewType] = useState("pos_sale");
  const [paymentQr, setPaymentQr] = useState("");
  const [panel, setPanel] = useState(null);
  const [zoom, setZoom] = useState(0.8);
  const [saving, setSaving] = useState(false);

  const receive = useCallback((data) => {
    const next = applyServerSalesReceiptCustomization(storeId, data);
    const start = next.documentDesign || startingDesign();
    setSettings(next);
    setBaseline(start);
    setDesign(start);
  }, [storeId]);

  useEffect(() => {
    if (!storeId) return undefined;
    let active = true;
    api.get("/sales-customization", { params: { company_id: storeId } }).then((res) => {
      if (!active) return;
      setLoadError("");
      receive(res.data?.data || {});
    }).catch((err) => {
      if (active) setLoadError(err?.response?.data?.message || "The store's design could not be loaded. Check the connection and try again.");
    });
    fetchReceiptCompanyInfo(storeId).then((info) => { if (active) setStore(info); });
    return () => { active = false; };
  }, [attempt, receive, storeId]);

  const dirty = !same(design, baseline);
  useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);

  useEffect(() => {
    let active = true;
    if (settings) {
      buildPaymentQrMarkup(settings, { billAmount: SAMPLE_TOTAL, billNo: "SAMPLE-006", storeName: store?.storeName || "" })
        .then((markup) => { if (active) setPaymentQr(markup); }, () => { if (active) setPaymentQr(""); });
    }
    return () => { active = false; };
  }, [settings, store?.storeName]);

  const set = useCallback((group, patch) => setDesign((previous) => {
    const next = group ? { ...previous, [group]: { ...previous[group], ...patch } } : { ...previous, ...patch };
    return next.template === "landscape_dual" ? { ...next, orientation: "landscape" } : next;
  }), []);

  const printable = useMemo(() => normalizeDocumentDesign(design), [design]);
  const sample = useMemo(() => samplePreview(previewType, store, settings, paymentQr), [paymentQr, previewType, settings, store]);
  const html = useMemo(() => buildDesignedDocumentHtml(sample, printable, { preview: true }), [printable, sample]);
  const setup = pageSetup(printable);
  const inUse = Boolean(settings?.documentDesign);
  const a4Bills = settings?.receiptWidthInches === "A4";

  const save = async (documentDesign, message) => {
    if (saving || !settings) return;
    setSaving(true);
    try {
      const res = await api.put("/sales-customization", { companyId: storeId, settingsSection: "documents", documentDesign });
      clearBrowserDraft();
      receive(res.data?.data || {});
      toast.success(message);
    } catch (err) {
      toast.error(err?.response?.data?.message || "The design was not saved. Check the connection and try again.");
    } finally {
      setSaving(false);
    }
  };
  const restoreStandard = () => {
    if (window.confirm("Print this store's documents in the standard layout again? The saved design will be removed.")) save(null, "Documents now print in the standard layout.");
  };
  const testPrint = () => {
    if (!store?.storeName) {
      toast.error("Select a store and load its details before printing.");
      return;
    }
    browserPrintHtml(buildDesignedDocumentHtml(sample, printable));
  };

  return (
    <Stack sx={{ height: "100%", minHeight: 0 }}>
      <Stack direction="row" useFlexGap spacing={1} sx={{ flexWrap: "wrap", alignItems: "center", justifyContent: "space-between", px: 2, py: 1, borderBottom: 1, borderColor: "divider", bgcolor: "background.paper", flexShrink: 0 }}>
        <Stack direction="row" spacing={1} sx={{ alignItems: "center" }}>
          <Typography component="h2" sx={{ fontSize: 15, fontWeight: 700 }}>Document Invoice Formats</Typography>
          <InfoHint label="About document formats">One design for this store's full-page documents: POS bills when Receipt Size is A4, dealer invoices, dealer returns, dealer receipts and customer orders. Bills made in the mobile app keep the standard layout.</InfoHint>
        </Stack>
        <Stack direction="row" useFlexGap spacing={1} sx={{ flexWrap: "wrap", alignItems: "center" }}>
          <IconButton size="small" aria-label="Zoom out" onClick={() => setZoom((z) => Math.max(0.4, z - 0.1))}><ZoomOut size={15} /></IconButton>
          <Typography sx={{ fontSize: TYPE.small, minWidth: 34, textAlign: "center" }}>{Math.round(zoom * 100)}%</Typography>
          <IconButton size="small" aria-label="Zoom in" onClick={() => setZoom((z) => Math.min(1.3, z + 0.1))}><ZoomIn size={15} /></IconButton>
          {inUse && <Button size="small" onClick={restoreStandard} disabled={saving}>Use Standard Layout</Button>}
          <Button size="small" startIcon={<RotateCcw size={13} />} onClick={() => setDesign(DEFAULT_DOCUMENT_DESIGN)}>Reset</Button>
          <Button size="small" variant="outlined" startIcon={<Printer size={13} />} onClick={testPrint}>Test Print</Button>
          <Button size="small" variant="contained" startIcon={<Save size={13} />} disabled={saving || !settings} onClick={() => save(printable, "Design saved. This store's documents now print in it.")}>{saving ? "Saving" : "Save Format"}</Button>
        </Stack>
      </Stack>

      {loadError
        ? <Alert severity="error" sx={{ borderRadius: 0 }} action={storeId ? <Button size="small" color="inherit" onClick={() => setAttempt((n) => n + 1)}>Try Again</Button> : null}>{loadError}</Alert>
        : settings && <Alert severity={inUse ? "success" : "info"} sx={{ borderRadius: 0, py: 0, fontSize: TYPE.small }}>
          {inUse ? "This store's documents print in the saved design." : "Not in use yet. This store's documents print in the standard layout until you save a design."}
          {!a4Bills && " POS bills print on receipt paper: to print them in this design, choose A4 in Thermal Receipts > Receipt Size."}
        </Alert>}

      <Box sx={{ flex: 1, minHeight: 0, display: "flex", flexDirection: { xs: "column", md: "row" }, overflow: { xs: "auto", md: "hidden" } }}>
        <Stack spacing={2.25} sx={{ width: { xs: "100%", md: 264 }, flexShrink: 0, overflowY: { md: "auto" }, p: 2, borderRight: { md: 1 }, borderColor: "divider", bgcolor: "background.paper" }}>
          <TextField select size="small" label="Preview" value={previewType} onChange={(e) => setPreviewType(e.target.value)} helperText="The same design prints on all of these.">
            {DOCUMENT_PREVIEWS.map(({ id, label }) => <MenuItem key={id} value={id}>{label}</MenuItem>)}
          </TextField>
          <Box>
            <Typography sx={{ fontSize: TYPE.label, fontWeight: 700, color: "text.secondary", mb: 0.75 }}>Page Size</Typography>
            <ToggleButtonGroup exclusive fullWidth size="small" aria-label="Page Size" value={design.pageSize} onChange={(_, pageSize) => pageSize && set(null, { pageSize })}>
              <ToggleButton value="A4">A4</ToggleButton>
              <ToggleButton value="A5">A5</ToggleButton>
            </ToggleButtonGroup>
          </Box>
          <Box>
            <Typography sx={{ fontSize: TYPE.label, fontWeight: 700, color: "text.secondary", mb: 0.75 }}>Orientation</Typography>
            <ToggleButtonGroup exclusive fullWidth size="small" aria-label="Orientation" value={design.orientation} onChange={(_, orientation) => orientation && set(null, { orientation })}>
              <ToggleButton value="portrait" disabled={design.template === "landscape_dual"}>Portrait</ToggleButton>
              <ToggleButton value="landscape">Landscape</ToggleButton>
            </ToggleButtonGroup>
          </Box>
          <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>Load the printer with {design.pageSize} paper.</Typography>
          <Stack spacing={0.75}>
            {DESIGN_PANELS.map(({ id, label }) => (
              <Button key={id} variant={panel === id ? "contained" : "outlined"} aria-expanded={panel === id} endIcon={<ChevronRight size={14} />} onClick={() => setPanel(panel === id ? null : id)} sx={{ justifyContent: "space-between", textAlign: "left" }}>{label}</Button>
            ))}
          </Stack>
        </Stack>
        {panel && <DesignDrawer panel={panel} onClose={() => setPanel(null)}><DocumentDesignPanel panel={panel} design={design} set={set} /></DesignDrawer>}
        <Box role="region" aria-label="Document preview" tabIndex={0} sx={{ flex: { xs: "none", md: 1 }, minWidth: 0, overflow: "auto", p: 2, bgcolor: "action.hover" }}>
          <Typography sx={{ fontSize: TYPE.small, color: "text.secondary", textAlign: "center", mb: 1 }}>Sample data, {setup.widthMm} x {setup.heightMm} mm</Typography>
          <ErrorBoundary variant="widget" where="print-preview" resetKeys={[html]}>
            <PagePreview html={html} setup={setup} zoom={zoom} />
          </ErrorBoundary>
        </Box>
      </Box>
    </Stack>
  );
}
