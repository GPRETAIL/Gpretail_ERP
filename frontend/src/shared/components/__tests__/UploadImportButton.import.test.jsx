import { beforeEach, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor, cleanup } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import * as XLSX from "xlsx";
const mocks = vi.hoisted(() => ({ post: vi.fn(), error: vi.fn(), success: vi.fn(), warning: vi.fn(), finish: vi.fn(), done: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: { post: mocks.post } }));
vi.mock("react-toastify", () => ({ toast: { error: mocks.error, success: mocks.success, warning: mocks.warning } }));
vi.mock("@/features/store/context/TransferActivityContext", () => ({ useTransferActivity: () => ({ startActivity: () => "upload", updateActivity: vi.fn(), finishActivity: mocks.finish, TYPE: { IMPORT: "import" }, STATUS: { FAILED: "failed", SUCCESS: "success" } }) }));
import UploadImportButton from "@/shared/components/UploadImportButton";
const config = { sampleHeaders: ["code", "name", "printing_name", "is_active"], aliases: { code: "code", name: "name", printingname: "printing_name", isactive: "is_active" }, required: ["name"], boolFields: ["is_active"] };
function upload(rows, options = {}) {
  const workbook = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(workbook, XLSX.utils.json_to_sheet(rows), "Import");
  const bytes = XLSX.write(workbook, { type: "array", bookType: "xlsx" });
  const file = new File([bytes], "test-brands.xlsx");
  file.arrayBuffer = async () => bytes;
  const { container } = render(<MemoryRouter><UploadImportButton endpoint="/brands/bulk" fieldConfig={{ ...config, ...options }} onDone={mocks.done} /></MemoryRouter>);
  fireEvent.change(container.querySelector('input[type="file"]'), { target: { files: [file] } });
}
beforeEach(() => { cleanup(); vi.clearAllMocks(); mocks.post.mockResolvedValue({ data: { created: 1 } }); });
it("parses a real XLSX workbook, preserves leading-zero codes and optional blank defaults, and refreshes", async () => {
  expect(XLSX.version).toBe("0.20.3");
  upload([{ code: "0001", name: "Imported brand", printing_name: "Receipt", is_active: "" }]);
  await waitFor(() => expect(mocks.post).toHaveBeenCalledOnce());
  expect(mocks.post.mock.calls[0][1]).toEqual([{ code: "0001", name: "Imported brand", printing_name: "Receipt" }]);
  await waitFor(() => expect(mocks.done).toHaveBeenCalledOnce());
  expect(mocks.success).toHaveBeenCalledWith("Imported 1 record");
});
it("rejects incomplete rows without silently importing only the other rows", async () => {
  upload([{ name: "Valid" }, { name: "", code: "BAD" }]);
  await waitFor(() => expect(mocks.error).toHaveBeenCalledWith(expect.stringContaining("Excel row 3")));
  expect(mocks.post).not.toHaveBeenCalled();
});
it("shows the backend spreadsheet row validation error", async () => {
  mocks.post.mockRejectedValue({ response: { data: { message: "Validation failed", errors: { "rows.0.code": ["Excel row 2: The code has already been taken."] } } } });
  upload([{ code: "0001", name: "Duplicate" }]);
  await waitFor(() => expect(mocks.error).toHaveBeenCalledWith("Excel row 2: The code has already been taken."));
  expect(mocks.done).not.toHaveBeenCalled();
});

it("keeps configuration-specific fields and converts Excel date cells to ISO dates", async () => {
  upload([{ name: "Season", enabled: "no", date_from: new Date("2026-10-22T00:00:00Z"), floor: "First" }], { preserveUnknown: true, boolFields: ["enabled"] });
  await waitFor(() => expect(mocks.post).toHaveBeenCalledOnce());
  expect(mocks.post.mock.calls[0][1]).toEqual([{ name: "Season", enabled: false, date_from: "2026-10-22", floor: "First" }]);
});


it("rejects an actual workbook exceeding the row limit without partial insertion", async () => {
  upload(Array.from({ length: 5003 }, (_, i) => ({ name: `Brand ${i}` })));
  await waitFor(() => expect(mocks.error).toHaveBeenCalledWith(expect.stringContaining("5,000 rows")));
  expect(mocks.post).not.toHaveBeenCalled();
});

