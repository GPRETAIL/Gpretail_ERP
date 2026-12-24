import { configureStore } from "@reduxjs/toolkit";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { Provider } from "react-redux";
import { afterEach, expect, it, vi } from "vitest";
import authReducer from "@/features/auth/authSlice";
import PrintingConfiguration from "@/features/settings/PrintingConfiguration";
import api from "@/shared/api/apiClient";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(async () => ({ data: { success: true, data: [{ id: 7, name: "Mahendiran" }, { id: 8, name: "Shop" }] } })) } }));
vi.mock("@/features/printing/utils/localPrinterService", () => ({
  detectLocalPrinterService: vi.fn(async () => true),
  getLocalPrinterServiceInstallerMeta: vi.fn(async () => null),
  getPrintConfigDeviceId: () => "device-1",
  savePrinterRouting: vi.fn(),
}));
vi.mock("@/features/printing/context/PrintContext", () => ({
  usePrintContext: () => ({
    printer: { printers: [{ name: "BILL PRINTER", type: "usb" }], selectedPrinterNames: ["BILL PRINTER"], routes: [] },
    sessionConnected: true, serviceDetected: true, connectPrinter: vi.fn(), disconnect: vi.fn(),
    localPrintingEnabled: true, setLocalPrintingEnabled: vi.fn(),
  }),
}));

afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

it("lists the store's users for printer routing and shows Any user when none is chosen", async () => {
  render(<Provider store={configureStore({ reducer: { auth: authReducer }, preloadedState: { auth: { user: { id: 1, role: "manager", company_id: 2 }, token: "t" } } })}><PrintingConfiguration /></Provider>);

  const row = (await screen.findAllByText("BILL PRINTER")).map((el) => el.closest("tr")).find((tr) => tr && within(tr).queryAllByRole("combobox").length === 2);
  const userPicker = within(row).getAllByRole("combobox")[1];
  expect(userPicker).toHaveTextContent("Any user");
  expect(api.get).toHaveBeenCalledWith("/user-access/names");

  fireEvent.mouseDown(userPicker);
  expect(await screen.findByRole("option", { name: "Mahendiran" })).toBeInTheDocument();
  fireEvent.click(screen.getByRole("option", { name: "Shop" }));
  expect(userPicker).toHaveTextContent("Shop");
});

it("has nothing to download in the desktop app, which starts the connector itself", async () => {
  vi.stubGlobal("navigator", { userAgent: "Mozilla/5.0 (Windows NT 10.0; Win64; x64) Edg/159.0.0.0 VynerixDesktop/0.1.0" });
  render(<Provider store={configureStore({ reducer: { auth: authReducer }, preloadedState: { auth: { user: { id: 1, role: "manager", company_id: 2 }, token: "t" } } })}><PrintingConfiguration /></Provider>);

  expect(await screen.findByText(/^The desktop app starts the print connector by itself/)).toBeInTheDocument();
  expect(screen.queryByRole("button", { name: "Download Connector" })).toBeNull();
  expect(screen.queryByText("How It Works")).toBeNull();
  // The printers of this PC are still routed here.
  expect((await screen.findAllByText("BILL PRINTER")).length).toBeGreaterThan(0);
});
