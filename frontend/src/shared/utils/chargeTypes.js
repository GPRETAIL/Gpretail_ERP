/** What a tax line on a purchase or dealer invoice is for. Only a label: it does not change the amounts. */
const CHARGE_TYPE_GROUPS = [
  { label: "Base Amount", options: [{ label: "Base Amount", value: "Amount" }] },
  {
    label: "Taxes",
    options: [
      { label: "Tax", value: "Tax" },
      { label: "Cess", value: "Cess" },
      { label: "TCS", value: "TCS" },
    ],
  },
  {
    label: "Discounts",
    options: [
      { label: "Discount", value: "Discount" },
      { label: "Discount on Discount", value: "OnDiscount" },
      { label: "Agent Discount", value: "Agnt Discount" },
      { label: "Agent Commission", value: "Agnt Comm" },
    ],
  },
  {
    label: "Charges",
    options: [
      { label: "Service Charge", value: "Service" },
      { label: "Courier Charge", value: "Courier" },
      { label: "Packing Charge", value: "Packing" },
      { label: "Freight Charge", value: "Fright" },
      { label: "Insurance", value: "Insurance" },
    ],
  },
  {
    label: "Other",
    options: [
      { label: "Rounding Adjustment", value: "Rounding" },
      { label: "Job Work Charge", value: "Job Work" },
    ],
  },
];

export const CHARGE_TYPE_DIALOG_OPTIONS = CHARGE_TYPE_GROUPS.flatMap((group, index) => [
  { label: group.label, disabled: true },
  { divider: true, value: `divider-${index}` },
  ...group.options,
]);

const LABELS = new Map(CHARGE_TYPE_GROUPS.flatMap((group) => group.options).map((option) => [option.value, option.label]));

export const chargeTypeLabel = (value) => LABELS.get(value) || "";
