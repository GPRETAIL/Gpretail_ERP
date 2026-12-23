import React from "react";
import { render, screen, fireEvent, waitFor, within } from "@testing-library/react";
import { Provider } from "react-redux";
import { configureStore } from "@reduxjs/toolkit";
import authReducer from "@/features/auth/authSlice";
import ReceiptFormatsDesigner from "@/features/sales/customisation/ReceiptFormatsDesigner";
import { toast } from "react-toastify";
import api from "@/shared/api/apiClient";
import { fetchReceiptCompanyInfo } from "@/features/printing/utils/receiptCompanyInfo";

vi.mock("@/features/printing/utils/receiptCompanyInfo", () => ({ fetchReceiptCompanyInfo: vi.fn() }));

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), put: vi.fn() } }));

vi.mock("react-toastify", () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
  },
}));

const createTestStore = () =>
  configureStore({
    reducer: {
      auth: authReducer,
    },
    preloadedState: {
      auth: {
        user: { id: 1, name: "Vinoth", company_id: "1", company_name: "Vinoth Enterprises" },
        token: "fake-jwt",
        isAuthenticated: true,
      },
    },
  });

describe("ReceiptFormatsDesigner", () => {
  let store;

  beforeEach(() => {
    vi.clearAllMocks();
    localStorage.clear();
    sessionStorage.clear();
    fetchReceiptCompanyInfo.mockResolvedValue({ storeName: "Coffee Branch", storeAddress: "Store Road", storePhone: "1234567890", storeGstNo: "TEST-GST" });
    api.get.mockResolvedValue({ data: { data: { receiptWidthInches: "2.5" } } });
    api.put.mockImplementation((_url, payload) => Promise.resolve({ data: { data: { receiptWidthInches: "2.5", documentDesign: payload.documentDesign } } }));
    store = createTestStore();
  });

  const renderComponent = () =>
    render(
      <Provider store={store}>
        <ReceiptFormatsDesigner />
      </Provider>
    );

  const preview = () => screen.getByTitle("Document preview").getAttribute("srcdoc");
  const loaded = () => screen.findByText(/Not in use yet/);

  it("previews the selected store with sample documents, never the sample bank or company of the old page", async () => {
    sessionStorage.setItem("activeStoreId", "7");
    localStorage.setItem("vynerix_print_format_settings_v1", JSON.stringify({
      pdfFormat: "a4", template: "tally", columns: [{ id: "hsn_sac", enabled: false }], watermark: { enabled: true, text: "VYNERIX ERP" },
      footer: { showBankDetails: true, bankDetails: { bankName: "HDFC Bank", accountNo: "50200034981245" }, signatoryFirm: "For Vinoth Enterprises Pvt Ltd" },
    }));
    renderComponent();
    await loaded();
    await waitFor(() => expect(preview()).toContain("Coffee Branch"));
    expect(api.get).toHaveBeenCalledWith("/sales-customization", { params: { company_id: "7" } });
    expect(preview()).toContain("dz-strip"); // the old Tally choice is the starting point
    expect(preview()).not.toMatch(/HDFC|50200034981245|Vinoth Enterprises|VYNERIX ERP|HSN\/SAC/);
    expect(preview()).toContain("SAMPLE-006");
  });

  it("does not print for a store whose details are missing", async () => {
    fetchReceiptCompanyInfo.mockResolvedValue({ storeName: "" });
    renderComponent();
    await loaded();
    fireEvent.click(screen.getByText("Test Print"));
    expect(toast.error).toHaveBeenCalledWith("Select a store and load its details before printing.");
  });

  it("offers only the documents the app prints", async () => {
    renderComponent();
    await loaded();
    fireEvent.mouseDown(screen.getByRole("combobox", { name: "Preview" }));
    const options = within(screen.getByRole("listbox")).getAllByRole("option");
    expect(options.map((option) => option.textContent)).toEqual(["POS Bill", "Dealer Invoice", "Dealer Return", "Dealer Receipt", "Customer Order"]);
    fireEvent.click(options[3]);
    expect(preview()).toContain("Payment Receipt");
  });

  it("saves the design for the store and says when POS bills still print on receipt paper", async () => {
    renderComponent();
    await loaded();
    expect(screen.getByText(/POS bills print on receipt paper/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Landscape" }));
    fireEvent.click(screen.getByRole("button", { name: "A5" }));
    fireEvent.click(screen.getByRole("button", { name: "Invoice Template" }));
    fireEvent.click(screen.getByRole("button", { name: /Glass Template/ }));
    fireEvent.click(screen.getByRole("button", { name: "Back" }));
    fireEvent.click(screen.getByRole("button", { name: "Save Format" }));
    await screen.findByText(/print in the saved design/);
    expect(api.put).toHaveBeenCalledWith("/sales-customization", expect.objectContaining({
      companyId: "1", settingsSection: "documents", documentDesign: expect.objectContaining({ template: "glass", pageSize: "A5", orientation: "landscape" }),
    }));
    expect(Object.keys(api.put.mock.calls[0][1])).toEqual(["companyId", "settingsSection", "documentDesign"]);

    vi.spyOn(window, "confirm").mockReturnValue(true);
    fireEvent.click(screen.getByRole("button", { name: "Use Standard Layout" }));
    await loaded();
    expect(api.put.mock.calls[1][1].documentDesign).toBeNull();
  });

  it("does not allow saving over a design that could not be loaded", async () => {
    api.get.mockRejectedValueOnce(new Error("offline"));
    renderComponent();
    await screen.findByText(/could not be loaded/);
    expect(screen.getByRole("button", { name: "Save Format" })).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Try Again" }));
    await loaded();
    expect(screen.getByRole("button", { name: "Save Format" })).toBeEnabled();
  });
});
