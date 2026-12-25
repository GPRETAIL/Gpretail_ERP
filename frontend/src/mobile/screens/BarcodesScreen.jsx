import React, { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Box, Typography } from "@mui/material";
import { Printer, CheckCircle2, X } from "lucide-react";
import api from "@/shared/api/apiClient";
import { buildStickerLabels, buildLabelQrSources, buildBarcodeSheetPreviewHtml } from "@/features/warehouse/barcodes/BarcodeGeneration";
import { fetchWarehouseBarcodeCustomization } from "@/features/warehouse/barcodes/utils/barcodeCustomisation";
import { labelledPurchaseStatus } from "@/features/warehouse/barcodes/utils/labelledPurchaseStatus";
import { useMobileAccess } from "../utils/mobileAccessContext";
import { PrimaryButton, Notice } from "../components/FormBits";
import { apiError } from "../utils/apiError";

const listOf = (res) => {
  const data = res.data?.data;
  return Array.isArray(data) ? data : data?.data || [];
};
const num = (value) => Number(value) || 0;

/** The labels to make for a direct purchase: one per size row, as the web Barcode page lists them. */
function directPurchaseItems(purchase) {
  return (purchase?.items || []).flatMap((item) => {
    const sizes = Array.isArray(item?.jump_details) ? item.jump_details : [];
    const base = { directPurchaseItemId: item.id, productName: item?.product?.name || "-", brandId: item?.brand_id || null, colorId: item?.color_id || null };
    if (sizes.length > 0) {
      return sizes.map((detail, index) => {
        const mrp = num(detail?.mrp ?? detail?.sellingPrice ?? detail?.selling_price);
        return { ...base, sourceItemId: `${item.id}:${index}`, jumpDetailIndex: index, productId: num(detail?.productId ?? item.product_id) || null,
          size: detail?.size || item?.size || "", designNo: detail?.designNo || item?.design_no || "", qty: Math.trunc(num(detail?.qty)), cost: num(detail?.cost ?? item?.cost),
          mrp, sellingPrice: mrp, discountPerc: num(detail?.saleDiscountPerc), finalPrice: num(detail?.final ?? detail?.finalPrice) || mrp };
      });
    }
    const price = num(item?.price);
    return [{ ...base, sourceItemId: String(item.id), productId: item?.product_id || item?.product?.id || null, size: item?.size || "", designNo: item?.design_no || "",
      qty: Math.trunc(num(item?.qty)), cost: num(item?.cost), mrp: price, sellingPrice: price, discountPerc: 0, finalPrice: price }];
  });
}

/** The labels to make for an LR: one per row of each of its inventory entries. */
function lrItems(entries) {
  return entries.flatMap((entry) => (entry?.items || []).map((item) => ({
    sourceItemId: `inv:${item.id}`, inventoryEntryId: entry.id, inventoryItemId: item.id, productId: entry?.product?.id || entry?.product_id || null,
    productName: entry?.product?.name || "-", brandId: entry?.brand?.id || null, colorId: entry?.color?.id || null, size: item.size || "", designNo: item.design_no || "",
    qty: Math.trunc(num(item.qty)), cost: num(item.cost), mrp: num(item.mrp), sellingPrice: num(item.selling_price) || num(item.price),
    discountPerc: num(item.discount_perc), finalPrice: num(item.final_price) || num(item.selling_price) || num(item.price),
  })));
}

const barcodesFor = (item, rows) => rows.filter((row) => (item.inventoryItemId
  ? Number(row.inventory_item_id) === Number(item.inventoryItemId)
  : Number(row.direct_purchase_item_id) === Number(item.directPurchaseItemId)
    && (item.jumpDetailIndex === undefined || Number(row.jump_detail_index) === item.jumpDetailIndex)));

