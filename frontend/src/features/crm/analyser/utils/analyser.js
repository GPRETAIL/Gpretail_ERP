export const count = (value) => Number(value || 0).toLocaleString("en-IN");
export const money = (value) => `${Number(value) < 0 ? "-" : ""}₹${Math.abs(Number(value) || 0).toLocaleString("en-IN", { maximumFractionDigits: 0 })}`;
export const dayOf = (value) => (value ? String(value).slice(0, 10).split("-").reverse().join("-") : "-");
/** "2026-10" as "Oct 2026". */
export const monthOf = (value) => new Date(`${value}-01T00:00:00`).toLocaleDateString("en-IN", { month: "short", year: "numeric" });

/** Each group in the order shown, with its colour and its rule in words. The rules are applied by the server (CustomerAnalyser). */
export const GROUPS = [
  ["champions", "success", (r) => `${r.champion_bills} or more bills${r.champion_spend > 0 ? ` and ${money(r.champion_spend)} or more spent` : ""}, the last one less than ${r.attention_days} days ago`],
  ["loyal", "success", (r) => `${r.loyal_bills} or more bills, the last one less than ${r.attention_days} days ago`],
  ["active", "info", (r) => `More than one bill, the last one less than ${r.attention_days} days ago`],
  ["new", "info", (r) => `First bill less than ${r.new_days} days ago`],
  ["attention", "warning", (r) => `Last bill ${r.attention_days} to ${r.risk_days - 1} days ago`],
  ["at_risk", "warning", (r) => `Last bill ${r.risk_days} to ${r.lost_days - 1} days ago`],
  ["lost", "error", (r) => `No bill for ${r.lost_days} days or more`],
  ["one_bill", "default", (r) => `One bill only, ${r.new_days} or more days ago`],
];

/** The server's own words for a refused request, or a plain fallback. */
export const messageOf = (error, fallback) => {
  const body = error?.response?.data;
  return Object.values(body?.errors || {})[0]?.[0] || body?.message || fallback;
};
