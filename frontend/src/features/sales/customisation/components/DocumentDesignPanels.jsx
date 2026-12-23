import { Box, Button, Checkbox, FormControlLabel, Slider, Stack, TextField, Typography } from "@mui/material";
import { Check } from "lucide-react";
import { TYPE } from "@/shared/theme/typeScale";
import { DOCUMENT_COLUMNS, MARGIN_LIMITS, TEMPLATE_COLORS, TERMS_MAX_LENGTH } from "@/features/printing/utils/documentDesign";
import { ACCENT_COLOR_PALETTES, BANK_FIELDS, DESIGN_PANELS, DOCUMENT_TEMPLATE_CHOICES, FOOTER_CHOICES, HEADER_CHOICES } from "../utils/printFormatDefaults";

const Heading = ({ children }) => (
  <Typography component="h3" sx={{ fontSize: TYPE.label, fontWeight: 700, color: "text.secondary", textTransform: "uppercase", letterSpacing: "0.05em" }}>{children}</Typography>
);
const Hint = ({ children }) => <Typography sx={{ fontSize: TYPE.small, color: "text.secondary" }}>{children}</Typography>;
const Toggle = ({ label, ...props }) => (
  <FormControlLabel sx={{ m: 0, gap: 0.75, "& .MuiFormControlLabel-label": { fontSize: TYPE.small } }} control={<Checkbox size="small" sx={{ p: 0.25 }} {...props} />} label={label} />
);
const Field = (props) => <TextField size="small" fullWidth slotProps={{ inputLabel: { shrink: true } }} {...props} />;

