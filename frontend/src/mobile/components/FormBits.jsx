import React from "react";
import { Box, Typography } from "@mui/material";

// Small form pieces shared by the mobile create screens (product, purchase, invoice scan, business profile).
const inputSx = { width: "100%", bgcolor: "#f8fafc", border: "1px solid #e2e8f0", borderRadius: "12px", p: 1.25, fontSize: 13, color: "#1e293b", outline: "none", boxSizing: "border-box" };

export function Field({ label, required, hint, children }) {
  return (
    <Box component="label" sx={{ display: "block", mb: 1.25 }}>
      <Typography component="span" sx={{ fontSize: 12, fontWeight: 600, color: "#334155", display: "block", mb: 0.5 }}>
        {label}{required ? <Box component="span" sx={{ color: "#dc2626" }}> *</Box> : null}
      </Typography>
      {children}
      {hint ? <Typography component="span" sx={{ fontSize: 10.5, color: "#94a3b8", display: "block", mt: 0.25 }}>{hint}</Typography> : null}
    </Box>
  );
}

export function TextInput({ value, onChange, ...props }) {
  return <Box component="input" value={value ?? ""} onChange={(e) => onChange(e.target.value)} sx={inputSx} {...props} />;
}

export function SelectInput({ value, onChange, children, ...props }) {
  return (
    <Box component="select" value={value ?? ""} onChange={(e) => onChange(e.target.value)} sx={{ ...inputSx, fontWeight: 600 }} {...props}>
      {children}
    </Box>
  );
}

export function PrimaryButton({ children, busy, disabled, ...props }) {
  return (
    <Box component="button" type="button" disabled={busy || disabled}
      sx={{ width: "100%", border: 0, borderRadius: "14px", py: 1.5, fontSize: 14, fontWeight: 800, color: "#fff", bgcolor: busy || disabled ? "#a5b4fc" : "#4f46e5", cursor: busy || disabled ? "default" : "pointer" }}
      {...props}>
      {busy ? "Please wait..." : children}
    </Box>
  );
}

export function Notice({ tone = "error", children }) {
  if (!children) return null;
  const colors = tone === "error" ? { bg: "#fef2f2", fg: "#b91c1c" } : { bg: "#ecfdf5", fg: "#047857" };
  return <Box role={tone === "error" ? "alert" : "status"} sx={{ bgcolor: colors.bg, color: colors.fg, borderRadius: "12px", p: 1.25, fontSize: 12.5, fontWeight: 600, mb: 1.25 }}>{children}</Box>;
}
