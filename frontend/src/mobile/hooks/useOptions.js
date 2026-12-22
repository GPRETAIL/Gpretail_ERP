import { useEffect, useState } from "react";
import api from "@/shared/api/apiClient";
import fetchAllRows from "@/shared/api/fetchAllRows";

/** Loads a short list (taxes, transports) for a dropdown. Lists come back either bare or paginated. */
export default function useOptions(url, params) {
  const [rows, setRows] = useState([]);
  const key = JSON.stringify(params || {});
  useEffect(() => {
    let live = true;
    const { all, ...rest } = JSON.parse(key);
    const load = all ? fetchAllRows(url, { params: rest }) : api.get(url, { params: rest }).then((res) => {
      const data = res.data?.data;
      return Array.isArray(data) ? data : data?.data || [];
    });
    load.then((data) => live && setRows(data))
      .catch(() => live && setRows([]));
    return () => { live = false; };
  }, [url, key]);
  return rows;
}

export const taxRate = (tax) => Number(tax?.rate ?? tax?.tax_percentage ?? 0);
