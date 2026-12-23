import { useCallback, useEffect, useRef, useState } from "react";
import api from "@/shared/api/apiClient";
import { messageOf } from "../utils/stockAudit";

const RETRY_MS = 4000;
const newKey = () => (crypto.randomUUID ? crypto.randomUUID() : "10000000-1000-4000-8000-100000000000".replace(/[018]/g, (c) => (Number(c) ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(c) / 4)))).toString(16)));
const read = (key) => {
  try { return JSON.parse(localStorage.getItem(key)) || []; } catch { return []; }
};

/**
 * Sends counts one after the other in the order they were scanned, so a fast scanner never waits for the server.
 * What is not sent yet is kept on this device: a lost connection or a closed page sends it later. Each count carries its
 * own key, so sending one twice counts it once.
 */
export default function useCountQueue(auditId, { onCounted, onRefused, onChoose }) {
  const storageKey = `stock-audit-counts:${auditId}`;
  const queue = useRef(null);
  const busy = useRef(null);
  const timer = useRef(null);
  const handlers = useRef({ onCounted, onRefused, onChoose });
  const [waiting, setWaiting] = useState(() => read(storageKey).length);
  const [offline, setOffline] = useState(false);
  useEffect(() => { handlers.current = { onCounted, onRefused, onChoose }; });

  const save = useCallback(() => {
    setWaiting(queue.current.length);
    try { localStorage.setItem(storageKey, JSON.stringify(queue.current)); } catch { /* Storage blocked: kept in memory only. */ }
  }, [storageKey]);

  // One sender at a time: leaving the page (or opening another audit) ends the current one.
  const send = useCallback(async () => {
    if (busy.current) return;
    const run = {};
    busy.current = run;
    while (busy.current === run && queue.current?.length) {
      const entry = queue.current[0];
      let result;
      try {
        result = { data: (await api.post(`/stock-audits/${auditId}/count`, entry)).data };
      } catch (error) {
        result = { error };
      }
      if (busy.current !== run) return;
      const status = result.error?.response?.status;
      if (result.error && (!status || status >= 500 || status === 429 || status === 401)) {
        setOffline(true);
        await new Promise((resolve) => { timer.current = setTimeout(resolve, RETRY_MS); });
        continue;
      }
      setOffline(false);
      queue.current = queue.current.filter((item) => item.client_key !== entry.client_key);
      save();
      if (!result.error) handlers.current.onCounted?.(result.data.data, result.data.warning);
      else if (result.error.response.data?.code === "CHOOSE_SIZE") handlers.current.onChoose?.(result.error.response.data.data, entry);
      else handlers.current.onRefused?.(messageOf(result.error, "This item could not be counted."), entry);
    }
    if (busy.current === run) busy.current = null;
  }, [auditId, save]);

  useEffect(() => {
    queue.current = read(storageKey);
    void send();
    return () => { clearTimeout(timer.current); busy.current = null; };
  }, [send, storageKey]);

  const add = useCallback((entry) => {
    queue.current = [...(queue.current || []), { ...entry, client_key: newKey() }];
    save();
    void send();
  }, [save, send]);

  return { add, waiting, offline };
}
