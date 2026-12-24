import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { Provider } from "react-redux";
import { configureStore } from "@reduxjs/toolkit";
import ModulePage from "@/shared/components/ModulePage";

const createMockStore = (userRole = "super_admin", more = {}) =>
  configureStore({
    reducer: {
      auth: (state = { user: { id: 1, role: userRole, company_id: 1, ...more } }) => state,
    },
  });

describe("ModulePage", () => {
  it("keeps one shared Print Formats entry in Sales", () => {
    render(<Provider store={createMockStore()}><MemoryRouter initialEntries={["/sales"]}><Routes>
      <Route path="/:moduleName" element={<ModulePage />} />
    </Routes></MemoryRouter></Provider>);
    expect(screen.getAllByRole("link", { name: /Print Formats/i })).toHaveLength(1);
    expect(screen.queryByText("Portrait, Landscape & Templates")).not.toBeInTheDocument();
  });
  it("offers AI Purchase Invoice in Warehouse only to those who may open it", () => {
    const open = (store) => render(<Provider store={store}><MemoryRouter initialEntries={["/warehouse"]}><Routes>
      <Route path="/:moduleName" element={<ModulePage />} />
    </Routes></MemoryRouter></Provider>);
    const { unmount } = open(createMockStore());
    expect(screen.getByRole("link", { name: /AI Purchase Invoice/ })).toHaveAttribute("href", "/warehouse/invoice/ai-import");
    expect(screen.queryByText("New Page")).not.toBeInTheDocument();
    unmount();
    // It opens with the Invoice page's permission.
    const invoice = open(createMockStore("user", { page_permissions: { "/warehouse/invoice": { view: true } } }));
    expect(screen.getByRole("link", { name: /AI Purchase Invoice/ })).toBeInTheDocument();
    invoice.unmount();
    open(createMockStore("user", { page_permissions: { "/warehouse/transport-entry": { view: true } } }));
    expect(screen.getByRole("link", { name: "Transport Entry" })).toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /AI Purchase Invoice/ })).not.toBeInTheDocument();
  });

  it("displays HRMS card on the All Modules hub page (/modules)", () => {
    const store = createMockStore();
    render(
      <Provider store={store}>
        <MemoryRouter initialEntries={["/modules"]}>
          <Routes>
            <Route path="/:moduleName" element={<ModulePage />} />
          </Routes>
        </MemoryRouter>
      </Provider>
    );

    expect(screen.getByRole("heading", { name: /all modules/i })).toBeInTheDocument();
    expect(screen.getByText("HRMS")).toBeInTheDocument();
    expect(screen.getByText("Warehouse")).toBeInTheDocument();
    expect(screen.getByText("Masters")).toBeInTheDocument();
  });

  it("displays HRMS subitems when viewing /hrms", () => {
    const store = createMockStore();
    render(
      <Provider store={store}>
        <MemoryRouter initialEntries={["/hrms"]}>
          <Routes>
            <Route path="/:moduleName" element={<ModulePage />} />
          </Routes>
        </MemoryRouter>
      </Provider>
    );

    expect(screen.getByText("HRMS")).toBeInTheDocument();
    expect(screen.getByText("Employee")).toBeInTheDocument();
    expect(screen.getByText("HR Configuration")).toBeInTheDocument();
  });
});
