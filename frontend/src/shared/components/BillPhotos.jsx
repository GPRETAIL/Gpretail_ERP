import { useCallback } from "react";
import { Box, IconButton } from "@mui/material";
import { FileText, X } from "lucide-react";

function Thumb({ file, number, selected, onSelect, onRemove }) {
  const isImage = file.type.startsWith("image/");
  // The address is made when the picture is put on the page, so it is never one already given back.
  const showIn = useCallback((img) => {
    if (!img) return undefined;
    const url = URL.createObjectURL(file);
    img.src = url;
    return () => URL.revokeObjectURL(url);
  }, [file]);

  return (
    <Box sx={{ position: "relative", width: 76 }}>
      <Box component="button" type="button" onClick={onSelect} disabled={!onSelect} aria-label={`Photo ${number}: ${file.name}`} aria-pressed={onSelect ? selected : undefined}
        sx={{ display: "flex", alignItems: "center", justifyContent: "center", width: 76, height: 92, p: 0, overflow: "hidden", borderRadius: "8px", bgcolor: "action.hover",
          color: "text.secondary", border: "2px solid", borderColor: selected ? "primary.main" : "divider", cursor: onSelect ? "pointer" : "default" }}>
        {isImage ? <Box component="img" ref={showIn} alt="" sx={{ width: "100%", height: "100%", objectFit: "cover" }} /> : <FileText size={26} />}
      </Box>
      <Box component="span" sx={{ position: "absolute", left: 4, bottom: 4, px: 0.75, borderRadius: "6px", bgcolor: "rgba(15,23,42,.75)", color: "#fff", fontSize: 11, fontWeight: 700 }}>{number}</Box>
      {onRemove && (
        <IconButton size="small" onClick={onRemove} aria-label={`Remove photo ${number}`}
          sx={{ position: "absolute", top: -8, right: -8, p: 0.4, bgcolor: "background.paper", border: "1px solid", borderColor: "divider", "&:hover": { bgcolor: "action.selected" } }}>
          <X size={13} />
        </IconButton>
      )}
    </Box>
  );
}

/** The photos (or PDFs) of one bill in the order they are read, each with a remove button. */
export default function BillPhotos({ files, selected = -1, onSelect, onRemove }) {
  return (
    <Box sx={{ display: "flex", flexWrap: "wrap", gap: 1.5, pt: 1 }}>
      {files.map((file, i) => (
        <Thumb key={`${file.name}-${file.size}-${file.lastModified}-${i}`} file={file} number={i + 1} selected={i === selected}
          onSelect={onSelect ? () => onSelect(i) : undefined} onRemove={onRemove ? () => onRemove(i) : undefined} />
      ))}
    </Box>
  );
}
