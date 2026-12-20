import { configureStore } from "@reduxjs/toolkit";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { Provider } from "react-redux";
import { beforeEach, expect, it, vi } from "vitest";
import MobileAccessGate from "./MobileAccessGate";
import { RequireOneStore } from "./StoreRequiredSheet";
import { useMobileAccess } from "../utils/mobileAccessContext";

function Probe() {
  const access = useMobileAccess();
  return <div>{access.store.name}: {access.screens.join(",")}</div>;
}

const { get } = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock("@/shared/api/apiClient", () => ({ default: { get } }));
const show = (child = <div>Licensed workspace</div>) => render(<Provider store={configureStore({ reducer: { auth: () => ({}) } })}><MobileAccessGate>{child}</MobileAccessGate></Provider>);
const response = (stores, tenantAdmin = true) => ({ data: { data: { mobile_session: true, tenant_admin: tenantAdmin, stores, portal_url: "https://company.gpsoftware.in/login" } } });
beforeEach(() => { vi.clearAllMocks(); sessionStorage.clear(); });

it("does not mount business screens when subscription access is unavailable", async () => {
  get.mockResolvedValue(response([{ id: 4, name: "Branch", allowed: false, reason: "MOBILE_SUBSCRIPTION_REQUIRED" }]));
  show();
  expect(await screen.findByText(/does not include mobile access/)).toBeInTheDocument();
  expect(screen.queryByText("Licensed workspace")).not.toBeInTheDocument();
  expect(screen.getByRole("link", { name: "Purchase or manage subscription" })).toHaveAttribute("href", "https://company.gpsoftware.in/login");
});

it("directs store users to their administrator without showing a purchase link", async () => {
  get.mockResolvedValue(response([{ id: 4, allowed: false, reason: "MOBILE_USER_ACCESS_DENIED" }], false));
  show();
  expect(await screen.findByText(/Contact your Tenant Administrator/)).toBeInTheDocument();
  expect(screen.queryByRole("link", { name: "Purchase or manage subscription" })).not.toBeInTheDocument();
});

it("requires selecting one store and never treats a licensed sibling as an expired store's licence", async () => {
  get.mockResolvedValue(response([{ id: 4, name: "Expired", allowed: false }, { id: 5, name: "Licensed", allowed: true, screens: ["inventory"] }]));
  show();
  await screen.findByText(/Choose one store/);
  fireEvent.mouseDown(screen.getByRole("combobox"));
  fireEvent.click(await screen.findByRole("option", { name: /Licensed/ }));
  expect(await screen.findByText("Licensed workspace")).toBeInTheDocument();
  expect(sessionStorage.getItem("activeStoreId")).toBe("5");
});

it("removes workspace access after a subscription downgrade is refreshed", async () => {
  get.mockResolvedValueOnce(response([{ id: 4, allowed: true, screens: ["inventory"] }]))
    .mockResolvedValue(response([{ id: 4, allowed: false, reason: "MOBILE_SUBSCRIPTION_REQUIRED" }]));
  show();
  await screen.findByText("Licensed workspace");
  act(() => window.dispatchEvent(new CustomEvent("vx:mobile-access-denied")));
  await waitFor(() => expect(screen.queryByText("Licensed workspace")).not.toBeInTheDocument());
  expect(await screen.findByText(/does not include mobile access/)).toBeInTheDocument();
});

it("offers all stores when two or more stores have mobile access, combining their screens", async () => {
  get.mockResolvedValue(response([
    { id: 4, name: "North", allowed: true, screens: ["inventory"] },
    { id: 5, name: "South", allowed: true, screens: ["sales"] },
    { id: 6, name: "Closed", allowed: false },
  ]));
  render(<Provider store={configureStore({ reducer: { auth: () => ({ user: { store_id: 4 } }) } })}><MobileAccessGate><Probe /></MobileAccessGate></Provider>);
  fireEvent.mouseDown(await screen.findByRole("combobox"));
  fireEvent.click(await screen.findByRole("option", { name: /All stores · 2 with mobile access/ }));
  expect(await screen.findByText("All stores: inventory,sales")).toBeInTheDocument();
  expect(sessionStorage.getItem("activeStoreId")).toBeNull();
  expect(sessionStorage.getItem("mobileAllStores")).toBe("1");
  expect(sessionStorage.getItem("mobileHomeStoreId")).toBe("4");
});

it("does not offer all stores when only one store has mobile access", async () => {
  get.mockResolvedValue(response([{ id: 4, name: "North", allowed: true, screens: [] }, { id: 6, name: "Closed", allowed: false }]));
  show();
  fireEvent.mouseDown(await screen.findByRole("combobox"));
  await screen.findByRole("option", { name: /North/ });
  expect(screen.queryByRole("option", { name: /All stores/ })).not.toBeInTheDocument();
});

it("billing asks for one store while viewing all stores", async () => {
  sessionStorage.setItem("mobileAllStores", "1");
  get.mockResolvedValue(response([{ id: 4, name: "North", allowed: true, screens: ["create_invoice"] }, { id: 5, name: "South", allowed: true, screens: [] }]));
  show(<RequireOneStore screen="create_invoice"><div>Bill form</div></RequireOneStore>);
  expect(await screen.findByText("Pick a store")).toBeInTheDocument();
  expect(screen.queryByRole("button", { name: "South" })).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "North" }));
  expect(await screen.findByText("Bill form")).toBeInTheDocument();
  expect(sessionStorage.getItem("activeStoreId")).toBe("4");
  expect(sessionStorage.getItem("mobileAllStores")).toBeNull();
});

it("a save refused for having no store opens the store picker", async () => {
  sessionStorage.setItem("mobileAllStores", "1");
  get.mockResolvedValue(response([{ id: 4, name: "North", allowed: true, screens: [] }, { id: 5, name: "South", allowed: true, screens: [] }]));
  show();
  await screen.findByText("Licensed workspace");
  act(() => window.dispatchEvent(new CustomEvent("vx:store-selection-required")));
  expect(await screen.findByRole("dialog", { name: "Pick a store" })).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: "South" }));
  await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
  expect(sessionStorage.getItem("activeStoreId")).toBe("5");
});
