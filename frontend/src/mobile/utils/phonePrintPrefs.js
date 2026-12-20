// This phone's own printing choices, kept on the phone (keys kept from the earlier Preferences screen).
const WIDTH_KEY = "vx_paper_width";
const METHOD_KEY = "vx_print_mode";

// The receipt widths Sales Customisation offers (SALES_RECEIPT_SIZE_OPTIONS), plus the store's own choice.
export const PHONE_RECEIPT_WIDTHS = [
  { value: "", label: "Store setting" },
  { value: "2.5", label: '2.5"' },
  { value: "3.0", label: '3.0"' },
  { value: "3.5", label: '3.5"' },
  { value: "4.0", label: '4.0"' },
  { value: "A4", label: "A4" },
];
export const PHONE_PRINT_METHODS = [
  { value: "browser", label: "Phone print dialog", text: "Choose any printer the phone can reach, or save a PDF." },
  { value: "direct", label: "Vynerix print agent", text: "For a tablet with the print agent installed. Uses the print dialog when the agent is not reachable." },
];

export function getPhonePrintPrefs() {
  const width = localStorage.getItem(WIDTH_KEY) || "";
  const method = localStorage.getItem(METHOD_KEY) === "direct" ? "direct" : "browser";
  return { width: PHONE_RECEIPT_WIDTHS.some((option) => option.value === width) ? width : "", method };
}

export function savePhonePrintPrefs({ width, method }) {
  localStorage.setItem(WIDTH_KEY, width || "");
  localStorage.setItem(METHOD_KEY, method === "direct" ? "direct" : "browser");
}
