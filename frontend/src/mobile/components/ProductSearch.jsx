import React, { useEffect, useState } from "react";
import { Box, Typography } from "@mui/material";
import { Search } from "lucide-react";
import api from "@/shared/api/apiClient";

const taxRateOf = (product) => Number(product?.tax?.rate ?? product?.salesTax?.rate ?? 0);

/** Search this store's products by name, code or barcode and pick one. */
export default function ProductSearch({ onPick, placeholder = "Search product by name or code", initial = "" }) {
  const [term, setTerm] = useState(initial);
  const [results, setResults] = useState([]);
  const [searching, setSearching] = useState(false);

  useEffect(() => {
    const query = term.trim();
    if (query.length < 2) return undefined;
    const controller = new AbortController();
    const timer = setTimeout(() => {
      setSearching(true);
      api.get("/products", { params: { mode: "dropdown", search: query, limit: 15 }, signal: controller.signal })
        .then((res) => setResults(Array.isArray(res.data?.data) ? res.data.data : []))
        .catch(() => {})
        .finally(() => setSearching(false));
    }, 300);
    return () => { clearTimeout(timer); controller.abort(); };
  }, [term]);

  // A term under two letters shows nothing, without clearing results from an effect.
  const shown = term.trim().length >= 2 ? results : [];

  return (
    <Box sx={{ position: "relative" }}>
      <Box className="vx-search-input-wrap">
        <Search size={16} color="#94a3b8" />
        <Box component="input" type="text" value={term} placeholder={placeholder} aria-label="Search product" onChange={(e) => setTerm(e.target.value)} />
      </Box>
      {searching ? <Typography sx={{ fontSize: 11, color: "#94a3b8", mt: 0.5 }}>Searching...</Typography> : null}
      {shown.length > 0 && (
        <Box sx={{ mt: 0.5, border: "1px solid #e2e8f0", borderRadius: "12px", bgcolor: "#fff", maxHeight: 240, overflowY: "auto" }}>
          {shown.map((product) => (
            <Box key={product.id} component="button" type="button"
              onClick={() => { onPick({ ...product, taxRate: taxRateOf(product) }); setTerm(""); setResults([]); }}
              sx={{ display: "block", width: "100%", textAlign: "left", border: 0, borderBottom: "1px solid #f1f5f9", bgcolor: "transparent", p: 1.25, cursor: "pointer" }}>
              <Typography sx={{ fontSize: 13, fontWeight: 700, color: "#0f172a" }}>{product.name}</Typography>
              <Typography sx={{ fontSize: 11, color: "#64748b" }}>
                {[product.code, product.selling_price ? `₹${Number(product.selling_price).toFixed(2)}` : null, taxRateOf(product) ? `GST ${taxRateOf(product)}%` : null].filter(Boolean).join(" · ")}
              </Typography>
            </Box>
          ))}
        </Box>
      )}
    </Box>
  );
}
