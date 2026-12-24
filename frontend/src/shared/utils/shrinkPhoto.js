// Photos above this are scaled down before sending: faster on mobile data, and still sharp enough to read small print.
const SHRINK_ABOVE_BYTES = 3 * 1024 * 1024;
const MAX_SIDE = 3072; // The server reads no more than this (InvoiceImage::MAX_SIDE).

/** The photo, made smaller when it is large. A PDF, or a photo the browser cannot open, is returned as it is. */
export const shrinkPhoto = (file) => new Promise((resolve) => {
  if (!file.type.startsWith("image/") || file.size <= SHRINK_ABOVE_BYTES) return resolve(file);
  const url = URL.createObjectURL(file);
  const img = new Image();
  img.onload = () => {
    const scale = Math.min(1, MAX_SIDE / Math.max(img.width, img.height));
    const canvas = Object.assign(document.createElement("canvas"), { width: Math.round(img.width * scale), height: Math.round(img.height * scale) });
    canvas.getContext("2d").drawImage(img, 0, 0, canvas.width, canvas.height);
    URL.revokeObjectURL(url);
    canvas.toBlob((blob) => resolve(blob ? new File([blob], file.name.replace(/\.\w+$/, "") + ".jpg", { type: "image/jpeg" }) : file), "image/jpeg", 0.9);
  };
  img.onerror = () => { URL.revokeObjectURL(url); resolve(file); };
  img.src = url;
});
