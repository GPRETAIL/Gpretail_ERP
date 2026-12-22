/* eslint-disable react-refresh/only-export-components */
import React, { createContext, useContext, useEffect, useState } from "react";
import { useSelector } from "react-redux";
import api from "@/shared/api/apiClient";
import { getRuntimeRoutingSnapshot, RUNTIME_ROUTING_CHANGED_EVENT, SYNC_STARTED_EVENT } from "@/shared/api/runtimeRouting";
import { backgroundRequestIdentity } from "@/shared/api/backgroundRequestIdentity";

const SyncStatusContext = createContext(null);

const POLL_INTERVAL_MS = 20000;
// While a sync runs, the footer follows it closely ("Syncing… 12 left").
const PROGRESS_POLL_MS = 2000;

const DEFAULT_STATE = {
  enabled: false,
  target: "cloud",
  healthy: false,
  catchingUp: false,
  progress: null,
  outboxPending: 0,
  outboxFailed: 0,
  paused: false,
};

export const SyncStatusProvider = ({ children }) => {
  const user = useSelector(state => state.auth.user);
  const token = useSelector(state => state.auth.token);
  const userId = user?.id;
  const identity = backgroundRequestIdentity(user, token);
  const [result, setResult] = useState(null);
  const status = result?.identity === identity ? result.status : DEFAULT_STATE;

  useEffect(() => {
    if (!userId) return;
    let alive = true;
    let pending = false;
    let enabled = true;
    let routingEnabled = getRuntimeRoutingSnapshot()?.enabled;
    let lastPollAt = 0;
    const controller = new AbortController();

    const refresh = async (force = false) => {
      if (document.visibilityState === "hidden" || pending) return;
      if (!force && Date.now() - lastPollAt < (enabled ? POLL_INTERVAL_MS : 300000)) return;
      pending = true;
      lastPollAt = Date.now();
      try {
        const res = await api.get("/local-server-config", { signal: controller.signal });
        const data = res.data?.data || {};
        if (!alive) return;
        enabled = Boolean(data.enabled);

        const routing = getRuntimeRoutingSnapshot();
        setResult({ identity, status: {
          enabled: Boolean(data.enabled) || Boolean(routing.runningOnLocalConnector && routing.enabled),
          target: routing.currentTarget === "local" ? "local" : "cloud",
          healthy: Boolean(routing.localHealthy),
          catchingUp: Boolean(routing.localReachable && routing.handshakeState === "catching_up"),
          progress: data.sync_progress || null,
          outboxPending: Number(data.outbox_pending || 0),
          outboxFailed: Number(data.outbox_failed || 0),
          paused: Boolean(data.sync_paused),
        } });
        if (data.sync_progress) followProgress(); // Defined below; set up before any answer arrives.
      } catch {
        // Non-critical: leave the previous status in place rather than flashing to a wrong state.
      } finally { pending = false; }
    };

    refresh();
    const timer = setInterval(refresh, POLL_INTERVAL_MS);

    // A local<->cloud switch (a failed health check, or a request failing over mid-flight) is
    // exactly the moment this status needs to be right -- reflect it the instant it happens
    // rather than leaving the footer showing the stale target for up to POLL_INTERVAL_MS.
    // outboxPending/outboxFailed aren't carried by this event, so they keep showing their
    // last-polled values until the next refresh() rather than being reset here.
    const onRoutingChanged = () => {
      if (!alive) return;
      const routing = getRuntimeRoutingSnapshot();
      setResult((prev) => {
        const previous = prev?.identity === identity ? prev.status : DEFAULT_STATE;
        return { identity, status: {
          ...previous,
          // An on-prem counter that failed over shows it even while its own server can't say so.
          enabled: previous.enabled || Boolean(routing.runningOnLocalConnector && routing.enabled),
          target: routing.currentTarget === "local" ? "local" : "cloud",
          healthy: Boolean(routing.localHealthy),
          catchingUp: Boolean(routing.localReachable && routing.handshakeState === "catching_up"),
        } };
      });

      // Only when local failover was switched on or off: this event also fires when nothing changed (every page load).
      if (typeof routing.enabled === "boolean" && routing.enabled !== routingEnabled) {
        routingEnabled = routing.enabled;
        void refresh(true);
      }
    };
    // While the server reports a sync in progress (or one was just started here), ask only for that every 2 s.
    let progressTimer = null;
    const followProgress = () => {
      if (progressTimer || !alive) return;
      progressTimer = setInterval(async () => {
        if (document.visibilityState === "hidden") return;
        try {
          const res = await api.get("/local-server-config/progress", { signal: controller.signal });
          if (!alive) return;
          const progress = res.data?.data || null;
          setResult((prev) => ({ identity, status: { ...(prev?.identity === identity ? prev.status : DEFAULT_STATE), progress } }));
          if (!progress) {
            clearInterval(progressTimer);
            progressTimer = null;
            void refresh(true); // The new waiting count once it is done.
          }
        } catch {
          // Keep the last shown progress; the 20-second check corrects it.
        }
      }, PROGRESS_POLL_MS);
    };
    const onSyncStarted = () => followProgress();
    const onVisible = () => { if (document.visibilityState !== "hidden") void refresh(); };
    window.addEventListener(RUNTIME_ROUTING_CHANGED_EVENT, onRoutingChanged);
    window.addEventListener(SYNC_STARTED_EVENT, onSyncStarted);
    document.addEventListener("visibilitychange", onVisible);

    return () => {
      alive = false;
      controller.abort();
      clearInterval(timer);
      window.removeEventListener(RUNTIME_ROUTING_CHANGED_EVENT, onRoutingChanged);
      window.removeEventListener(SYNC_STARTED_EVENT, onSyncStarted);
      if (progressTimer) clearInterval(progressTimer);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [identity, userId]);

  return <SyncStatusContext.Provider value={status}>{children}</SyncStatusContext.Provider>;
};

export const useSyncStatus = () => {
  const ctx = useContext(SyncStatusContext);
  if (!ctx) throw new Error("useSyncStatus must be used within SyncStatusProvider");
  return ctx;
};
