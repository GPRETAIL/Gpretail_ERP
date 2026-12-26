import { useId } from "react";
import { Box } from "@mui/material";
import AsyncSearchSelect from "./AsyncSearchSelect";
import { FIELD_FONT_SIZE, fieldBaseSx, focusRingSx } from "@/shared/theme/formControlSizes";

const TextInput = ({
  label,
  name,
  required = false,
  type = "text",
  value,
  onChange,
  placeholder = "",
  disabled = false,
  hint = "",
}) => {
  const input = (
    <Box
      component="input"
      type={type}
      name={name}
      value={value}
      onChange={onChange}
      placeholder={placeholder}
      disabled={disabled}
      sx={{ flex: 1, ...fieldBaseSx(disabled) }}
    />
  );
  return (
    <Box sx={{ display: "flex", alignItems: hint ? "flex-start" : "center" }}>
      <Box component="label" sx={{ width: "40%", flexShrink: 0, fontSize: FIELD_FONT_SIZE, fontWeight: 500, color: "text.secondary", textAlign: "right", pr: 1.5, pt: hint ? 0.75 : 0 }}>
        {required && <Box component="span" sx={{ color: "error.main", mr: 0.5 }}>*</Box>} {label}
      </Box>
      {hint ? (
        <Box sx={{ flex: 1, minWidth: 0, display: "flex", flexDirection: "column", gap: 0.5 }}>
          {input}
          <Box component="span" sx={{ fontSize: 12, color: "text.secondary", lineHeight: 1.4 }}>{hint}</Box>
        </Box>
      ) : input}
    </Box>
  );
};
const SelectInput = ({
  label,
  name,
  required = false,
  options = [],
  value,
  onChange,
  disabled = false,
}) => (
  <Box sx={{ display: "flex", alignItems: "center" }}>
    <Box component="label" sx={{ width: "40%", flexShrink: 0, fontSize: FIELD_FONT_SIZE, fontWeight: 500, color: "text.secondary", textAlign: "right", pr: 1.5 }}>
      {required && <Box component="span" sx={{ color: "error.main", mr: 0.5 }}>*</Box>} {label}
    </Box>
    <Box
      component="select"
      name={name}
      value={value}
      onChange={onChange}
      disabled={disabled}
      sx={{ flex: 1, ...fieldBaseSx(disabled) }}
    >
      <option value="">Select {label}</option>
      {(options || []).map((option, index) => (
        <option key={index} value={option.value || option.label}>
          {option.label}
        </option>
      ))}
    </Box>
  </Box>
);
const CheckboxInput = ({
  label,
  name,
  checked,
  onChange,
  disabled = false,
}) => {
  const id = useId(); // Clicking the words ticks the box too.
  return (
  <Box sx={{ display: "flex", alignItems: "center" }}>
    <Box component="label" htmlFor={id} sx={{ width: "40%", flexShrink: 0, fontSize: FIELD_FONT_SIZE, fontWeight: 500, color: "text.secondary", textAlign: "right", pr: 1.5 }}>
      {label}
    </Box>
    <Box
      component="input"
      id={id}
      type="checkbox"
      name={name}
      checked={checked}
      disabled={disabled}
      onChange={onChange}
      sx={{
        width: 14, height: 14, accentColor: "#2563eb", borderColor: "divider", borderRadius: "2px",
        cursor: disabled ? "not-allowed" : "auto", opacity: disabled ? 0.7 : 1, ...focusRingSx,
      }}
    />
  </Box>
  );
};

const TextareaInput = ({
  label,
  name,
  required = false,
  value,
  onChange,
  rows = 3,
  disabled = false,
}) => (
  <Box sx={{ display: "flex", alignItems: "flex-start" }}>
    <Box component="label" sx={{ width: "40%", flexShrink: 0, fontSize: FIELD_FONT_SIZE, fontWeight: 500, color: "text.secondary", textAlign: "right", pr: 1.5, pt: 1 }}>
      {required && <Box component="span" sx={{ color: "error.main", mr: 0.5 }}>*</Box>} {label}
    </Box>
    <Box
      component="textarea"
      name={name}
      value={value}
      onChange={onChange}
      rows={rows}
      disabled={disabled}
      sx={{ flex: 1, ...fieldBaseSx(disabled), height: "auto", py: 0.75, resize: "vertical", fontFamily: "inherit" }}
    />
  </Box>
);

