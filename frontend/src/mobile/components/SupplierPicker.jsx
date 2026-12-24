import React, { useEffect, useState } from "react";
import { Box, Typography } from "@mui/material";
import api from "@/shared/api/apiClient";
import { TextInput } from "./FormBits";

/** Search suppliers by name and pick one. Shows the picked supplier with a Change link. */
export default function SupplierPicker({ value, onChange }) {
  const [term, setTerm] = useState("");
  const [results, setResults] = useState([]);

  useEffect(() => {
    if (value) return undefined;
    const controller = new AbortController();
    const timer = setTimeout(() => {
      api.get("/suppliers", { params: { search: term.trim() || undefined, limit: 20, active_only: 1 }, signal: controller.signal })
        .then((res) => {
          const rows = res.data?.data;
          setResults(Array.isArray(rows) ? rows : rows?.data || []);
        })
        .catch(() => {});
    }, 300);
    return () => { clearTimeout(timer); controller.abort(); };
  }, [term, value]);

  if (value) {
    return (
      <Box sx={{ display: "flex", alignItems: "center", justifyContent: "space-between", bgcolor: "#eef2ff", borderRadius: "12px", p: 1.25 }}>
        <Typography sx={{ fontSize: 13, fontWeight: 700, color: "#312e81" }}>{value.name}</Typography>
        <Box component="button" type="button" onClick={() => onChange(null)} sx={{ border: 0, bgcolor: "transparent", color: "#4f46e5", fontWeight: 700, fontSize: 12 }}>Change</Box>
      </Box>
    );
  }
  return (
    <Box>
      <TextInput value={term} onChange={setTerm} placeholder="Search supplier" aria-label="Search supplier" />
      <Box sx={{ mt: 0.5, maxHeight: 200, overflowY: "auto" }}>
        {results.map((supplier) => (
          <Box key={supplier.id} component="button" type="button" onClick={() => onChange(supplier)}
            sx={{ display: "block", width: "100%", textAlign: "left", border: 0, borderBottom: "1px solid #f1f5f9", bgcolor: "transparent", p: 1.1, fontSize: 13, color: "#0f172a", cursor: "pointer" }}>
            {supplier.name}{supplier.gstin ? <Box component="span" sx={{ color: "#94a3b8", fontSize: 11 }}> · {supplier.gstin}</Box> : null}
          </Box>
        ))}
      </Box>
    </Box>
  );
}
