import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router-dom";

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: api }));
import PurchaseInvoiceImport from "@/features/warehouse/purchase-invoice/PurchaseInvoiceImport";

const TAXES = [{ id: 1, name: "GST 5%", rate: "5.00" }, { id: 2, name: "GST 18%", rate: "18.00" }];
let reading;
beforeEach(() => {
  vi.clearAllMocks();
  reading = {
    success: true,
    warnings: [{ code: "rows", message: "from the server" }, { code: "not_printed", message: "Not found on this bill: supplier name. Enter it before you save." }],
    invoice: {
      supplier: {}, invoice: {}, tax: {}, totals: { subtotal: 1500, total_tax: 0, grand_total: 1300 },
      items: [
        { sr_no: 1, description: "10 PLATE SET", quantity: 12, rate: 100, tax_percent: 0, check: "10 PLATE SET: 12 x 100 is ₹1,200, but its amount is ₹1,000." },
        { sr_no: 2, description: "ROUND TRAY", quantity: 2, rate: 50, tax_percent: 0 },
        { sr_no: 4, description: "Round Tray", quantity: 4, rate: 50, tax_percent: 18 },
      ],
    },
  };
  api.get.mockImplementation(async (url) => (url === "/taxes" ? { data: { data: TAXES } } : { data: { data: [] } }));
  api.post.mockImplementation(async (url) => (url === "/v1/invoice-ai/extract"
    ? { data: reading } : { data: { success: true, data: { transport_entry: {}, purchase_invoice: {}, inventory_entry: {}, barcodes_count: 0, prices_updated: [] } } }));
});
afterEach(() => localStorage.removeItem("user"));

const pdf = (name) => new File(["x"], name, { type: "application/pdf" });
const choose = (...files) => fireEvent.change(document.getElementById("invoice-upload-input"), { target: { files } });
const open = async () => {
  render(<MemoryRouter><PurchaseInvoiceImport /></MemoryRouter>);
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/taxes", expect.anything()));
};
const read = async () => {
  await open();
  choose(pdf("front.pdf"), pdf("back.pdf"));
  fireEvent.click((await screen.findAllByRole("button", { name: /extract invoice/i }))[0]);
  await screen.findByText("Extracted & Ready for Review");
};

it("reads both sides of a bill together, in the order they were added", async () => {
  await open();
  choose(pdf("front.pdf"));
  await screen.findByText("front.pdf");
  choose(pdf("wrong.pdf"), pdf("back.pdf"));
  fireEvent.click(await screen.findByRole("button", { name: "Remove photo 2" }));
  expect(screen.getByText("2 pages of one bill")).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Extract Invoice Details" }));
  await screen.findByText("Extracted & Ready for Review");
  expect(api.post.mock.calls[0][1].getAll("files[]").map((file) => file.name)).toEqual(["front.pdf", "back.pdf"]);
});

it("refuses more pages than are read together", async () => {
  await open();
  choose(...[1, 2, 3, 4, 5, 6, 7].map((n) => pdf(`${n}.pdf`)));
  expect(await screen.findByText(/Up to 6 photos of one bill/)).toBeInTheDocument();
});

it("shows what does not add up, and the warning goes once the line is corrected", async () => {
  await read();
  const alert = screen.getByText(/1 line does not add up/).closest("ul");
  expect(within(alert).getByText("The lines come to ₹1,536, but the bill total is ₹1,300. Check the lines before you save.")).toBeInTheDocument();
  expect(within(alert).getByText(/Not found on this bill: supplier name/)).toBeInTheDocument();
  expect(screen.queryByText("from the server")).toBeNull();

  fireEvent.click(screen.getByRole("tab", { name: /Line Items/ }));
  expect(screen.getByText(/Check: 10 PLATE SET: 12 x 100/)).toBeInTheDocument();
  expect(screen.getByText(/No. 4 on the bill/)).toBeInTheDocument();
  // No GST on the bill stays no GST.
  expect(screen.getByLabelText("Line 1 Purchase Tax")).toHaveTextContent("0%");
  expect(screen.getByLabelText("Line 3 Purchase Tax")).toHaveTextContent("18%");

  fireEvent.change(screen.getByLabelText("Line 1 Qty"), { target: { value: "10" } });
  // The choices are the store's taxes.
  fireEvent.mouseDown(screen.getByLabelText("Line 3 Purchase Tax"));
  expect(screen.getAllByRole("option").map((option) => option.textContent)).toEqual(["0% (No GST)", "5% (GST 5%)", "18% (GST 18%)"]);
  fireEvent.click(screen.getByRole("option", { name: "0% (No GST)" }));
  expect(screen.queryByText(/does not add up/)).toBeNull();
  expect(screen.getByText("The lines add up to the bill total.")).toBeInTheDocument();
});

