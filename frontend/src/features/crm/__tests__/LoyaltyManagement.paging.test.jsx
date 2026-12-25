import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { expect, it, vi } from "vitest";
import api from "@/shared/api/apiClient";
import LoyaltyManagement from "@/features/crm/LoyaltyManagement";

vi.mock("@/shared/api/apiClient", () => ({ default: { get: vi.fn() } }));

it("Transaction History shows the total and opens the next page", async () => {
  api.get.mockResolvedValue({ data: { data: [{ id: 1, type: "EARN", points: 5 }], total: 120 } });
  render(<MemoryRouter initialEntries={["/crm/loyalty-management?tab=transactions"]}><LoyaltyManagement /></MemoryRouter>);
  expect(await screen.findByText(/of 120/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole("button", { name: /next page/i }));
  await waitFor(() => expect(api.get).toHaveBeenLastCalledWith("/loyalty/transactions", expect.objectContaining({ params: expect.objectContaining({ page: 2, limit: 50 }) })));
});
