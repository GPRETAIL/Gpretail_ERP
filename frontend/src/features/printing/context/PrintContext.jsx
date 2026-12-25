/* eslint-disable react-refresh/only-export-components */
import React, { createContext, useCallback, useContext, useEffect, useRef, useState } from "react";
import { useSelector } from "react-redux";
import { toast } from "react-toastify";
import {
  connectLocalPrinterService,
  detectLocalPrinterService,
  disconnectLocalPrinterService,
  getServicePrinters,
  isLocalPrinterServiceConnected,
  printWithLocalService,
} from "@/features/printing/utils/localPrinterService";
import { loadSalesReceiptCustomization } from "@/features/sales/customisation/utils/salesReceiptCustomisation";
import { readPageSetup } from "@/features/printing/utils/documentDesign";
import { buildEscposReceiptJob, isEscposReceiptEligible } from "@/features/printing/utils/escposReceiptBuilder";

const PrintContext = createContext(null);

// The bundled service has one IPv4 loopback endpoint.
const DETECT_TIMEOUT_MS = 3000;
const DETECT_RETRY_DELAYS = [2000, 5000, 15000];

const STATUS = {
  QUEUED: "queued",
  PRINTING: "printing",
  DONE: "done",
  FAILED: "failed",
  CANCELLED: "cancelled",
};

const shouldRenderReceiptAsImage = (job) =>
  Boolean(
    job?.receiptData &&
      String(job?.html || "").trim() &&
      /receipt/i.test(String(job?.docType || ""))
  );

// The receipt says which paper it was built for; the store's setting answers for callers that don't.
const isA4Receipt = (job, customization) =>
  String(job?.receiptData?.paperSize || customization?.receiptWidthInches || "").toUpperCase() === "A4";

const resolvePrinterFunction = (job, a4 = false) => {
  const explicit = String(job?.printerFunction || "").trim().toLowerCase();
  if (explicit) return explicit;
  if (a4) return "a4";
  if (/receipt/i.test(String(job?.docType || ""))) return "receipt";
  return "a4";
};

// Names the printer for an A4 bill, because connectors installed before 2.1 send every bill to the receipt printer.
const a4PrinterConfig = (service) => {
  const route = (service?.printerRoutes || []).find((r) => String(r?.printer_function || "").toLowerCase() === "a4");
  const name = route?.printer_name || service?.selectedPrinterName;
  return name ? { printer_name: name, printer_type: "a4" } : null;
};

let jobCounter = 0;

