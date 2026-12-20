import { configureStore } from "@reduxjs/toolkit";
import { render, screen } from "@testing-library/react";
import { Provider } from "react-redux";
import { MemoryRouter } from "react-router-dom";
import { describe, expect, it, vi } from "vitest";
import authReducer from "@/features/auth/authSlice";

// GP Admin's "No. of Users" shown on User Access. Harness copied from UserAccess.storeGroups.test.jsx.
let mockUserLimit = null;

const mockCompanies = [
  { id: 1, name: "GP1", entitlements: null },
  { id: 2, name: "GP2", entitlements: null },
];

const mockStoreGroups = [
  { id: 5, name: "South Region", is_active: true, storeCompanyIds: [1, 2], storeNames: ["GP1", "GP2"] },
];

const mockGet = vi.fn((url) => {
  // The real backend has no combined users+groups+companies+roles endpoint - UserAccess
  // fetches /user-access (flat user list), /user-access/groups (flat access-group list),
  // and /companies (flat company list) separately, matching what each real endpoint
  // actually returns.
  if (url === "/user-access") {
    return Promise.resolve({ data: { data: [], user_limit: mockUserLimit } });
  }
  if (url === "/user-access/groups") {
    return Promise.resolve({ data: { data: [] } });
  }
  if (url === "/companies") {
    return Promise.resolve({ data: { data: mockCompanies } });
  }
  if (url === "/user-access/store-groups") {
    return Promise.resolve({ data: { data: mockStoreGroups } });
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

const renderUserAccess = (authUserOverrides = {}) => {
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
      <MemoryRouter initialEntries={["/user-access/user"]}>
        <UserAccess />
      </MemoryRouter>
    </Provider>
  );
};

describe("UserAccess user limit", () => {
  it("shows the count when the company is at its limit", async () => {
    mockUserLimit = { limit: 1, count: 1 };
    renderUserAccess({ role: "admin", is_tenant_admin: true, company_id: null, store_ids: [1] });
    const line = await screen.findByTestId("user-limit");
    expect(line.textContent).toContain("Users: 1 of 1. The limit is reached");
    expect(line.textContent).toContain("Admin logins set up by your Vynerix provider are not counted.");
  });

  it("warns when more users are switched on than the plan allows", async () => {
    mockUserLimit = { limit: 1, count: 2 };
    renderUserAccess({ role: "admin", is_tenant_admin: true, company_id: null, store_ids: [1] });
    expect((await screen.findByTestId("user-limit")).textContent).toContain("Users: 2 of 1. More users are switched on than your plan allows.");
  });

  it("shows nothing when there is no limit", async () => {
    mockUserLimit = { limit: null, count: 3 };
    renderUserAccess({ role: "admin", is_tenant_admin: true, company_id: null, store_ids: [1] });
    await screen.findByText("Users");
    expect(screen.queryByTestId("user-limit")).toBeNull();
  });
});
