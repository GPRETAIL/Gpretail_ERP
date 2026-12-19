import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import Gstr1 from "@/features/finance/gst/Gstr1";
import { lastMonth, monthLabel } from "@/features/finance/gst/gstr1Sections";
import api from "@/shared/api/apiClient";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn() } }));
vi.mock("react-toastify", () => ({ toast: { error: vi.fn() } }));

const report = {
  store: { name: "Big Bazar", gstin: "33ABCDE1234F1Z5", state: "33-Tamil Nadu" }, month: "2026-11",
  summary: {
    b2b: { records: 1, taxable: 100, igst: 12, cgst: 0, sgst: 0, sign: 1 }, b2cl: { records: 0, taxable: 0, igst: 0, cgst: 0, sgst: 0, sign: 1 },
    b2cs: { records: 1, taxable: 200, igst: 0, cgst: 5, sgst: 5, sign: 1 }, cdnr: { records: 0, taxable: 0, igst: 0, cgst: 0, sgst: 0, sign: -1 },
    cdnur: { records: 0, taxable: 0, igst: 0, cgst: 0, sgst: 0, sign: -1 }, total: { taxable: 300, igst: 12, cgst: 5, sgst: 5, tax: 22 },
  },
  b2b: [{ gstin: "29AAACK1234M1Z2", customer: "Karnataka Traders", doc_no: "INV-7", doc_date: "2026-11-10", doc_value: 112, place_of_supply: "29-Karnataka",
    reverse_charge: "N", rate: 12, taxable: 100, igst: 12, cgst: 0, sgst: 0, cess: 0 }],
  b2cl: [], b2cs: [{ type: "OE", place_of_supply: "33-Tamil Nadu", rate: 5, taxable: 200, igst: 0, cgst: 5, sgst: 5, cess: 0 }],
  cdnr: [], cdnur: [], hsn_b2b: [], hsn_b2c: [], docs: [],
  warnings: ["2 product(s) sold without an HSN code: Shirt, Pant."],
};

beforeEach(() => {
  vi.clearAllMocks();
  api.get.mockResolvedValue({ data: { data: report } });
});
afterEach(cleanup);

it("loads last month by default and shows the store, warnings and section summary", async () => {
  render(<MemoryRouter><Gstr1 /></MemoryRouter>);

  expect(await screen.findByText(/GSTIN 33ABCDE1234F1Z5/)).toBeInTheDocument();
  expect(api.get).toHaveBeenCalledWith("/gst/gstr1", { params: { month: lastMonth() } });
  expect(screen.getByText(/without an HSN code/)).toBeInTheDocument();
  const netRow = screen.getByText("Net total").closest("tr");
  expect(within(netRow).getByText("300.00")).toBeInTheDocument();
  expect(screen.getByText("CDNR (less)")).toBeInTheDocument();
});

it("shows each section's rows in its tab", async () => {
  render(<MemoryRouter><Gstr1 /></MemoryRouter>);

  expect(await screen.findByText("Karnataka Traders")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("tab", { name: "B2CS (1)" }));
  expect(screen.getByText("33-Tamil Nadu", { selector: "td" })).toBeInTheDocument();
  fireEvent.click(screen.getByRole("tab", { name: "B2CL (0)" }));
  expect(screen.getByText(/Nothing to report in this section/)).toBeInTheDocument();
});

it("reloads for the chosen return period", async () => {
  render(<MemoryRouter><Gstr1 /></MemoryRouter>);
  await screen.findByText("Karnataka Traders");

  fireEvent.change(screen.getByLabelText("Return period"), { target: { value: "2026-10" } });

  await vi.waitFor(() => expect(api.get).toHaveBeenCalledWith("/gst/gstr1", { params: { month: "2026-10" } }));
});

it("builds one Excel sheet per section, named as in the GST offline tool, with amounts as numbers", async () => {
  const { buildGstr1Workbook } = await import("@/features/finance/gst/gstr1Excel");
  const { default: ExcelJS } = await import("exceljs");
  const blob = await buildGstr1Workbook(report);
  const workbook = new ExcelJS.Workbook();
  await workbook.xlsx.load(await blob.arrayBuffer());

  expect(workbook.worksheets.map((sheet) => sheet.name)).toEqual(["b2b", "b2cl", "b2cs", "cdnr", "cdnur", "hsn(b2b)", "hsn(b2c)", "docs"]);
  const b2b = workbook.getWorksheet("b2b");
  expect(b2b.getRow(3).getCell(1).value).toBe("GSTIN of recipient");
  expect(b2b.getRow(4).getCell(1).value).toBe("29AAACK1234M1Z2");
  expect(b2b.getRow(4).getCell(9).value).toBe(100); // Taxable value
  expect(b2b.getRow(4).getCell(10).value).toBe(12); // IGST
});

it("labels months the way the portal does", () => {
  expect(monthLabel("2026-11")).toMatch(/Nov/);
  expect(lastMonth(new Date(2026, 0, 15))).toBe("2025-12");
});