/** Picks a direct purchase or an LR whose goods need labels. */
function SourceList({ onOpen }) {
  const [tab, setTab] = useState("direct");
  const [rows, setRows] = useState(null);

  useEffect(() => {
    let live = true;
    const url = tab === "direct" ? "/direct-purchases" : "/transport-entries";
    api.get(url, { params: { per_page: 25, limit: 25 } }).then((res) => live && setRows(listOf(res))).catch(() => live && setRows([]));
    return () => { live = false; };
  }, [tab]);

  return (
    <Box sx={{ p: 2, pb: 12 }}>
      <Box sx={{ display: "flex", bgcolor: "#f1f5f9", borderRadius: "12px", p: 0.5, mb: 1.5 }}>
        {[["direct", "Direct purchases"], ["lr", "LR goods"]].map(([key, label]) => (
          <Box key={key} component="button" type="button" onClick={() => { setRows(null); setTab(key); }} aria-pressed={tab === key}
            sx={{ flex: 1, border: 0, borderRadius: "10px", py: 1, fontSize: 12.5, fontWeight: 700, bgcolor: tab === key ? "#fff" : "transparent", color: tab === key ? "#4f46e5" : "#64748b" }}>
            {label}
          </Box>
        ))}
      </Box>
      {rows === null ? <Typography sx={{ fontSize: 12, color: "#94a3b8" }}>Loading...</Typography> : null}
      {rows?.length === 0 ? <Typography sx={{ fontSize: 12, color: "#94a3b8" }}>Nothing here yet.</Typography> : null}
      {(rows || []).map((row) => {
        const direct = tab === "direct";
        const title = direct ? (row.purchase_no || row.invoice_no || `Purchase ${row.id}`) : `LR ${row.lr_no || row.id}`;
        const done = direct ? num(row.barcodes_count) > 0 : row.status === "barcode_generated";
        return (
          <Box key={row.id} component="button" type="button" onClick={() => onOpen({ kind: direct ? "direct" : "lr", id: row.id })}
            sx={{ display: "flex", alignItems: "center", gap: 1, width: "100%", textAlign: "left", border: "1px solid #e2e8f0", bgcolor: "#fff", borderRadius: "14px", p: 1.25, mb: 1 }}>
            <Box sx={{ flex: 1, minWidth: 0 }}>
              <Typography sx={{ fontSize: 13, fontWeight: 700, color: "#0f172a" }}>{title}</Typography>
              <Typography sx={{ fontSize: 11.5, color: "#64748b" }}>{[row.supplier?.name || row.supplier_name, (row.purchase_date || row.lr_date || "").slice(0, 10)].filter(Boolean).join(" · ")}</Typography>
            </Box>
            <Typography sx={{ fontSize: 11, fontWeight: 700, color: done ? "#047857" : "#b45309", bgcolor: done ? "#ecfdf5" : "#fffbeb", borderRadius: "999px", px: 1, py: 0.25 }}>
              {done ? "Barcodes made" : "Needs barcodes"}
            </Typography>
          </Box>
        );
      })}
    </Box>
  );
}

/**
 * Make and print barcode labels for received goods. Making them is what puts a direct purchase's goods into stock.
 * Labels print through the phone's print dialog; the shop PC can reprint them from the web Barcode Search.
 */
