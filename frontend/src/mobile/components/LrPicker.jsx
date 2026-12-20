import React, { useEffect, useState } from "react";
import { Box, Typography } from "@mui/material";
import { Truck } from "lucide-react";
import api from "@/shared/api/apiClient";
import { TextInput } from "./FormBits";

const lrLabel = (entry) => [entry?.lr_no ? `LR ${entry.lr_no}` : "LR", entry?.supplier?.name || entry?.supplier_name].filter(Boolean).join(" · ");

/** Picks an LR entry of this store: the latest ones, or a search by LR number or transport. */
export default function LrPicker({ value, onChange }) {
  const [term, setTerm] = useState("");
  const [results, setResults] = useState([]);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (value) return undefined;
    const controller = new AbortController();
    const timer = setTimeout(() => {
      setLoading(true);
      api.get("/transport-entries", { params: { search: term.trim() || undefined, per_page: 15, limit: 15 }, signal: controller.signal })
        .then((res) => {
          const rows = res.data?.data;
          setResults(Array.isArray(rows) ? rows : rows?.data || []);
        })
        .catch(() => {})
        .finally(() => setLoading(false));
    }, 300);
    return () => { clearTimeout(timer); controller.abort(); };
  }, [term, value]);

  if (value) {
    return (
      <Box sx={{ display: "flex", alignItems: "center", gap: 1, bgcolor: "#eef2ff", borderRadius: "12px", p: 1.25 }}>
        <Truck size={18} color="#4f46e5" />
        <Box sx={{ flex: 1, minWidth: 0 }}>
          <Typography sx={{ fontSize: 13, fontWeight: 700, color: "#1e293b" }}>{lrLabel(value)}</Typography>
          <Typography sx={{ fontSize: 11, color: "#64748b" }}>{[value.lr_date?.slice(0, 10), value.transport?.name].filter(Boolean).join(" · ")}</Typography>
        </Box>
        <Box component="button" type="button" onClick={() => onChange(null)} sx={{ border: 0, bgcolor: "transparent", color: "#4f46e5", fontWeight: 700, fontSize: 12 }}>Change</Box>
      </Box>
    );
  }
  return (
    <Box>
      <TextInput value={term} onChange={setTerm} placeholder="Search LR number or transport" aria-label="Search LR" />
      <Box sx={{ mt: 0.75, border: "1px solid #e2e8f0", borderRadius: "12px", maxHeight: 230, overflowY: "auto" }}>
        {results.map((entry) => (
          <Box key={entry.id} component="button" type="button" onClick={() => onChange(entry)}
            sx={{ display: "block", width: "100%", textAlign: "left", border: 0, borderBottom: "1px solid #f1f5f9", bgcolor: "#fff", px: 1.25, py: 1 }}>
            <Typography sx={{ fontSize: 13, fontWeight: 700, color: "#1e293b" }}>{lrLabel(entry)}</Typography>
            <Typography sx={{ fontSize: 11, color: "#64748b" }}>{[entry.lr_date?.slice(0, 10), entry.transport?.name].filter(Boolean).join(" · ")}</Typography>
          </Box>
        ))}
        {!loading && results.length === 0 ? <Typography sx={{ fontSize: 12, color: "#94a3b8", p: 1.25 }}>No LR entries found. Add the LR first.</Typography> : null}
      </Box>
    </Box>
  );
}
