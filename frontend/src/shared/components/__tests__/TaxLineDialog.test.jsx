import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { expect, it, vi } from "vitest";
import TaxLineDialog from "@/shared/components/TaxLineDialog";

const rowOf = (line) => {
  const taxPerc = line.taxTypeId === "2" ? 12 : 5;
  return { ...line, taxPerc, taxInclusive: line.taxInclusive ?? false, taxAmount: ((parseFloat(line.taxValue) || 0) - (parseFloat(line.taxDiscount) || 0)) * (taxPerc / 100) };
};
const line = { id: 7, taxTypeId: "1", taxValue: "165228", taxDiscount: "", taxInclusive: false, chargeTypeValue: "Tax" };
const show = (props = {}) => {
  const onSave = vi.fn();
  render(<TaxLineDialog line={line} taxOptions={[{ value: "1", label: "GST 5" }, { value: "2", label: "GST 12" }]} rowOf={rowOf} withDiscount onClose={() => {}} onSave={onSave} {...props} />);
  return onSave;
};

it("changes the value of a tax line and shows its new tax before saving", async () => {
  const onSave = show();
  const value = screen.getByLabelText("Value");
  await userEvent.clear(value);
  await userEvent.type(value, "157360");
  expect(screen.getByLabelText("Tax")).toHaveValue("7868.00");
  await userEvent.click(screen.getByRole("button", { name: "Save" }));
  expect(onSave).toHaveBeenCalledWith({ ...line, taxValue: "157360" });
});

it("does not save a line without a value", async () => {
  const onSave = show();
  await userEvent.clear(screen.getByLabelText("Value"));
  expect(screen.getByRole("status")).toHaveTextContent("Enter a value greater than 0.");
  expect(screen.getByRole("button", { name: "Save" })).toBeDisabled();
  await userEvent.type(screen.getByLabelText("Value"), "{Enter}");
  expect(onSave).not.toHaveBeenCalled();
});
