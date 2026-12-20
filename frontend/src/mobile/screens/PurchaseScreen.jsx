import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import { EMPTY_ARRAY } from "@/shared/utils/emptyValues";
import React, { useState, useEffect, useCallback, useMemo } from "react";
import { Search, Filter, Plus, LayoutGrid } from "lucide-react";
import PurchaseCreateMenu from "../components/PurchaseCreateMenu";
import { Box, Typography } from "@mui/material";
import api from "@/shared/api/apiClient";
import { SkeletonTransList } from "../components/SkeletonCards";

const money = (n) =>
  "₹ " +
  Number(n || 0).toLocaleString("en-IN", {
    minimumFractionDigits: 0,
    maximumFractionDigits: 0,
  });

const formatDate = (dateStr) => {
  if (!dateStr) return "";
  try {
    const d = new Date(dateStr);
    const months = ["Jan","Feb","Mar","Apr","May","Jun","Jul","Aug","Sep","Oct","Nov","Dec"];
    return `${d.getDate()} ${months[d.getMonth()]} ${d.getFullYear()}`;
  } catch {
    return dateStr;
  }
};

const formatYmd = (date) => {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
};

const DATE_RANGE_OPTIONS = [
  { id: "all", label: "All Time" },
  { id: "today", label: "Today" },
  { id: "week", label: "This Week" },
  { id: "month", label: "This Month" },
];

const mapStatus = (bill) => (bill.payment_status || bill.status || "unpaid").toLowerCase();

/**
 * Purchase Bills list screen - merges the two real purchase-bill sources
 * this ERP has (Direct Purchase entries and Invoices from the Transport
 * Entry -> Invoice -> Inventory Entry flow), since a bill can land in
 * either one depending on which workflow a store uses.
 */