it("keeps a rate the store does not have, and says so", async () => {
  reading.invoice.items[2].tax_percent = 12;
  await read();
  fireEvent.click(screen.getByRole("tab", { name: /Line Items/ }));
  expect(screen.getByLabelText("Line 3 Purchase Tax")).toHaveTextContent("12%");
  expect(screen.getAllByText("Not in Master > Tax")).toHaveLength(1);
});

it("saves the cost before GST when the rates on the bill include it", async () => {
  reading.invoice.supplier = { name: "Bowl House" };
  reading.invoice.items = [{ description: "DESERTELO", quantity: 12, rate: 130, tax_percent: 0 }];
  reading.invoice.totals = { subtotal: 1560, total_tax: 0, grand_total: 1560 };
  await read();
  fireEvent.click(screen.getByRole("tab", { name: /Line Items/ }));
  fireEvent.mouseDown(screen.getByLabelText("Line 1 Purchase Tax"));
  fireEvent.click(screen.getByRole("option", { name: "5% (GST 5%)" }));
  expect(screen.getByText(/The lines come to ₹1,638, but the bill total is ₹1,560/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Includes GST" }));
  expect(screen.queryByText(/but the bill total is/)).toBeNull();
  expect(screen.getByLabelText("Line 1 Rate").value).toBe("130"); // As on the bill.
  fireEvent.click(screen.getByRole("button", { name: /Approve & Create Purchase Entry Flow/ }));
  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/v1/invoice-ai/process-flow", expect.anything()));
  const saved = api.post.mock.calls.at(-1)[1];
  expect(saved.items[0]).toMatchObject({ rate: 123.81, tax_amount: 74.29, amount: 1560, new_product_data: { cost_price: 123.81 } });
  expect(saved.invoice).toMatchObject({ subtotal: 1485.71, tax_amount: 74.29, grand_total: 1560 });
});

it("keeps the printed rates when the server finds that they include GST", async () => {
  reading.warnings = [{ code: "gst_included", message: "before GST" }];
  reading.invoice.items = [{ description: "Steel Bowl", quantity: 10, rate: 100, rate_with_gst: 118, discount_with_gst: 0, tax_percent: 18 }];
  reading.invoice.tax = { cgst: 90, sgst: 90 };
  reading.invoice.totals = { subtotal: 1000, total_tax: 180, grand_total: 1180 };
  await read();
  expect(screen.queryByText("before GST")).toBeNull();
  fireEvent.click(screen.getByRole("tab", { name: /Line Items/ }));
  expect(screen.getByLabelText("Line 1 Rate").value).toBe("118");
  expect(screen.getByRole("button", { name: "Includes GST" })).toHaveAttribute("aria-pressed", "true");
});

it("lets a missed line be added and a wrong one removed, and says when one name has two rates", async () => {
  await read();
  fireEvent.click(screen.getByRole("tab", { name: /Line Items/ }));
  fireEvent.change(screen.getByLabelText("Line 3 Rate"), { target: { value: "45" } });
  expect(screen.getByText(/ROUND TRAY is on the bill at ₹50 and ₹45|Round Tray is on the bill at ₹50 and ₹45/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "Remove line 3" }));
  expect(screen.queryByText(/is on the bill at/)).toBeNull();

  fireEvent.click(screen.getByRole("button", { name: "Add line" }));
  fireEvent.click(screen.getByRole("tab", { name: /Supplier & Invoice/ }));
  fireEvent.change(screen.getByLabelText("Supplier Name"), { target: { value: "Bowl House" } });
  const save = screen.getByRole("button", { name: /Approve & Create Purchase Entry Flow/ });
  fireEvent.click(save);
  expect(await screen.findByText("Line 3 has no description. Enter it, or remove the line.")).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText("Line 3 description"), { target: { value: "Ladle" } });
  fireEvent.click(save); // A bill number left blank is numbered by the server.
  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/v1/invoice-ai/process-flow", expect.anything()));
  const { items } = api.post.mock.calls.at(-1)[1];
  expect(items.map((item) => item.description)).toEqual(["10 PLATE SET", "ROUND TRAY", "Ladle"]);
  expect(items[0]).toMatchObject({ is_new_product: true, tax_percent: 0, tax_amount: 0, amount: 1200, new_product_data: { name: "10 PLATE SET", tax_id: 1 } });
});