export const PrintProvider = ({ children }) => {
  const authUser = useSelector((state) => state.auth.user);
  const [localPrintingEnabled, setLocalPrintingEnabledState] = useState(() => localStorage.getItem("vynerix.localPrintingEnabled") !== "false");
  const [printer, setPrinter] = useState(null); // service info
  const [serviceDetected, setServiceDetected] = useState(false);
  const [jobs, setJobs] = useState([]);
  const processingRef = useRef(false);
  const printerRef = useRef(null);
  useEffect(() => { printerRef.current = printer; }, [printer]);
  const cancelledRef = useRef(new Set());
  const setLocalPrintingEnabled = useCallback((enabled) => {
    localStorage.setItem("vynerix.localPrintingEnabled", String(enabled));
    setLocalPrintingEnabledState(enabled);
    if (!enabled) { void disconnectLocalPrinterService(); setPrinter(null); setServiceDetected(false); }
  }, []);

  const connectPrinter = useCallback(async ({ silent = false } = {}) => {
    const info = await connectLocalPrinterService();
    let printerInfo = {
      printers: [],
      selectedPrinterName: "",
      selectedPrinterNames: [],
      selectedTransport: "printer",
      selectedBluetoothDeviceName: "",
      printerRoutes: [],
    };
    try {
      printerInfo = await getServicePrinters();
    } catch (err) {
      // The service counts as connected even if the printer-list action is unsupported, but
      // swallowing this silently is what hid a hard ReferenceError here for three days -- the
      // page reported "connected" while showing an empty printer list.
      console.error("Printer service connected but returned no printer list:", err);
    }

    const next = {
      ...info,
      type: "local_service",
      name: info?.name || "Vynerix Printer Service",
      printers: Array.isArray(printerInfo?.printers) ? printerInfo.printers : [],
      selectedPrinterName: String(printerInfo?.selectedPrinterName || "").trim(),
      selectedPrinterNames: Array.isArray(printerInfo?.selectedPrinterNames)
        ? printerInfo.selectedPrinterNames
        : [],
      selectedTransport: String(printerInfo?.selectedTransport || "printer").trim() || "printer",
      selectedBluetoothDeviceName: String(printerInfo?.selectedBluetoothDeviceName || "").trim(),
      printerRoutes: Array.isArray(printerInfo?.printerRoutes) ? printerInfo.printerRoutes : [],
      connectedAt: Date.now(),
    };
    setPrinter(next);
    setServiceDetected(true);
    if (!silent) toast.success(`${next.name} connected`);
    return next;
  }, []);

  const ensurePrinterSession = useCallback(async () => {
    if (!localPrintingEnabled) throw new Error("Local printing is disabled. Use browser printing or enable the connector in Printing Configuration.");
    if (printer && isLocalPrinterServiceConnected()) return printer;

    const detected = await detectLocalPrinterService({ timeoutMs: DETECT_TIMEOUT_MS });
    setServiceDetected(detected);
    if (!detected) {
      throw new Error(
        "Printer connector is not available on this machine. Install or start the local printer service."
      );
    }

    return connectPrinter({ silent: true });
  }, [connectPrinter, printer, localPrintingEnabled]);

  const disconnect = useCallback(async () => {
    if (!printer) return;
    await disconnectLocalPrinterService();
    toast.info(`${printer.name || "Printer service"} disconnected`);
    setPrinter(null);
  }, [printer]);

  const sessionConnected = !!printer;
  const connected = localPrintingEnabled && (sessionConnected || serviceDetected);

  // Detection used to run exactly once at mount. If the connector was still starting -- or the
  // operator launched it after opening the app -- `connected` stayed false for the whole session
  // and every receipt silently fell back to the browser's print dialog. Re-probe while
  // disconnected, and again whenever the tab regains focus.
  useEffect(() => {
    if (!localPrintingEnabled) return;
    let cancelled = false;
    let timer = null;
    let probing = false;
    let attempt = 0;

    const probe = async () => {
      if (cancelled || probing || document.visibilityState === "hidden" || isLocalPrinterServiceConnected()) return;
      probing = true;
      try {
        const detected = await detectLocalPrinterService({ timeoutMs: DETECT_TIMEOUT_MS });
        if (cancelled) return;
        setServiceDetected(detected);
        if (detected && !isLocalPrinterServiceConnected()) {
          await connectPrinter({ silent: true });
        }
      } catch {
        if (!cancelled) setServiceDetected(false);
      } finally { probing = false; }
    };

    const schedule = () => {
      clearTimeout(timer);
      if (cancelled || attempt >= DETECT_RETRY_DELAYS.length || isLocalPrinterServiceConnected() || document.visibilityState === "hidden") return;
      timer = setTimeout(async () => {
        if (!isLocalPrinterServiceConnected()) {
          await probe();
        }
        schedule();
      }, DETECT_RETRY_DELAYS[attempt++]);
    };

    const onFocus = () => {
      if (document.visibilityState === "hidden") { clearTimeout(timer); timer = null; return; }
      if (!probing && !isLocalPrinterServiceConnected() && attempt < DETECT_RETRY_DELAYS.length) {
        clearTimeout(timer);
        void probe().then(schedule);
      }
    };

    void probe().then(schedule);
    document.addEventListener("visibilitychange", onFocus);

    return () => {
      cancelled = true;
      if (timer) clearTimeout(timer);
      document.removeEventListener("visibilitychange", onFocus);
    };
  }, [connectPrinter, localPrintingEnabled]);

  const updateJob = useCallback((jobId, patch) => {
    setJobs((prev) => prev.map((j) => (j.id === jobId ? { ...j, ...patch } : j)));
  }, []);

  // A job that failed stays, with its Retry button, until it is retried or cleared.
  const cleanupJobs = useCallback(() => {
    const cutoff = Date.now() - 8000;
    setJobs((prev) =>
      prev.filter(
        (j) =>
          j.status === STATUS.QUEUED ||
          j.status === STATUS.PRINTING ||
          j.status === STATUS.FAILED ||
          j.createdAt > cutoff
      )
    );
  }, []);

  const processQueue = useCallback(
    async (queue) => {
      if (processingRef.current) return;
      processingRef.current = true;

      for (const job of queue) {
        if (cancelledRef.current.has(job.id)) {
          updateJob(job.id, { status: STATUS.CANCELLED });
          cancelledRef.current.delete(job.id);
          continue;
        }

        const totalCopies = job.totalCopies || 1;
        updateJob(job.id, { status: STATUS.PRINTING, currentCopy: 1, totalCopies });

        try {
          let html = job.html;
          let receiptData = job.receiptData;
          let label = job.label;
          let escposHandled = false;
          const a4 = Boolean(readPageSetup(job.html)) // any document in the store's own design
            || (shouldRenderReceiptAsImage(job) && isA4Receipt(job, loadSalesReceiptCustomization(job.companyId)));

          if (a4) {
            // Full sheets. No fallback to the plain receipt below: that one is for a paper roll.
            const { renderPrintableHtmlToPages } = await import("@/features/printing/utils/renderPrintableHtml");
            html = "";
            receiptData = null;
            label = {
              kind: "rendered_sheet_v1",
              jobName: String(job.label || "Invoice").trim() || "Invoice",
              pages: await renderPrintableHtmlToPages(job.html, { upright: true }),
            };
          }

          if (!a4 && shouldRenderReceiptAsImage(job)) {
            try {
              const customization = loadSalesReceiptCustomization(job.companyId);
              if (isEscposReceiptEligible(job.receiptData, customization)) {
                const kind = /return/i.test(String(job.docType || "")) ? "return" : "sale";
                const escposJob = buildEscposReceiptJob(job.receiptData, customization, {
                  kind,
                  jobName: String(job.label || "Receipt").trim() || "Receipt",
                });
                html = "";
                receiptData = null;
                label = escposJob;
                escposHandled = true;
              }
            } catch (escposErr) {
              // Falls through to the existing image-render attempt below - printing can only get
              // faster or stay exactly as reliable as it is today, never worse.
              console.error("ESC/POS fast-path receipt build failed, falling back to rendered image:", escposErr);
            }
          }

          if (!a4 && !escposHandled && shouldRenderReceiptAsImage(job)) {
            try {
              // Native ESC/POS jobs never need the large HTML rasterizer.
              // Load it only when a receipt actually requires image printing.
              const { renderPrintableHtmlToImageJob } = await import("@/features/printing/utils/renderPrintableHtml");
              const rendered = await renderPrintableHtmlToImageJob(job.html);
              if (rendered?.imageDataUrl) {
                html = "";
                receiptData = null;
                label = {
                  kind: "rendered_sheet_v1",
                  jobName: String(job.label || "Receipt").trim() || "Receipt",
                  imageDataUrl: rendered.imageDataUrl,
                  pageWidthMm: rendered.pageWidthMm,
                  pageHeightMm: rendered.pageHeightMm,
                };
              }
            } catch (renderErr) {
              // Falls through to the bare structured receipt payload below (no store info, no
              // barcode/QR, no format styling) - surface this loudly rather than silently
              // degrading to a receipt that looks nothing like the customization preview.
              console.error("Receipt image rasterization failed, falling back to plain structured print:", renderErr);
            }
          }

          await printWithLocalService({
            html,
            receiptData,
            label,
            copies: totalCopies,
            docType: job.docType || "generic",
            companyId: job.companyId,
            printerConfig: job.printerConfig || (a4 ? a4PrinterConfig(printerRef.current) : null),
            printerFunction: resolvePrinterFunction(job, a4),
            user: {
              id: authUser?.id,
              name: authUser?.name,
              email: authUser?.email,
            },
          });

          updateJob(job.id, {
            status: STATUS.DONE,
            completedCopies: totalCopies,
            currentCopy: totalCopies,
          });
        } catch (err) {
          const message = err?.message || "Print failed";
          const statusUnknown = /did not respond|connection closed|disconnected/i.test(message);
          updateJob(job.id, {
            status: STATUS.FAILED,
            statusUnknown,
            error: statusUnknown ? `Print status unknown. Check the printer before reprinting. ${message}` : message,
            completedCopies: 0,
            currentCopy: 1,
          });
          toast.error(`Print error: ${message}`);
        }
      }

      processingRef.current = false;
      setJobs(previous => [...previous]);
      setTimeout(cleanupJobs, 10000);
    },
    [authUser, cleanupJobs, updateJob]
  );

  const enqueue = useCallback(
    ({
      html,
      receiptData,
      label = "Print Job",
      copies = 1,
      docType = "generic",
      companyId,
      printerConfig,
      printerFunction,
    }) => {
      const job = {
        id: `pj-${++jobCounter}`,
        html,
        receiptData,
        label,
        docType,
        companyId,
        printerConfig,
        printerFunction,
        totalCopies: Math.max(1, Number(copies) || 1),
        currentCopy: 0,
        completedCopies: 0,
        status: STATUS.QUEUED,
        error: null,
        createdAt: Date.now(),
      };

      setJobs(previous => [...previous, job]);

      return job.id;
    },
    []
  );

  useEffect(() => {
    const queued = jobs.filter(job => job.status === STATUS.QUEUED);
    if (!processingRef.current && queued.length) void processQueue(queued);
  }, [jobs, processQueue]);

  const printReceipt = useCallback(
    async (
      receiptData,
      {
        html = "",
        label = "Receipt",
        copies = 1,
        docType = "generic",
        companyId,
        printerConfig,
        printerFunction,
      } = {}
    ) => {
      if (!connected) {
        try {
          await ensurePrinterSession();
        } catch (err) {
          toast.error(
            err?.message ||
              "Printer service is not connected. Connect it in Settings > Printing Configuration."
          );
          return null;
        }
      }
      return enqueue({
        html,
        receiptData,
        label,
        copies,
        docType,
        companyId,
        printerConfig,
        printerFunction,
      });
    },
    [connected, enqueue, ensurePrinterSession]
  );

  const printHtml = useCallback(
    async (
      html,
      {
        label = "Document",
        copies = 1,
        docType = "generic",
        companyId,
        printerConfig,
        receiptData,
        printerFunction,
        quiet = false,
      } = {}
    ) => {
      if (!connected) {
        try {
          await ensurePrinterSession();
        } catch (err) {
          // A caller with its own fallback (the phone's print dialog) asks for no error toast.
          if (quiet) return null;
          toast.error(
            err?.message ||
              "Printer service is not connected. Connect it in Settings > Printing Configuration."
          );
          return null;
        }
      }
      return enqueue({
        html,
        receiptData,
        label,
        copies,
        docType,
        companyId,
        printerConfig,
        printerFunction,
      });
    },
    [connected, enqueue, ensurePrinterSession]
  );

  const cancelJob = useCallback((jobId) => {
    cancelledRef.current.add(jobId);
    setJobs((prev) =>
      prev.map((j) => {
        if (j.id !== jobId) return j;
        if (j.status === STATUS.QUEUED) return { ...j, status: STATUS.CANCELLED };
        return j;
      })
    );
  }, []);

  const clearFinished = useCallback(() => {
    setJobs((prev) =>
      prev.filter((j) => j.status === STATUS.QUEUED || j.status === STATUS.PRINTING)
    );
  }, []);

  // Re-submits a failed job's original content as a fresh queued job - everything enqueue() needs
  // is already sitting on the stored job object from when it was first submitted.
  const retryJob = useCallback((jobId) => {
    const job = jobs.find((j) => j.id === jobId);
    if (!job) return;
    if (!window.confirm("Check the printer first: this job may already have printed. Print another copy?")) return;
    setJobs((prev) => prev.filter((j) => j.id !== jobId)); // the new job takes its place
    enqueue({
      html: job.html,
      receiptData: job.receiptData,
      label: job.label,
      copies: job.totalCopies,
      docType: job.docType,
      companyId: job.companyId,
      printerConfig: job.printerConfig,
      printerFunction: job.printerFunction,
    });
  }, [jobs, enqueue]);

  const browserPrintJob = useCallback(async (jobId) => {
    const job = jobs.find(entry => entry.id === jobId);
    if (!job?.html) { toast.info("Open the original document and use its browser Print option."); return; }
    if (!window.confirm("Check whether the receipt already printed before opening browser printing.")) return;
    try {
      const { browserPrintHtml } = await import("@/features/printing/utils/posSaleReceiptPrinter");
      browserPrintHtml(job.html, { copies: job.totalCopies || 1 });
      toast.info("Browser print dialog opened. Confirm the printer and paper size there.");
    } catch (error) { toast.error(error.message || "Unable to open browser printing"); }
  }, [jobs]);

  const activeJobs = jobs.filter(
    (j) => j.status === STATUS.QUEUED || j.status === STATUS.PRINTING
  );
  const hasActiveJobs = activeJobs.length > 0;
  const currentJob = jobs.find((j) => j.status === STATUS.PRINTING) || null;

  const value = {
    printer,
    localPrintingEnabled,
    setLocalPrintingEnabled,
    browserPrintJob,
    connected,
    sessionConnected,
    serviceDetected,
    connectPrinter,
    disconnect,
    jobs,
    activeJobs,
    hasActiveJobs,
    currentJob,
    printReceipt,
    printHtml,
    cancelJob,
    retryJob,
    clearFinished,
    STATUS,
    printerConnected: connected,
    queuePrintHtml: printHtml,
  };

  return <PrintContext.Provider value={value}>{children}</PrintContext.Provider>;
};

export const usePrintContext = () => {
  const ctx = useContext(PrintContext);
  if (!ctx) throw new Error("usePrintContext must be used within PrintProvider");
  return ctx;
};