it("keeps the day of a date cell as it is written in the file, in Indian time too", async () => {
  vi.stubEnv("TZ", "Asia/Kolkata");
  try {
    upload([{ name: "Kumar", date_of_birth: new Date(1990, 0, 15) }], { preserveUnknown: true });
    await waitFor(() => expect(mocks.post).toHaveBeenCalledOnce());
    expect(mocks.post.mock.calls[0][1]).toEqual([{ name: "Kumar", date_of_birth: "1990-01-15" }]);
  } finally {
    vi.unstubAllEnvs();
  }
});

it("names the rows the server left out", async () => {
  mocks.post.mockResolvedValue({ data: { created: 1, data: { imported: 1, errors: [{ row: 3, message: "Unknown status P" }] } } });
  upload([{ name: "A" }, { name: "B" }]);
  await waitFor(() => expect(mocks.warning).toHaveBeenCalledWith("Imported 1 record, 1 not added"));
  expect(await screen.findByText("Row 3: Unknown status P")).toBeTruthy();
  expect(mocks.success).not.toHaveBeenCalled();
});

it("does not count its own rows as imported when the server gives no number", async () => {
  mocks.post.mockResolvedValue({ data: { success: true, message: "0 direct purchases added." } });
  upload([{ name: "A" }]);
  await waitFor(() => expect(mocks.success).toHaveBeenCalledWith("0 direct purchases added."));
});

/** A .csv exactly as another program saved it. */
function uploadCsv(bytes, options = {}) {
  const file = new File([bytes], "old-system.CSV");
  file.arrayBuffer = async () => bytes.buffer;
  const { container } = render(<MemoryRouter><UploadImportButton endpoint="/x/bulk" fieldConfig={{ ...config, preserveUnknown: true, ...options }} onDone={mocks.done} /></MemoryRouter>);
  fireEvent.change(container.querySelector('input[type="file"]'), { target: { files: [file] } });
}
const utf8 = (text) => new Uint8Array(new TextEncoder().encode(text));

it.each([["with", "\ufeff"], ["without", ""]])("keeps every cell of a CSV as typed, %s the UTF-8 mark", async (_, mark) => {
  uploadCsv(utf8(`${mark}name,mobile_no,bill_date,due_date,bill_no,amount,active\r\nமுருகன்,09876500002,05-01-2026,05/01/2026,00201,"1,25,000.50",TRUE\r\n`), { boolFields: ["active"] });
  await waitFor(() => expect(mocks.post).toHaveBeenCalledOnce());
  expect(mocks.post.mock.calls[0][1]).toEqual([{ name: "முருகன்", mobile_no: "09876500002", bill_date: "05-01-2026", due_date: "05/01/2026", bill_no: "00201", amount: "1,25,000.50", active: true }]);
});

it("reads a CSV of old Excel in the Windows code page", async () => {
  // "Café – 5 €" with the bytes E9, 96 and 80: not valid UTF-8.
  const bytes = Uint8Array.from([..."name\r\nCaf"].map((c) => c.charCodeAt(0)).concat(0xe9, 0x20, 0x96, 0x20, 0x35, 0x20, 0x80, 0x0d, 0x0a));
  uploadCsv(bytes);
  await waitFor(() => expect(mocks.post).toHaveBeenCalledOnce());
  expect(mocks.post.mock.calls[0][1]).toEqual([{ name: "Café – 5 €" }]);
});

it("reads a percent cell of a workbook as the percentage it shows", async () => {
  const sheet = XLSX.utils.aoa_to_sheet([["name", "tax_percentage", "amount"], ["GST 18", 0.18, 0.18], ["GST 0.25", 0.0025, 12500.5]]);
  sheet.B2.z = "0%"; sheet.B3.z = "0.00%"; sheet.C3.z = "#,##0.00";
  const workbook = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(workbook, sheet, "Import");
  const bytes = XLSX.write(workbook, { type: "array", bookType: "xlsx" });
  const file = new File([bytes], "tax.xlsx");
  file.arrayBuffer = async () => bytes;
  const { container } = render(<MemoryRouter><UploadImportButton endpoint="/taxes/bulk" fieldConfig={{ ...config, preserveUnknown: true }} /></MemoryRouter>);
  fireEvent.change(container.querySelector('input[type="file"]'), { target: { files: [file] } });
  await waitFor(() => expect(mocks.post).toHaveBeenCalledOnce());
  expect(mocks.post.mock.calls[0][1]).toEqual([{ name: "GST 18", tax_percentage: 18, amount: 0.18 }, { name: "GST 0.25", tax_percentage: 0.25, amount: 12500.5 }]);
});