const CheckboxSelectInput = ({
  label,
  checkName,
  checkValue,
  selectName,
  selectValue,
  options = [],
  onChange,
  disabled = false,
}) => (
  <Box sx={{ display: "flex", alignItems: "center" }}>
    <Box component="label" sx={{ width: "40%", flexShrink: 0, fontSize: FIELD_FONT_SIZE, fontWeight: 500, color: "text.secondary", textAlign: "right", pr: 1.5 }}>
      {label}
    </Box>
    <Box sx={{ flex: 1, minWidth: 0, display: "flex", alignItems: "center", gap: 1.5 }}>
      <Box
        component="input"
        type="checkbox"
        name={checkName}
        checked={checkValue}
        onChange={onChange}
        disabled={disabled}
        sx={{
          width: 14, height: 14, accentColor: "#2563eb", borderColor: "divider", borderRadius: "2px",
          cursor: disabled ? "not-allowed" : "auto", opacity: disabled ? 0.7 : 1, ...focusRingSx,
        }}
      />

      <Box
        component="select"
        name={selectName}
        value={selectValue}
        onChange={onChange}
        disabled={!checkValue || disabled}
        sx={{ flex: 1, ...fieldBaseSx(!checkValue || disabled) }}
      >
        <option value="">Select</option>
        {options.map((option, index) => (
          <option key={index} value={option.value || option.label}>
            {option.label}
          </option>
        ))}
      </Box>
    </Box>
  </Box>
);
const DualTextInput = ({
  label,
  name1,
  value1,
  name2,
  value2,
  onChange,
  disabled = false,
}) => (
  <Box sx={{ display: "flex", alignItems: "center" }}>
    <Box component="label" sx={{ width: "40%", flexShrink: 0, fontSize: FIELD_FONT_SIZE, fontWeight: 500, color: "text.secondary", textAlign: "right", pr: 1.5 }}>
      {label}
    </Box>
    <Box sx={{ flex: 1, minWidth: 0, display: "flex", alignItems: "center", gap: 1 }}>
      <Box
        component="input"
        type="number"
        name={name1}
        value={value1}
        onChange={onChange}
        placeholder="Min"
        disabled={disabled}
        sx={{ width: "50%", ...fieldBaseSx(disabled) }}
      />
      <Box
        component="input"
        type="number"
        name={name2}
        value={value2}
        onChange={onChange}
        placeholder="Max"
        disabled={disabled}
        sx={{ width: "50%", ...fieldBaseSx(disabled) }}
      />
    </Box>
  </Box>
);

// A select paired with a value input on one row (e.g. Product's Discount Mode + amount). Omit
// `label` to use it inline, e.g. inside a table row that already has column headers.
const SelectTextInput = ({
  label,
  selectName,
  selectValue,
  options = [],
  placeholder,
  inputName,
  inputValue,
  inputType = "number",
  inputPlaceholder = "",
  onChange,
  disabled = false,
}) => (
  <Box sx={{ display: "flex", alignItems: "center", flex: label ? undefined : 1 }}>
    {label && (
      <Box component="label" sx={{ width: "40%", flexShrink: 0, fontSize: FIELD_FONT_SIZE, fontWeight: 500, color: "text.secondary", textAlign: "right", pr: 1.5 }}>
        {label}
      </Box>
    )}
    <Box sx={{ flex: 1, minWidth: 0, display: "flex", alignItems: "center", gap: 1 }}>
      <Box
        component="select"
        name={selectName}
        value={selectValue}
        onChange={onChange}
        disabled={disabled}
        sx={{ width: "66.66%", ...fieldBaseSx(disabled) }}
      >
        {placeholder && <option value="">{placeholder}</option>}
        {(options || []).map((option, index) => (
          <option key={index} value={option.value || option.label}>
            {option.label}
          </option>
        ))}
      </Box>
      <Box
        component="input"
        type={inputType}
        name={inputName}
        value={inputValue}
        onChange={onChange}
        placeholder={inputPlaceholder}
        disabled={disabled}
        sx={{ width: "33.33%", minWidth: 0, ...fieldBaseSx(disabled) }}
      />
    </Box>
  </Box>
);

/**
 * Same label/layout contract as SelectInput, but backed by AsyncSearchSelect so the field can
 * find rows beyond whatever was preloaded. For fields fed by large tables (taxes, products,
 * brands, suppliers, employees...) where a plain <select> over a capped preload can't ever
 * surface most of the real data. Small fixed lists should keep using SelectInput.
 */
const AsyncSelectInput = ({
  label,
  name,
  required = false,
  options = [],
  value,
  onChange,
  onAsyncSearch,
  disabled = false,
}) => (
  <Box sx={{ display: "flex", alignItems: "center" }}>
    <Box component="label" sx={{ width: "40%", flexShrink: 0, fontSize: FIELD_FONT_SIZE, fontWeight: 500, color: "text.secondary", textAlign: "right", pr: 1.5 }}>
      {required && <Box component="span" sx={{ color: "error.main", mr: 0.5 }}>*</Box>} {label}
    </Box>
    <Box sx={{ flex: 1 }}>
      <AsyncSearchSelect
        name={name}
        value={value}
        onChange={onChange}
        options={options}
        onAsyncSearch={onAsyncSearch}
        disabled={disabled}
        placeholder={`Select ${label}`}
        searchPlaceholder={`Search ${String(label || "").toLowerCase()}...`}
      />
    </Box>
  </Box>
);

export {
  TextInput,
  CheckboxInput,
  TextareaInput,
  CheckboxSelectInput,
  DualTextInput,
  SelectTextInput,
  SelectInput,
  AsyncSelectInput,
};
