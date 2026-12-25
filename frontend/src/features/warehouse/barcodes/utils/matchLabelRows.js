/** The line, or the size of a line, that a saved label was made for. */
const lineOf = (row) => {
  if (row?.inventory_item_id) return String(row.inventory_item_id);
  if (!row?.direct_purchase_item_id) return "";
  const size = row.jump_detail_index;
  return `${row.direct_purchase_item_id}${size === null || size === undefined ? "" : `:${size}`}`;
};

/**
 * The saved labels of each line: Map(sourceItemId => labels). A label belongs to the line it was made for. Only labels
 * whose line is gone (a purchase gets new lines when it is edited) are matched by product, size and price.
 */
export default function matchLabelRows(items, rows, itemKey, rowKey) {
  const lines = new Set(items.flatMap((item) => [item.sourceItemId, item.primaryInventoryItemId].filter(Boolean).map(String)));
  const byLine = new Map();
  const byGoods = new Map();
  rows.forEach((row) => {
    const line = lineOf(row);
    const [groups, key] = lines.has(line) ? [byLine, line] : [byGoods, rowKey(row)];
    if (!key) return;
    groups.set(key, [...(groups.get(key) || []), row]);
  });
  const matched = new Map();
  items.forEach((item) => {
    const labels = byLine.get(String(item.sourceItemId)) || byLine.get(String(item.primaryInventoryItemId || "")) || byGoods.get(itemKey(item));
    if (labels) matched.set(item.sourceItemId, labels);
  });
  return matched;
}
