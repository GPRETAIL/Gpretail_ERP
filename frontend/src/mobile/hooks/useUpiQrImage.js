import { useEffect, useState } from "react";
import QRCode from "qrcode";

/** A payment QR drawn on the phone (a data: image), so the UPI ID and amount never leave the device. */
export default function useUpiQrImage(text) {
  const [image, setImage] = useState({ text: "", src: "" });
  useEffect(() => {
    if (!text) return undefined;
    let cancelled = false;
    QRCode.toDataURL(text, { margin: 1, width: 360, errorCorrectionLevel: "M" })
      .then((src) => { if (!cancelled) setImage({ text, src }); })
      .catch(() => { if (!cancelled) setImage({ text, src: "" }); });
    return () => { cancelled = true; };
  }, [text]);
  return text && image.text === text ? image.src : "";
}
