import { configureStore } from "@reduxjs/toolkit";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { Provider } from "react-redux";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { describe, expect, it, vi } from "vitest";
import authReducer from "@/features/auth/authSlice";

/**
 * User Access: which stores a user works in, and that no group can take away page rights or touch a real store.
 *
 * Harness copied from src/features/masters/__tests__/masterForms.render.test.jsx: a real
 * authReducer store (react-redux throws at render time if a connected component mounts
 * outside a <Provider>) wrapped in MemoryRouter, with the axios instance and toast mocked.
 */

const mockCompanies = [
  { id: 1, name: "GP1", entitlements: null },
  { id: 2, name: "GP2", entitlements: null },
];

const mockGet = vi.fn((url) => {
  // The real backend has no combined users+groups+companies+roles endpoint - UserAccess
  // fetches /user-access (flat user list), /user-access/groups (flat access-group list),
  // and /companies (flat company list) separately, matching what each real endpoint
  // actually returns.
  if (url === "/user-access") {
    return Promise.resolve({ data: { data: [] } });
  }
  if (url === "/user-access/groups") {
    return Promise.resolve({ data: { data: [] } });
  }
  if (url === "/companies") {
    return Promise.resolve({ data: { data: mockCompanies } });
  }
  return Promise.resolve({ data: { data: [] } });
});
const mockPost = vi.fn(() => Promise.resolve({ data: { data: {} } }));
const mockPut = vi.fn(() => Promise.resolve({ data: { data: {} } }));
const mockDelete = vi.fn(() => Promise.resolve({ data: {} }));

vi.mock("@/shared/api/apiClient", () => ({
  default: {
    get: (...args) => mockGet(...args),
    post: (...args) => mockPost(...args),
    put: (...args) => mockPut(...args),
    delete: (...args) => mockDelete(...args),
  },
}));

vi.mock("react-toastify", () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
    warn: vi.fn(),
    warning: vi.fn(),
  },
}));

import UserAccess from "@/features/settings/users/UserAccess";

const renderUserAccess = (authUserOverrides = {}, page = "user") => {
  const store = configureStore({
    reducer: { auth: authReducer },
    preloadedState: {
      auth: {
        token: "test-token",
        user: { id: 10, role: "super_admin", company_id: null, name: "Owner", ...authUserOverrides },
        loading: false,
        error: null,
        isAuthenticated: true,
      },
    },
  });

  return render(
    <Provider store={store}>
      <MemoryRouter initialEntries={[`/user-access/${page}`]}>
        <Routes><Route path="/user-access/:entity" element={<UserAccess />} /></Routes>
      </MemoryRouter>
    </Provider>
  );
};

describe("UserAccess stores and groups", () => {
  it("lets a Tenant Administrator choose a store and submits the identity and explicit request scope", async () => {
    renderUserAccess({ role: "admin", is_tenant_admin: true, can_switch_stores: true, company_id: null, store_ids: [1, 2] });
    await screen.findByText("Users");
    fireEvent.click(screen.getByRole("button", { name: "New" }));
    fireEvent.click(await screen.findByText("Select stores"));
    fireEvent.click(screen.getByRole("checkbox", { name: "GP2" }));
    fireEvent.click(screen.getByRole("checkbox", { name: "GP1" }));
    fireEvent.change(screen.getByRole("textbox", { name: "Name", exact: true }), { target: { value: "New staff" } });
    fireEvent.change(screen.getByRole("textbox", { name: "Email", exact: true }), { target: { value: "staff@example.test" } });
    fireEvent.change(screen.getByLabelText("Password", { exact: true }), { target: { value: "local-test-only" } });
    fireEvent.mouseDown(screen.getByRole("combobox", { name: "Role", exact: true }));
    fireEvent.click(await screen.findByRole("option", { name: "Manager", exact: true }));
    fireEvent.click(screen.getByRole("button", { name: "Save", exact: true }));
    await waitFor(() => expect(mockPost).toHaveBeenCalledWith("/user-access", expect.objectContaining({
      username: "staff@example.test", email: "staff@example.test", store_id: 2, companyId: "2", companyIds: ["2", "1"], is_active: true,
    }), { storeScopeId: "2" }));
  });

  it("keeps the user-store field fixed for a store-bound administrator", async () => {
    renderUserAccess({ role: "admin", is_tenant_admin: false, can_switch_stores: false, company_id: 1, store_ids: [1] });
    await screen.findByText("Users");
    fireEvent.click(screen.getByRole("button", { name: "New" }));
    expect(await screen.findByText("GP1")).toBeInTheDocument();
    expect(screen.queryByRole("combobox", { name: "Company / Store" })).not.toBeInTheDocument();
  });
  it("mounts without crashing for a super_admin operator", async () => {
    expect(() => renderUserAccess()).not.toThrow();
    await screen.findByText("Users");
  });

  it("has no Store Groups button: it listed, renamed and deleted the real stores", async () => {
    renderUserAccess();
    await screen.findByText("Users");
    expect(screen.queryByRole("button", { name: /Store Groups/i })).toBeNull();
    expect(mockGet).not.toHaveBeenCalledWith("/user-access/store-groups", expect.anything());
  });

  it("offers no group on the user form, since a group would empty the person's page rights", async () => {
    renderUserAccess();
    await screen.findByText("Users");
    fireEvent.click(screen.getByRole("button", { name: "New" }));
    expect(await screen.findByRole("combobox", { name: "Role" })).toBeInTheDocument();
    expect(screen.queryByText(/Access Group|Store Group/)).toBeNull();
  });

  it("saves a group as a name only and says that it gives no page rights", async () => {
    renderUserAccess({}, "group");
    await screen.findByText("Access Groups");
    fireEvent.click(screen.getByRole("button", { name: "New" }));
    expect(await screen.findByText(/A group is only a name/)).toBeInTheDocument();
    expect(screen.queryByRole("checkbox")).toBeNull();
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "Floor team" } });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(mockPost).toHaveBeenCalledWith("/user-access/groups", { name: "Floor team" }));
  });
});
