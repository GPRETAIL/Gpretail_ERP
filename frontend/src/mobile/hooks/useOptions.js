import { useEffect, useState } from "react";
import api from "@/shared/api/apiClient";

/** Loads a short list (taxes, transports) for a dropdown. Lists come back either bare or paginated. */
export default function useOptions(url, params) {
  const [rows, setRows] = useState([]);
  const key = JSON.stringify(params || {});
  useEffect(() => {
    let live = true;
    api.get(url, { params: JSON.parse(key) })
      .then((res) => {
        const data = res.data?.data;
        if (live) setRows(Array.isArray(data) ? data : data?.data || []);
      })
      .catch(() => live && setRows([]));
    return () => { live = false; };
  }, [url, key]);
  return rows;
}

export const taxRate = (tax) => Number(tax?.rate ?? tax?.tax_percentage ?? 0);