export default function BarcodesScreen({ record, onNavigate }) {
  const access = useMobileAccess();
  const source = record?.kind && record?.id ? record : null;
  const [loaded, setLoaded] = useState(null);
  const [barcodeRows, setBarcodeRows] = useState([]);
  const [customization, setCustomization] = useState(null);
  const [qr, setQr] = useState({ labels: null, sources: null });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [preview, setPreview] = useState(false);
  const sheetRef = useRef(null);

  const load = useCallback(async () => {
    if (!source) return;
    try {
      if (source.kind === "direct") {
        const [purchase, codes] = await Promise.all([
          api.get(`/direct-purchases/${source.id}`).then((res) => res.data?.data || {}),
          api.get("/barcodes", { params: { direct_purchase_id: source.id, per_page: 1000, limit: 1000 } }).then(listOf),
        ]);
        setLoaded({ title: purchase.purchase_no || purchase.invoice_no || `Purchase ${source.id}`, supplier: purchase.supplier?.name || purchase.supplier_name, items: directPurchaseItems(purchase) });
        setBarcodeRows(codes);
      } else {
        const [lr, entries, codes] = await Promise.all([
          api.get(`/transport-entries/${source.id}`).then((res) => res.data?.data || {}),
          api.get("/inventory-entries", { params: { transport_entry_id: source.id } }).then(listOf)
            .then((list) => Promise.all(list.map((entry) => api.get(`/inventory-entries/${entry.id}`).then((res) => res.data?.data || entry).catch(() => entry)))),
          api.get("/barcodes", { params: { transport_entry_id: source.id, per_page: 1000, limit: 1000 } }).then(listOf),
        ]);
        setLoaded({ title: `LR ${lr.lr_no || source.id}`, supplier: lr.supplier?.name || lr.supplier_name, items: lrItems(entries) });
        setBarcodeRows(codes);
      }
    } catch (err) {
      setError(apiError(err, "The goods could not be loaded. Try again."));
    }
  }, [source]);

  // load() sets state only after its requests answer, never during the effect itself.
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(() => { load(); }, [load]);
  useEffect(() => {
    if (!source) return undefined;
    let live = true;
    fetchWarehouseBarcodeCustomization(api, access?.store?.id).then((config) => live && setCustomization(config));
    return () => { live = false; };
  }, [source, access?.store?.id]);

  const items = useMemo(() => (loaded?.items || []).map((item) => ({ ...item, codes: barcodesFor(item, barcodeRows) })), [loaded, barcodeRows]);
  const pending = items.filter((item) => item.codes.length === 0 && item.qty > 0);
  // The labels are built ahead, so Print opens the print dialog straight from the tap (phones block a late popup).
  const labels = useMemo(() => (customization ? items.flatMap((item) => buildStickerLabels({ item, barcodeRows: item.codes, customization })) : []), [items, customization]);
  useEffect(() => {
    let live = true;
    buildLabelQrSources(labels).then((sources) => live && setQr({ labels, sources })).catch(() => live && setQr({ labels, sources: {} }));
    return () => { live = false; };
  }, [labels]);
  const qrSources = qr.labels === labels ? qr.sources : null;

  if (!source) return <SourceList onOpen={(next) => onNavigate?.("barcodes", next)} />;

  const generate = async () => {
    setError("");
    setMessage("");
    setBusy(true);
    try {
      const res = await api.post("/barcodes/generate", {
        ...(source.kind === "direct" ? { directPurchaseId: source.id } : { transportEntryId: source.id, companyId: access?.store?.id }),
        codeType: customization?.codeType || "barcode",
        items: pending.map(({ codes: _codes, ...item }) => item),
      });
      const made = res.data?.data?.created?.length || 0;
      // Marked done as the web Barcode page's Save does, so lists show the goods as labelled.
      await (source.kind === "direct"
        ? labelledPurchaseStatus(api, source.id).then((invoiceWorkflowStatus) => api.put(`/direct-purchases/${source.id}`, { invoiceWorkflowStatus }))
        : api.put(`/transport-entries/${source.id}`, { status: "barcode_generated" })).catch(() => {});
      setMessage(source.kind === "direct"
        ? `${made} barcodes are made, and the goods are in stock. Print the labels below.`
        : `${made} barcodes are made. Print the labels below.`);
      await load();
    } catch (err) {
      setError(apiError(err, "The barcodes could not be made. Try again."));
    } finally {
      setBusy(false);
    }
  };

  // The label sheet prints from a frame inside the app: phones block or mishandle print pop-up windows.
  const sheetHtml = preview && qrSources ? buildBarcodeSheetPreviewHtml({ labels, customization, storeName: access?.store?.name || "", qrSources }) : "";
  const print = () => {
    try {
      const frame = sheetRef.current?.contentWindow;
      frame.focus();
      frame.print();
    } catch {
      setError("The labels could not be printed from this phone. Print them from Barcode Search on the computer.");
    }
  };

  return (
    <Box sx={{ p: 2, pb: 12 }}>
      <Notice>{error}</Notice>
      <Notice tone="success">{message}</Notice>
      {!loaded ? <Typography sx={{ fontSize: 12, color: "#94a3b8" }}>Loading...</Typography> : (
        <>
          <Typography sx={{ fontSize: 15, fontWeight: 800, color: "#0f172a" }}>{loaded.title}</Typography>
          <Typography sx={{ fontSize: 12, color: "#64748b", mb: 1.5 }}>{loaded.supplier}</Typography>
          {items.length === 0 ? <Typography sx={{ fontSize: 12.5, color: "#64748b", mb: 1.5 }}>No goods are received on this LR yet. Add them in Inventory Entry first.</Typography> : null}
          {items.map((item) => (
            <Box key={item.sourceItemId} sx={{ display: "flex", alignItems: "center", gap: 1, border: "1px solid #e2e8f0", borderRadius: "14px", p: 1.25, mb: 1 }}>
              <Box sx={{ flex: 1, minWidth: 0 }}>
                <Typography sx={{ fontSize: 13, fontWeight: 700, color: "#0f172a" }}>{item.productName}{item.size ? ` · ${item.size}` : ""}</Typography>
                <Typography sx={{ fontSize: 11.5, color: "#64748b" }}>{item.qty} pcs · ₹ {item.finalPrice || item.sellingPrice}</Typography>
              </Box>
              {item.codes.length > 0 ? (
                <Box sx={{ display: "flex", alignItems: "center", gap: 0.5, color: "#047857", fontSize: 11.5, fontWeight: 700 }}><CheckCircle2 size={15} />{item.codes.length}</Box>
              ) : <Typography sx={{ fontSize: 11, fontWeight: 700, color: "#b45309" }}>No barcode</Typography>}
            </Box>
          ))}
          {pending.length > 0 ? (
            <Box sx={{ mt: 1.5 }}>
              <PrimaryButton busy={busy} disabled={!customization} onClick={generate}>
                Make {pending.reduce((sum, item) => sum + item.qty, 0)} barcodes
              </PrimaryButton>
            </Box>
          ) : null}
          {labels.length > 0 ? (
            <Box component="button" type="button" onClick={() => setPreview(true)} disabled={!qrSources}
              sx={{ display: "flex", alignItems: "center", justifyContent: "center", gap: 1, width: "100%", mt: 1, border: "1px solid #c7d2fe", bgcolor: "#fff", color: "#4f46e5", borderRadius: "14px", py: 1.25, fontWeight: 700, fontSize: 13 }}>
              <Printer size={17} /> Print {labels.length} labels
            </Box>
          ) : null}
          {labels.length > 0 ? (
            <Typography sx={{ fontSize: 11, color: "#94a3b8", mt: 1 }}>
              Printing opens your phone's print dialog. To print on the shop's label printer, use Barcode Search on the computer.
            </Typography>
          ) : null}
          {preview ? (
            <Box role="dialog" aria-label="Label preview" sx={{ position: "fixed", inset: 0, zIndex: 1300, bgcolor: "#fff", display: "flex", flexDirection: "column" }}>
              <Box sx={{ display: "flex", alignItems: "center", justifyContent: "space-between", p: 1.5, borderBottom: "1px solid #e2e8f0" }}>
                <Typography sx={{ fontSize: 15, fontWeight: 800, color: "#0f172a" }}>{labels.length} labels</Typography>
                <Box component="button" type="button" aria-label="Close preview" onClick={() => setPreview(false)} sx={{ border: 0, bgcolor: "transparent", p: 0.5 }}><X size={20} /></Box>
              </Box>
              <Box component="iframe" ref={sheetRef} title="Label sheet" srcDoc={sheetHtml} sx={{ flex: 1, border: 0, width: "100%", bgcolor: "#f8fafc" }} />
              <Box sx={{ p: 1.5, borderTop: "1px solid #e2e8f0" }}>
                <PrimaryButton onClick={print}><Box component="span" sx={{ display: "inline-flex", alignItems: "center", gap: 1 }}><Printer size={17} /> Print</Box></PrimaryButton>
              </Box>
            </Box>
          ) : null}
        </>
      )}
    </Box>
  );
}
