import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import Gstr3b from "@/features/finance/gst/Gstr3b";
import { lastMonth } from "@/features/finance/gst/gstr1Sections";
import api from "@/shared/api/apiClient";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn() } }));

const tax = (taxable, igst, cgst, sgst) => ({ taxable, igst, cgst, sgst, cess: 0 });
const report = {
  store: { name: "Big Bazar", gstin: "33ABCDE1234F1Z5", state: "33-Tamil Nadu" }, month: "2026-11",
  outward: { taxable: tax(1000, 0, 90, 90), nil_exempt: tax(200, 0, 0, 0) },
  inter_state_b2c: [{ place_of_supply: "32-Kerala", taxable: 300, igst: 36, cgst: 0, sgst: 0, cess: 0 }],
  itc: { all_other: tax(500, 0, 25, 25), reversed: tax(0, 0, 0, 0), net: tax(500, 0, 25, 25) },
  exempt_inward: { inter: 0, intra: 300 },
  payment: {
    liability: { igst: 0, cgst: 90, sgst: 90 },
    credit_used: { igst: { igst: 0, cgst: 0, sgst: 0 }, cgst: { igst: 0, cgst: 25 }, sgst: { igst: 0, sgst: 25 } },
    cash: { igst: 0, cgst: 65, sgst: 65, total: 130 },
    credit_carried_forward: { igst: 0, cgst: 0, sgst: 0 },
  },
  warnings: ["1 purchase(s) with GST are from suppliers without a valid GSTIN."],
};

beforeEach(() => {
  vi.clearAllMocks();
  api.get.mockResolvedValue({ data: { data: report } });
});
afterEach(cleanup);

it("shows the tax to pay in cash, each table and the set-off", async () => {
  render(<MemoryRouter><Gstr3b /></MemoryRouter>);

  expect(await screen.findByText("₹130.00")).toBeInTheDocument();
  expect(api.get).toHaveBeenCalledWith("/gst/gstr3b", { params: { month: lastMonth() } });
  expect(screen.getByText(/without a valid GSTIN/)).toBeInTheDocument();
  expect(screen.getByText("32-Kerala")).toBeInTheDocument();
  const cgstRow = within(screen.getByText("6.1 Payment of tax").closest("div").parentElement).getByText("CGST").closest("tr");
  expect(within(cgstRow).getAllByText("25.00")).toHaveLength(1);
  expect(within(cgstRow).getByText("65.00")).toBeInTheDocument();
});

it("reloads for the chosen return period", async () => {
  render(<MemoryRouter><Gstr3b /></MemoryRouter>);
  await screen.findByText("₹130.00");

  fireEvent.change(screen.getByLabelText("Return period"), { target: { value: "2026-10" } });

  await vi.waitFor(() => expect(api.get).toHaveBeenCalledWith("/gst/gstr3b", { params: { month: "2026-10" } }));
  await act(async () => {}); // let the page finish its loads before the test ends
});
