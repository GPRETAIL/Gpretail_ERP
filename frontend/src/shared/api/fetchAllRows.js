import { toast } from "react-toastify";
import api from "@/shared/api/apiClient";

/** Sent after each batch with the number of rows read so far (RowsLoadingNote shows it). */
export const ROWS_LOADING_EVENT = "vx:rows-loading";

const comparable = (value) => (typeof value === "string" ? value.toLowerCase() : value ?? "");

/** Newest-first batches joined back into the list's own order: { order_date: "desc" }. Ties keep the newest first. */
function inListOrder(rows, order) {
  const columns = Object.entries(order || {}).filter(([column]) => column !== "id");
  if (!columns.length) return rows;
  return rows.sort((left, right) => {
    for (const [column, direction] of columns) {
      const a = comparable(left?.[column]);
      const b = comparable(right?.[column]);
      if (a !== b) return (a < b ? -1 : 1) * (direction === "desc" ? -1 : 1);
    }
    return 0;
  });
}

/** Says so when the server left rows out of a list, instead of showing a short list as if it were the whole one. */
export function warnIfCutShort(res, message) {
  if (res?.data?.capped) toast.warn(message, { toastId: message });
}

/**
 * Every row of a list, for reports, exports and pickers that add up or search the whole of it. One reply holds at most
 * a batch, so this keeps asking (?before_id) until the server says that was the last. If any request fails the whole
 * load fails: a report must not show totals of half its rows. `onReply` gets each reply, for a total the server sends beside the rows.
 */
export default async function fetchAllRows(url, { params, signal, onReply } = {}) {
  const rows = [];
  let before = null;
  let order = null;
  for (;;) {
    const res = await api.get(url, { signal, params: { ...params, all: "true", batch: 1, ...(before ? { before_id: before } : {}) } });
    const batch = res.data?.data;
    if (Array.isArray(batch)) batch.forEach((row) => rows.push(row));
    order = res.data?.order || order;
    onReply?.(res.data);
    warnIfCutShort(res, "This list is too long to load in full. Some records and their amounts are left out.");
    const next = Number(res.data?.next_before_id) || null;
    if (!next) return inListOrder(rows, order);
    if (before && next >= before) throw new Error("The list did not move forward.");
    before = next;
    window.dispatchEvent(new CustomEvent(ROWS_LOADING_EVENT, { detail: rows.length }));
  }
}
