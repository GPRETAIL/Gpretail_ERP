/** The reading services, in the order the server tries them (InvoiceOcrService::engines). */
export const ENGINES = [
  { id: "gemini", name: "Google Gemini", field: "gemini_api_key", hint: "Recommended. Reads photos, handwriting and long bills. Make a key at aistudio.google.com." },
  { id: "openai", name: "OpenAI", field: "openai_api_key", hint: "Reads the photo itself too. Make a key at platform.openai.com." },
  { id: "space_ocr", name: "Space OCR", field: "space_ocr_api_key", hint: "Reads printed text only." },
  { id: "ocr_space", name: "OCR.space", field: "ocr_space_api_key", hint: "Reads printed text only. Make a key at ocr.space." },
];