/** The options of one designer panel. `set(group, patch)` changes a group; `set(null, patch)` changes the design itself. */
export default function DocumentDesignPanel({ panel, design, set }) {
  const toggles = (group, choices) => (
    <Stack sx={{ alignItems: "flex-start" }}>
      {choices.map(({ key, label }) => <Toggle key={key} label={label} checked={design[group][key]} onChange={(e) => set(group, { [key]: e.target.checked })} />)}
    </Stack>
  );

  if (panel === "template") {
    return <Stack spacing={1}>
      {DOCUMENT_TEMPLATE_CHOICES.map((choice) => {
        const selected = design.template === choice.id;
        return <Box key={choice.id} component="button" type="button" aria-pressed={selected} onClick={() => set(null, { template: choice.id })}
          sx={{ textAlign: "left", font: "inherit", color: "text.primary", p: 1.25, borderRadius: "8px", border: "1px solid", borderColor: selected ? "primary.main" : "divider", bgcolor: selected ? "action.selected" : "background.paper", cursor: "pointer", "&:hover": { borderColor: "primary.main" } }}>
          <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "center" }}>
            <Typography component="span" sx={{ fontSize: TYPE.small, fontWeight: 700 }}>{choice.name}</Typography>
            {selected && <Check size={14} aria-hidden="true" />}
          </Stack>
          <Hint>{choice.description}</Hint>
        </Box>;
      })}
    </Stack>;
  }

  if (panel === "customise") {
    const ownColor = TEMPLATE_COLORS[design.template];
    return <Stack spacing={2.5}>
      <Stack spacing={1}>
        <Heading>Colour</Heading>
        {ownColor || design.template === "classic" ? <Hint>This template has its own colour.</Hint> : <Stack direction="row" useFlexGap spacing={1} sx={{ flexWrap: "wrap", alignItems: "center" }}>
          {ACCENT_COLOR_PALETTES.map(({ name, hex }) => (
            <Box key={hex} component="button" type="button" title={name} aria-label={name} aria-pressed={design.accentColor === hex} onClick={() => set(null, { accentColor: hex })}
              sx={{ width: 26, height: 26, p: 0, borderRadius: "50%", border: 0, cursor: "pointer", display: "grid", placeItems: "center", bgcolor: hex, outline: design.accentColor === hex ? "2px solid" : "none", outlineColor: "primary.main", outlineOffset: 2 }}>
              {design.accentColor === hex && <Check size={12} color="#ffffff" />}
            </Box>
          ))}
          <Box component="input" type="color" aria-label="Another colour" value={design.accentColor} onChange={(e) => set(null, { accentColor: e.target.value })} sx={{ width: 32, height: 26, p: 0, border: 0, bgcolor: "transparent", cursor: "pointer" }} />
        </Stack>}
      </Stack>
      <Stack spacing={1}>
        <Heading>Page Margins (mm)</Heading>
        <Box sx={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 1.5, pt: 0.5 }}>
          {[["top", "Top"], ["bottom", "Bottom"], ["left", "Left"], ["right", "Right"]].map(([side, label]) => (
            <Field key={side} label={label} type="number" value={design.margins[side]} onChange={(e) => set("margins", { [side]: e.target.value })}
              slotProps={{ inputLabel: { shrink: true }, htmlInput: MARGIN_LIMITS }} />
          ))}
        </Box>
        <Hint>From {MARGIN_LIMITS.min} to {MARGIN_LIMITS.max} mm. For pre-printed letterhead paper, make the top margin larger.</Hint>
      </Stack>
      <Stack spacing={1}>
        <Heading>Watermark</Heading>
        <Toggle label="Print a watermark on every page" checked={design.watermark.enabled} onChange={(e) => set("watermark", { enabled: e.target.checked })} />
        {design.watermark.enabled && <>
          <Field label="Watermark text" value={design.watermark.text} onChange={(e) => set("watermark", { text: e.target.value })} slotProps={{ inputLabel: { shrink: true }, htmlInput: { maxLength: 40 } }} />
          <Hint>Darkness: {design.watermark.opacity}%</Hint>
          <Slider size="small" min={5} max={40} value={design.watermark.opacity} aria-label="Watermark darkness" onChange={(_, opacity) => set("watermark", { opacity })} />
        </>}
      </Stack>
    </Stack>;
  }

  if (panel === "header") {
    return <Stack spacing={1}>
      <Heading>Store Details</Heading>
      {toggles("header", HEADER_CHOICES)}
      <Hint>The store name and address always print. A detail that is empty in Store Master is left out.</Hint>
    </Stack>;
  }

  if (panel === "table") {
    return <Stack spacing={1}>
      <Heading>Item Table Columns</Heading>
      <Stack sx={{ alignItems: "flex-start" }}>
        {DOCUMENT_COLUMNS.map(({ id, label, required }) => (
          <Toggle key={id} label={label} disabled={required} checked={required || design.columns[id]} onChange={(e) => set("columns", { [id]: e.target.checked })} />
        ))}
      </Stack>
      <Hint>Item and Amount always print. The code, HSN, discount and GST columns are left out when no item on the document has one.</Hint>
    </Stack>;
  }

  return <Stack spacing={2.5}>
    <Stack spacing={1}><Heading>Below the Items</Heading>{toggles("footer", FOOTER_CHOICES)}</Stack>
    <Stack spacing={1.5}>
      <Toggle label="Bank Details" checked={design.footer.showBankDetails} onChange={(e) => set("footer", { showBankDetails: e.target.checked })} />
      {design.footer.showBankDetails && BANK_FIELDS.map(({ key, label }) => (
        <Field key={key} label={label} value={design.footer.bankDetails[key]} slotProps={{ inputLabel: { shrink: true }, htmlInput: { maxLength: 100 } }}
          onChange={(e) => set("footer", { bankDetails: { ...design.footer.bankDetails, [key]: e.target.value } })} />
      ))}
    </Stack>
    <Stack spacing={1.5}>
      <Toggle label="Terms and Conditions" checked={design.footer.showTerms} onChange={(e) => set("footer", { showTerms: e.target.checked })} />
      {design.footer.showTerms && <Field label="Terms" multiline minRows={4} placeholder="Nothing prints until you type your terms" value={design.footer.termsText}
        slotProps={{ inputLabel: { shrink: true }, htmlInput: { maxLength: TERMS_MAX_LENGTH } }} onChange={(e) => set("footer", { termsText: e.target.value })} />}
    </Stack>
  </Stack>;
}

/** The panel with its title and Back button. */
export const DesignDrawer = ({ panel, onClose, children }) => (
  <Stack sx={{ width: 330, flexShrink: 0, minHeight: 0, borderRight: 1, borderColor: "divider", bgcolor: "background.paper" }}>
    <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between", px: 2, py: 1, borderBottom: 1, borderColor: "divider" }}>
      <Typography component="h2" sx={{ fontSize: 13, fontWeight: 700 }}>{DESIGN_PANELS.find(({ id }) => id === panel)?.label}</Typography>
      <Button size="small" onClick={onClose}>Back</Button>
    </Stack>
    <Box sx={{ flex: 1, minHeight: 0, overflowY: "auto", p: 2 }}>{children}</Box>
  </Stack>
);
