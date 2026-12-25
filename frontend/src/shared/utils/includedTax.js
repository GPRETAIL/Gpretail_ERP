const round2 = (value) => Math.round((Number(value) + Number.EPSILON) * 100) / 100;

/** The tax inside an amount that already has it, to the paisa, and the amount without it. The same sum as the server's LineTax. */
export const splitIncludedTax = (amount, percent) => {
  const value = round2(Math.max(0, Number(amount) || 0));
  const tax = round2(value - value / (1 + Math.max(0, Number(percent) || 0) / 100));
  return { tax, net: round2(value - tax) };
};
