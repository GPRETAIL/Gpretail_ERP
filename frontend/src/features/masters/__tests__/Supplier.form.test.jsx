import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { expect, it, vi } from "vitest";
import api from "@/shared/api/apiClient";
import { TransferActivityProvider } from "@/features/store/context/TransferActivityContext";
import Supplier from "../Supplier";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }));
vi.mock("@/shared/hooks/useStoreNameMap", () => ({ default: () => ({}) }));

const LISTS = {
  "/configurations/country": [{ id: 3, name: "India" }],
  "/agents": [{ id: 4, name: "Selvam Agency" }, { id: 5, name: "Closed Agency", is_active: false }],
};
const box = (name) => document.querySelector(`[name="${name}"]`);

it("saves the chosen type, country and agent", async () => {
  api.get.mockImplementation(async (url) => ({ data: { data: LISTS[url] || [] } }));
  api.post.mockResolvedValue({ data: { data: { id: 1 } } });
  render(<MemoryRouter><TransferActivityProvider><Supplier initialCreate /></TransferActivityProvider></MemoryRouter>);
  await waitFor(() => expect(box("country").textContent).toContain("India"));
  expect(box("agentName").textContent).toContain("Selvam Agency");
  expect(box("agentName").textContent).not.toContain("Closed Agency");

  Object.entries({ codeType: "Job Worker", name: "Mills", country: "3", agentName: "4" }).forEach(([name, value]) => fireEvent.change(box(name), { target: { name, value } }));
  fireEvent.click(screen.getByRole("button", { name: "Save" }));
  await waitFor(() => expect(api.post).toHaveBeenCalled());
  expect(api.post.mock.calls[0][1]).toMatchObject({ codeType: "Job Worker", country: "3", agentName: "4" });
});
