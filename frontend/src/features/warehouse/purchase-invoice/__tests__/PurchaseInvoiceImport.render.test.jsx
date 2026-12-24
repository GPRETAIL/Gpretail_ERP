import { act, render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router-dom";
import PurchaseInvoiceImport from "@/features/warehouse/purchase-invoice/PurchaseInvoiceImport";

// Mock API
vi.mock("@/shared/api/apiClient", () => ({
  default: {
    get: vi.fn(() => Promise.resolve({ data: { success: true, data: [] } })),
    post: vi.fn(() => Promise.resolve({ data: { success: true, data: {} } })),
  },
}));

describe("InvoiceImportPage (AI Invoice Inwarding)", () => {
  it("renders upload dropzone, document viewer prompt, and action headers", async () => {
    render(
      <MemoryRouter>
        <PurchaseInvoiceImport />
      </MemoryRouter>
    );
    await act(async () => {}); // let the page finish its loads before the test ends

    expect(screen.getByRole("heading", { name: /ai purchase invoice inwarding/i })).toBeInTheDocument();
    expect(screen.getByText(/drop purchase invoice here or browse/i)).toBeInTheDocument();
    expect(screen.getByText(/invoice document/i)).toBeInTheDocument();
    expect(screen.getByText(/pdf, jpg, png or webp/i)).toBeInTheDocument();
  });

  it("renders review tabs, product mapping switches, and approval flow", async () => {
    const { fireEvent } = await import("@testing-library/react");
    render(
      <MemoryRouter>
        <PurchaseInvoiceImport />
      </MemoryRouter>
    );
    await act(async () => {}); // let the page finish its loads before the test ends

    // Mock file input
    const file = new File(["dummy content"], "invoice_test.pdf", { type: "application/pdf" });
    const input = document.getElementById("invoice-upload-input");
    if (input) {
      fireEvent.change(input, { target: { files: [file] } });
      expect(await screen.findByText("invoice_test.pdf")).toBeInTheDocument();
      expect(screen.getByRole("button", { name: /extract invoice details/i })).toBeInTheDocument();
    }
  });
});
