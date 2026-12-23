import { useEffect, useRef, useState } from "react";
import { Alert, Box } from "@mui/material";

/** The phone's camera as a scanner. It stays open between scans; the same code again counts after a short pause. */
export default function CameraScan({ onCode }) {
  const video = useRef(null);
  const latest = useRef(onCode);
  const [error, setError] = useState("");
  useEffect(() => { latest.current = onCode; });
  useEffect(() => {
    let open = true;
    let controls = null;
    let last = { code: "", at: 0 };
    const start = async () => {
      const { BrowserMultiFormatReader } = await import("@zxing/browser");
      if (!open) return;
      const reader = new BrowserMultiFormatReader(undefined, { delayBetweenScanAttempts: 120 });
      controls = await reader.decodeFromConstraints({ video: { facingMode: { ideal: "environment" } }, audio: false }, video.current, (result) => {
        const code = result?.getText?.();
        if (!open || !code) return;
        const now = Date.now();
        if (code === last.code && now - last.at < 2000) { last.at = now; return; }
        last = { code, at: now };
        latest.current(code);
      });
      if (!open) controls.stop();
    };
    start().catch(() => { if (open) setError("The camera could not be opened. Allow camera access for this site, or type the code."); });
    return () => { open = false; controls?.stop(); };
  }, []);
  if (error) return <Alert severity="warning">{error}</Alert>;
  return <Box component="video" ref={video} muted playsInline aria-label="Camera view" sx={{ width: "100%", maxHeight: 220, objectFit: "cover", borderRadius: 2, bgcolor: "common.black" }} />;
}