it("fills the review from the made-up sample bill", async () => {
  vi.stubGlobal("fetch", vi.fn(async () => ({ ok: false })));
  await open();
  fireEvent.click(screen.getByRole("button", { name: /Test with Sample/ }));
  await screen.findByText("Extracted & Ready for Review");
  expect(screen.getByLabelText("Supplier Name").value).toBe("SAMPLE TRADERS");
  expect(screen.getByText("The lines add up to the bill total.")).toBeInTheDocument();
  vi.unstubAllGlobals();
});

it("does not show the AI service button to staff", async () => {
  await open();
  expect(screen.queryByRole("button", { name: /AI service/ })).toBeNull();
  expect(api.get).not.toHaveBeenCalledWith("/v1/invoice-ai/engine-config");
});

it("saves only the key an admin typed", async () => {
  localStorage.setItem("user", JSON.stringify({ role: "admin" }));
  const off = { configured: false, masked_key: "" };
  api.get.mockImplementation(async (url) => (url === "/v1/invoice-ai/engine-config"
    ? { data: { success: true, active_engine: null, gemini: off, openai: off, space_ocr: off, ocr_space: off } } : { data: { data: [] } }));
  render(<MemoryRouter><PurchaseInvoiceImport /></MemoryRouter>);
  fireEvent.click(await screen.findByRole("button", { name: "AI service: not set up" }));
  fireEvent.change(screen.getByLabelText("Google Gemini key"), { target: { value: "test-value" } });
  fireEvent.click(screen.getByRole("button", { name: "Save key" }));
  await waitFor(() => expect(api.post).toHaveBeenCalledWith("/v1/invoice-ai/engine-config", { gemini_api_key: "test-value" }));
  await waitFor(() => expect(screen.getByLabelText("Google Gemini key").value).toBe(""));
});

it("Add page asks for this PC or the phone, and photos from the phone join the pages already there", async () => {
  await open();
  choose(pdf("front.pdf"));
  await screen.findByText("front.pdf");
  const fallback = api.get.getMockImplementation();
  api.get.mockImplementation(async (url, ...rest) => {
    if (url.endsWith("/phone-upload/tok/file")) return { data: new Blob(["x"], { type: "application/pdf" }) };
    if (url.endsWith("/phone-upload/tok")) return { data: { data: { status: "received", files: 1, file_name: "back.pdf", mime: "application/pdf" } } };
    return fallback(url, ...rest);
  });
  const post = api.post.getMockImplementation();
  api.post.mockImplementation(async (url, ...rest) => (url.endsWith("/phone-upload")
    ? { data: { data: { token: "tok", expires_at: new Date(Date.now() + 600000).toISOString() } } } : post(url, ...rest)));

  fireEvent.click(screen.getByRole("button", { name: "Add page" }));
  expect(await screen.findByRole("menuitem", { name: "From this PC" })).toBeInTheDocument();
  fireEvent.click(screen.getByRole("menuitem", { name: "From phone" }));
  expect(await screen.findByText("2 pages of one bill", {}, { timeout: 8000 })).toBeInTheDocument();
  // Read together, and only when asked: more pages may follow.
  expect(api.post).not.toHaveBeenCalledWith("/v1/invoice-ai/extract", expect.anything(), expect.anything());
});
