import { useEffect, useRef, useState } from "react";
import { useParams } from "react-router-dom";
import { Alert, Box, Button, CircularProgress, Stack, Typography } from "@mui/material";
import { Camera, CheckCircle2, ImageUp, Send } from "lucide-react";
import BillPhotos from "@/shared/components/BillPhotos";
import { MAX_BILL_PHOTOS } from "@/shared/utils/invoiceLines";
import { shrinkPhoto } from "@/shared/utils/shrinkPhoto";

/**
 * AI Purchase Invoice > Upload from phone, the phone side. Opened from the QR code on the computer; no sign-in
 * (the one-time link is the permission). Sends the photos (both sides, several sheets) or PDF of one bill.
 */
export default function PhoneUpload() {
  const { token } = useParams();
  const [info, setInfo] = useState(null);
  const [error, setError] = useState("");
  const [files, setFiles] = useState([]);
  const [sending, setSending] = useState(false);
  const [sent, setSent] = useState(false);
  const cameraRef = useRef(null);
  const pickerRef = useRef(null);

  useEffect(() => {
    let alive = true;
    fetch(`/api/phone-upload/${encodeURIComponent(token)}`, { headers: { Accept: "application/json" } })
      .then(async (res) => {
        const body = await res.json().catch(() => ({}));
        if (!alive) return;
        if (res.ok) setInfo(body.data || {});
        else setError(body.message || "This link is not valid any more.");
      })
      .catch(() => alive && setError("Cannot reach the server. Is this phone on the store's Wi-Fi?"));
    return () => { alive = false; };
  }, [token]);

  const add = async (event) => {
    const picked = [...(event.target.files || [])];
    event.target.value = "";
    if (!picked.length) return;
    setError(files.length + picked.length > MAX_BILL_PHOTOS ? `Up to ${MAX_BILL_PHOTOS} photos of one bill can be sent. The first ${MAX_BILL_PHOTOS} are kept.` : "");
    setSent(false);
    const ready = await Promise.all(picked.map(shrinkPhoto));
    setFiles((prev) => [...prev, ...ready].slice(0, MAX_BILL_PHOTOS));
  };

  const send = async () => {
    if (!files.length || sending) return;
    setSending(true);
    setError("");
    try {
      const form = new FormData();
      files.forEach((file) => form.append("files[]", file));
      const res = await fetch(`/api/phone-upload/${encodeURIComponent(token)}`, { method: "POST", body: form, headers: { Accept: "application/json" } });
      const body = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(Object.values(body.errors || {})[0]?.[0] || body.message || "Could not send the invoice.");
      setSent(true);
    } catch (err) {
      setError(err.message || "Could not send the invoice.");
    } finally {
      setSending(false);
    }
  };

  const full = files.length >= MAX_BILL_PHOTOS;
  return (
    <Box sx={{ minHeight: "100dvh", bgcolor: "background.default", color: "text.primary", p: 2, display: "flex", justifyContent: "center" }}>
      <Stack spacing={2} sx={{ width: "100%", maxWidth: 440, pt: 2 }}>
        <Box>
          <Typography component="h1" sx={{ fontSize: 20, fontWeight: 700 }}>Send invoice to the computer</Typography>
          {info && (
            <Typography sx={{ fontSize: 13, color: "text.secondary", mt: 0.5 }}>
              AI Purchase Invoice{info.store ? ` · ${info.store}` : ""}{info.user ? ` · ${info.user}` : ""}
            </Typography>
          )}
        </Box>

        {!info && !error && <Stack direction="row" spacing={1} sx={{ alignItems: "center" }}><CircularProgress size={18} /><span>Checking the link…</span></Stack>}
        {error && <Alert severity="error">{error}</Alert>}

        {info && sent && (
          <Alert icon={<CheckCircle2 size={20} />} severity="success">
            Sent. The invoice is on the computer now and is being read there. You can close this page.
          </Alert>
        )}

        {info && (
          <>
            <input ref={cameraRef} type="file" accept="image/*" capture="environment" hidden onChange={add} />
            <input ref={pickerRef} type="file" accept="image/*,application/pdf" multiple hidden onChange={add} />
            <Button size="large" variant={files.length ? "outlined" : "contained"} startIcon={<Camera size={20} />} disabled={full} onClick={() => cameraRef.current?.click()} sx={{ py: 1.5 }}>
              {files.length ? "Photograph the next page" : "Take photo of invoice"}
            </Button>
            <Button size="large" variant="outlined" startIcon={<ImageUp size={20} />} disabled={full} onClick={() => pickerRef.current?.click()} sx={{ py: 1.5 }}>
              Choose photos or PDF
            </Button>
            <Typography sx={{ fontSize: 12, color: "text.secondary" }}>
              Lay the invoice flat in good light, with all four corners in the photo. If it has a second side or more pages, photograph each one before you send.
            </Typography>

            {files.length > 0 && (
              <Box sx={{ border: 1, borderColor: "divider", borderRadius: 2, p: 1.5 }}>
                <BillPhotos files={files} onRemove={(i) => { setSent(false); setFiles((prev) => prev.filter((_, n) => n !== i)); }} />
                <Typography sx={{ fontSize: 12, color: "text.secondary", mt: 1 }}>
                  {files.length} {files.length === 1 ? "page" : "pages"} · {(files.reduce((sum, f) => sum + f.size, 0) / 1024 / 1024).toFixed(1)} MB
                </Typography>
                <Button fullWidth size="large" variant="contained" color="success" disabled={sending} onClick={send} sx={{ mt: 1.5, py: 1.5 }}
                  startIcon={sending ? <CircularProgress size={18} color="inherit" /> : <Send size={20} />}>
                  {sending ? "Sending…" : sent ? "Send again (replace)" : "Send to computer"}
                </Button>
              </Box>
            )}
          </>
        )}
      </Stack>
    </Box>
  );
}