export default function PurchaseScreen({ onNavigate, onOpenRecord }) {
  const [filter, setFilter] = useState("All");
  const [search, setSearch] = useState("");
  const [dateRange, setDateRange] = useState("all");
  const [showDateFilter, setShowDateFilter] = useState(false);
  const [showCreate, setShowCreate] = useState(false);

  const dateParams = useMemo(() => {
    if (dateRange === "all") return {};
    const now = new Date();
    let from = new Date();
    if (dateRange === "today") {
      from = now;
    } else if (dateRange === "week") {
      from = new Date(new Date().setDate(now.getDate() - 7));
    } else if (dateRange === "month") {
      from = new Date(now.getFullYear(), now.getMonth(), 1);
    }
    return { from: formatYmd(from), to: formatYmd(new Date()) };
  }, [dateRange]);

  const fetchList = useCallback(async ({ signal }) => {
      const params = { page: 1, limit: 30, search: search || undefined, ...dateParams };
      const [directRes, invoiceRes] = await Promise.allSettled([
        api.get("/direct-purchases", { params, signal }),
        api.get("/invoices", { params, signal }),
      ]);

      const extract = (res) => {
        if (res.status !== "fulfilled") return [];
        const data = res.value.data?.data;
        return Array.isArray(data) ? data : data?.data || data?.items || data?.results || [];
      };

      const directList = extract(directRes).map((b) => ({ ...b, _source: "direct" }));
      const invoiceList = extract(invoiceRes).map((b) => ({ ...b, _source: "invoice" }));

      const merged = [...directList, ...invoiceList].sort((a, b) => {
        const da = new Date(a.purchase_date || a.invoice_date || a.created_at || 0);
        const db = new Date(b.purchase_date || b.invoice_date || b.created_at || 0);
        return db - da;
      });

      return merged;
  }, [search, dateParams]);
  const { data: response, loading, reload: loadBills } = useAsyncQuery(fetchList);
  const bills = response || EMPTY_ARRAY;

  useEffect(() => {
    const handleNetworkRestored = () => {
      loadBills();
    };

    window.addEventListener("vx-network-restored", handleNetworkRestored);
    window.addEventListener("vx-pull-refresh", handleNetworkRestored);
    return () => {
      window.removeEventListener("vx-network-restored", handleNetworkRestored);
      window.removeEventListener("vx-pull-refresh", handleNetworkRestored);
    };
  }, [loadBills]);

  // Real payment_status values are UNPAID/PARTIAL/PAID on both sources -
  // there's no "draft" workflow state for either kind of purchase bill.
  const filtered = bills.filter((b) => {
    const status = mapStatus(b);
    if (filter === "Paid" && status !== "paid") return false;
    if (filter === "Unpaid" && status === "paid") return false;
    return true;
  });

  return (
    <Box>
      {/* Search & Filter */}
      <Box className="vx-search-row" sx={{ position: "relative" }}>
        <Box className="vx-search-input-wrap">
          <Search size={16} color="#94a3b8" />
          <Box
            component="input"
            type="text"
            placeholder="Search bills..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />
        </Box>
        <Box
          component="button"
          type="button"
          className="vx-filter-btn"
          sx={dateRange !== "all" ? { bgcolor: "#4f46e5", color: "#fff" } : undefined}
          aria-label="Filter by date"
          onClick={() => setShowDateFilter((v) => !v)}
        >
          <Filter size={17} />
        </Box>
        <Box
          component="button"
          type="button"
          className="vx-filter-btn"
          aria-label="Summary Layouts"
          title="Summary Layouts"
          onClick={() => onNavigate && onNavigate("purchase_summary")}
        >
          <LayoutGrid size={17} />
        </Box>

        {showDateFilter && (
          <Box sx={{ position: "absolute", right: 0, top: "100%", mt: 0.75, zIndex: 30, bgcolor: "#fff", border: "1px solid #e2e8f0", boxShadow: 8, borderRadius: "16px", p: 0.75, display: "flex", flexDirection: "column", gap: 0.25, minWidth: 140 }}>
            {DATE_RANGE_OPTIONS.map((opt) => (
              <Box
                component="button"
                key={opt.id}
                type="button"
                onClick={() => {
                  setDateRange(opt.id);
                  setShowDateFilter(false);
                }}
                sx={{
                  px: 1.5, py: 1, textAlign: "left", fontSize: 11.5, fontWeight: 700, borderRadius: "12px", transition: "all 0.15s",
                  bgcolor: dateRange === opt.id ? "#eef2ff" : "transparent",
                  color: dateRange === opt.id ? "#4f46e5" : "#475569",
                  "&:hover": dateRange === opt.id ? {} : { bgcolor: "#f8fafc" },
                }}
              >
                {opt.label}
              </Box>
            ))}
          </Box>
        )}
      </Box>

      {/* Filter Tabs */}
      <Box className="vx-filter-tabs">
        {["All", "Paid", "Unpaid"].map((t) => (
          <Box
            component="button"
            key={t}
            type="button"
            className={`vx-filter-pill ${filter === t ? "active" : ""}`}
            onClick={() => setFilter(t)}
          >
            {t}
          </Box>
        ))}
      </Box>

      {/* Bills List */}
      {loading ? (
        <SkeletonTransList count={4} />
      ) : filtered.length === 0 ? (
        <Box className="vx-card" sx={{ textAlign: "center" }}>
          <Typography component="p" sx={{ fontSize: 14, color: "#94a3b8" }}>No purchase bills found</Typography>
        </Box>
      ) : (
        <Box>
          {filtered.map((bill) => {
            const id = bill.invoice_no || bill.purchase_no || `BILL-${bill.id}`;
            const supplier = bill.supplier_name || bill.supplier?.name || "Supplier";
            const date = formatDate(bill.purchase_date || bill.invoice_date || bill.created_at);
            const amount = bill.total_amount || bill.grand_total || 0;
            const status = mapStatus(bill);

            return (
              <Box component="button" type="button" key={`${bill._source}-${bill.id || id}`} className="vx-trans-card" aria-label={`Open bill ${id}`}
                onClick={() => onOpenRecord?.("purchase", bill.id, bill._source)} sx={{ width: "100%", textAlign: "left", cursor: "pointer" }}>
                <Box className="vx-trans-left">
                  <Box component="span" className="vx-trans-id">{id}</Box>
                  <Box component="span" className="vx-trans-meta">{supplier}</Box>
                  <Box component="span" className="vx-trans-meta">{date}</Box>
                </Box>
                <Box className="vx-trans-right">
                  <Box component="span" className="vx-trans-amount">{money(amount)}</Box>
                  <Box component="span" className={`vx-pill-badge ${status}`}>{status}</Box>
                </Box>
              </Box>
            );
          })}
        </Box>
      )}

      {/* FAB */}
      <Box
        component="button"
        type="button"
        className="vx-fab-btn"
        title="New purchase"
        aria-label="New purchase"
        onClick={() => setShowCreate(true)}
      >
        <Plus size={26} />
      </Box>
      <PurchaseCreateMenu open={showCreate} onClose={() => setShowCreate(false)} onNavigate={onNavigate} />
    </Box>
  );
}
