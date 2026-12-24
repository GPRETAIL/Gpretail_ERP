import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, expect, it, vi } from "vitest";
import DeleteLastDocumentButton from "@/features/sales/pos/components/DeleteLastDocumentButton";

const { remove, toast } = vi.hoisted(() => ({ remove: vi.fn(), toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/shared/api/apiClient", () => ({ default: { delete: remove } }));
vi.mock("react-toastify", () => ({ toast }));

const bill = { id: 5, type: "sale", bill_no: "261225-0005", amount: 1250 };
beforeEach(() => vi.clearAllMocks());

it("asks with the bill number and amount before it deletes the last bill", async () => {
  remove.mockResolvedValue({ data: { success: true } });
  const onDeleted = vi.fn();
  render(<DeleteLastDocumentButton document={bill} onDeleted={onDeleted} />);
  fireEvent.click(screen.getByRole("button", { name: "Delete the last saved bill" }));
  expect(remove).not.toHaveBeenCalled();
  expect(screen.getByText(/261225-0005 for ₹1,250\.00 is the last bill saved in this store/)).toBeInTheDocument();

  fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
  expect(remove).not.toHaveBeenCalled();

  fireEvent.click(screen.getByRole("button", { name: "Delete the last saved bill", hidden: true }));
  fireEvent.click(await screen.findByRole("button", { name: "Delete bill" }));
  await waitFor(() => expect(onDeleted).toHaveBeenCalledOnce());
  expect(remove).toHaveBeenCalledExactlyOnceWith("/pos-sales/5");
});

it("does not offer to cancel a saved return, which the server cannot do", () => {
  render(<DeleteLastDocumentButton document={{ id: 7, type: "return", return_no: "RR/7", amount: 100 }} onDeleted={vi.fn()} />);
  expect(screen.getByRole("button", { name: "Delete the last saved bill" })).toBeDisabled();
  expect(screen.getByTitle("A saved return cannot be cancelled")).toBeInTheDocument();
});
