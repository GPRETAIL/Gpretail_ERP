export const STATUS = {
  in_progress: ["Counting", "info"],
  review: ["Waiting for review", "warning"],
  approving: ["Approval not finished", "warning"],
  completed: ["Approved", "success"],
  reversing: ["Undo not finished", "warning"],
  reversed: ["Undone", "default"],
  cancelled: ["Cancelled", "default"],
};
// Audits saved before counting and approval existed carry their old status words.
export const statusOf = (status) => STATUS[String(status || "").toLowerCase()] || [String(status || "-"), "default"];

export const RESULTS = {
  matched: ["Matched", "success"],
  short: ["Short", "error"],
  excess: ["Excess", "info"],
  not_counted: ["Not counted", "warning"],
};

export const SCOPE_TYPES = [
  ["store", "Whole store"],
  ["brand", "One or more brands"],
  ["category", "One or more categories"],
  ["section", "One or more sections"],
];

export const scopeLabel = (audit) => audit?.scope?.label || "Whole store";
export const itemLabel = (line) => [line?.name, line?.size && `Size ${line.size}`, line?.design && `Design ${line.design}`].filter(Boolean).join(" · ");
export const qty = (value) => (value === null || value === undefined ? "-" : Number(value).toLocaleString("en-IN", { maximumFractionDigits: 3 }));
export const signed = (value) => (Number(value) > 0 ? `+${qty(value)}` : qty(value));
export const money = (value) => `${Number(value) < 0 ? "-" : ""}₹${Math.abs(Number(value) || 0).toLocaleString("en-IN", { maximumFractionDigits: 0 })}`;

/** The server's own words for a refused request, or a plain fallback. */
export const messageOf = (error, fallback) => {
  const body = error?.response?.data;
  return Object.values(body?.errors || {})[0]?.[0] || body?.message || fallback;
};

/** A line someone must decide on before approval: its stock moved while it was being counted. */
export const needsDecision = (line) => Boolean(line.moved && !line.decision);

/** Per result: how many lines, and the difference in pieces and value. */
export const totalsOf = (lines) => lines.reduce((sum, line) => {
  const entry = sum[line.result];
  entry.lines += 1;
  entry.pieces += Number(line.difference_qty) || 0;
  entry.value += Number(line.value) || 0;
  return sum;
}, Object.fromEntries(Object.keys(RESULTS).map((key) => [key, { lines: 0, pieces: 0, value: 0 }])));
