import { useEffect, useState } from "react";
import api from "@/shared/api/apiClient";

const EMPTY = new Map();
const num = (value) => {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : 0;
};

export const customerPriceKey = (productId, variantId) => `${productId}:${Number(variantId) || 0}`;

/** The customer's special price for a line: its variant's row, else the product's row, else null. */
export function specialPrice(map, productId, variantId) {
  if (!map?.size || !productId) return null;
  return map.get(customerPriceKey(productId, variantId)) ?? map.get(customerPriceKey(productId, 0)) ?? null;
}

/** Special prices of the picked customer, as a Map of "productId:variantId" => price. Empty with no customer. */
export function useCustomerPrices(customerId) {
  const [state, setState] = useState({ customerId: "", map: EMPTY });
  useEffect(() => {
    if (!customerId) return undefined;
    let cancelled = false;
    api.get(`/customers/${customerId}/prices`)
      .then((res) => {
        const map = new Map((res.data?.data || []).map((row) => [customerPriceKey(row.product_id, row.variant_id), num(row.price)]));
        if (!cancelled) setState({ customerId: String(customerId), map });
      })
      .catch(() => { if (!cancelled) setState({ customerId: String(customerId), map: EMPTY }); });
    return () => { cancelled = true; };
  }, [customerId]);
  return customerId && state.customerId === String(customerId) ? state.map : EMPTY;
}

/**
 * Puts the customer's prices on the bill. A line keeps its catalogue price in catalogPrice; a line whose price the
 * cashier typed over (price differs from listPrice) is left as it is. Returns the same array when nothing changes.
 */
export function repriceLines(lines, map) {
  let changed = false;
  const next = lines.map((line) => {
    if (line.isGift || line.isReturnDisplayLine || line.isExchangeReturn || !line.productId) return line;
    const listPrice = line.listPrice ?? line.price;
    if (num(line.price) !== num(listPrice)) return line;
    const catalog = line.catalogPrice ?? listPrice;
    const special = specialPrice(map, line.productId, line.variantId);
    const price = special ?? num(catalog);
    if (num(line.price) === price && line.catalogPrice !== undefined && Boolean(line.specialPrice) === (special !== null)) return line;
    changed = true;
    return { ...line, catalogPrice: catalog, price, listPrice: price, specialPrice: special !== null };
  });
  return changed ? next : lines;
}
