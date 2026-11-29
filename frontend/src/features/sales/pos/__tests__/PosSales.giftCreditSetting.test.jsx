import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { beforeEach, expect, it, vi } from "vitest";
import PosSales from "@/features/sales/pos/PosSales";
import api from "@/shared/api/apiClient";
import { giftCreditRedeemOn, normalizeSalesReceiptCustomization } from "@/features/sales/customisation/utils/salesReceiptCustomisation";

// Sales Customisation decides whether the POS payment pop-up shows the gift voucher, credit note and coupon box.

const mocks = vi.hoisted(() => ({ settings: {}, user: { id: 1, name: "Cashier", company_id: 1, store_id: 1, counter_id: 1, counter_name: "Till" } }));
vi.mock("react-redux", () => ({ useDispatch: () => vi.fn(), useSelector: selector => selector({ auth: { user: mocks.user } }) }));
vi.mock("@/features/printing/context/PrintContext", () => ({ usePrintContext: () => ({ connected: true, printHtml: vi.fn() }) }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock("@/shared/hooks/useStoreDisplayName", () => ({ default: () => "Coffee" }));
vi.mock("react-toastify", () => ({ toast: { error: vi.fn(), success: vi.fn(), info: vi.fn() } }));

beforeEach(() => {
  vi.clearAllMocks(); localStorage.clear(); sessionStorage.clear(); sessionStorage.setItem("activeStoreId", "1");
  api.get.mockImplementation(async url => ({ data: { data:
    url === "/sales-customization" ? { posPaymentDialogVisible: true, saleSaveAs: "paid_settled", ...mocks.settings } :
    url === "/companies/1" ? { name: "Coffee" } :
    url === "/pos-sales/next-bill-no" ? { billNo: "261024-0001" } :
    url === "/pos-sales/barcode-lookup" ? { id: 1, name: "Coffee beans", barcode: "COFFEE", stock_qty: 20, selling_price: 100 } : []
  } }));
});

const openPayment = async () => {
  render(<MemoryRouter><PosSales /></MemoryRouter>);
  const barcode = screen.getByPlaceholderText("Scan / enter barcode");
  await waitFor(() => expect(barcode).toHaveFocus());
  await waitFor(() => expect(api.get).toHaveBeenCalledWith("/sales-customization", expect.anything()));
  await new Promise((resolve) => setTimeout(resolve, 50));
  fireEvent.change(barcode, { target: { value: "COFFEE" } });
  fireEvent.keyDown(barcode, { key: "Enter" });
  await screen.findByText("Coffee beans");
  fireEvent.click(screen.getByRole("button", { name: "Save", exact: true }));
  await screen.findByText("POS Payment");
};

it("is off until a store turns it on", () => {
  expect(giftCreditRedeemOn(normalizeSalesReceiptCustomization({}))).toBe(false);
  expect(giftCreditRedeemOn(normalizeSalesReceiptCustomization({ giftCreditRedeemVisible: "maybe" }))).toBe(false);
  expect(giftCreditRedeemOn(normalizeSalesReceiptCustomization({ giftCreditRedeemVisible: true }))).toBe(true);
});

it("hides the box in the POS payment pop-up when the setting is off", async () => {
  mocks.settings = {};
  await openPayment();
  expect(screen.queryByText("Gift voucher, credit note or coupon")).not.toBeInTheDocument();
  expect(screen.queryByLabelText("Voucher, credit note or coupon number")).not.toBeInTheDocument();
});

it("shows the box in the POS payment pop-up when the setting is on", async () => {
  mocks.settings = { giftCreditRedeemVisible: true };
  await openPayment();
  expect(screen.getByText("Gift voucher, credit note or coupon")).toBeInTheDocument();
  expect(screen.getByLabelText("Voucher, credit note or coupon number")).toBeInTheDocument();
});
