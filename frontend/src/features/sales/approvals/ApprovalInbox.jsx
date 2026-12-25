import { TYPE } from "@/shared/theme/typeScale";
import PageHeader from "@/shared/components/PageHeader";
import useAsyncQuery from "@/shared/hooks/useAsyncQuery";
import React, { useCallback, useMemo, useState } from "react";
import { CheckCircle2, Eye, RotateCcw, Search, X } from "lucide-react";
import { toast } from "react-toastify";
import { useNavigate } from "react-router-dom";
import api from "@/shared/api/apiClient";
import fetchAllRows from "@/shared/api/fetchAllRows";
import AsyncSearchSelect from "@/shared/components/AsyncSearchSelect";
import { Box, Stack, Typography, TextField, MenuItem, IconButton, Button, Table, TableHead, TableBody, TableRow, TableCell, alpha } from "@mui/material";
import { FIELD_HEIGHT, muiFieldSx } from "@/shared/theme/formControlSizes";
import LoadingSkeleton from "@/shared/components/LoadingSkeleton";

const mapCustomerOption = (row) => ({
  value: String(row.id),
  id: String(row.id),
  label: `${row.name || "Unnamed"}${row.phone ? ` (${row.phone})` : ""}`,
  name: row.name || "Unnamed",
});

/** The list is filtered by product name, so each name is one choice. */
const addProductOptions = (options, rows) => {
  const names = new Map(options.map((option) => [option.id.toLowerCase(), option]));
  (rows || []).forEach((row) => {
    const name = String(row.name || "").trim();
    if (name && !names.has(name.toLowerCase())) names.set(name.toLowerCase(), { id: name, value: name, name });
  });
  return [...names.values()];
};

const formatMoney = (value) =>
  Number(value || 0).toLocaleString("en-IN", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });

const formatDateTime = (value) => {
  if (!value) return "-";
  const dt = new Date(value);
  return Number.isNaN(dt.getTime()) ? "-" : dt.toLocaleString();
};

const toStatus = (value) => String(value || "").trim().toLowerCase();

const ApprovalInbox = () => {
  const navigate = useNavigate();

  const [filters, setFilters] = useState({
    product: "",
    customerId: "",
    status: "",
  });
  const [customers, setCustomers] = useState([]);
  const [products, setProducts] = useState([]);
  const [appliedFilters, setAppliedFilters] = useState({ product: "", customerId: "", status: "" });

  const [viewOpen, setViewOpen] = useState(false);
  const [selectedSale, setSelectedSale] = useState(null);
  const [loadingDetails, setLoadingDetails] = useState(false);
  const [actingId, setActingId] = useState(null);
  const [actingAction, setActingAction] = useState("");

  // customers is only ever seeded with a small batch (see loadFilters below) -- this hits
  // /customers' own ?search= endpoint for anything beyond that.
  const handleAsyncCustomerSearch = useCallback(async (query) => {
    const trimmed = String(query || "").trim();
    if (!trimmed) return [];
    try {
      const res = await api.get("/customers", { params: { search: trimmed, limit: 20 } });
      const mapped = (res.data?.data || []).map(mapCustomerOption);
      if (mapped.length) {
        setCustomers((prev) => {
          const existingIds = new Set(prev.map((c) => c.value));
          const newOnes = mapped.filter((c) => !existingIds.has(c.value));
          return newOnes.length ? [...prev, ...newOnes] : prev;
        });
      }
      return mapped;
    } catch {
      return [];
    }
  }, []);

  // The first 200 products are loaded with the page; a search finds any other.
  const handleAsyncProductSearch = useCallback(async (query) => {
    const trimmed = String(query || "").trim();
    if (!trimmed) return [];
    try {
      const res = await api.get("/products", { params: { search: trimmed, limit: 20 } });
      setProducts((prev) => addProductOptions(prev, res.data?.data));
      return addProductOptions([], res.data?.data);
    } catch {
      return [];
    }
  }, []);

  const statusOptions = useMemo(
    () => [
      { value: "pending", label: "Pending" },
      { value: "approved", label: "Approved" },
      { value: "rejected", label: "Rejected" },
    ],
    []
  );

  const fetchFilters = useCallback(async ({ signal }) => {
    try {
      const [customersRes, productsRes] = await Promise.all([
        api.get("/customers", { signal, params: { limit: 300 } }).catch(() => ({ data: { data: [] } })),
        api.get("/products", { signal, params: { limit: 200 } }).catch(() => ({ data: { data: [] } })),
      ]);

      return {
        customers: (customersRes.data?.data || []).map(mapCustomerOption),
        products: addProductOptions([], productsRes.data?.data).sort((a, b) => a.name.localeCompare(b.name)),
      };
    } catch {
      toast.error("Failed to load inbox filters");
    }
  }, []);

  const { loading: loadingFilters } = useAsyncQuery(fetchFilters, { onSuccess: options => {
    if (options) { setCustomers(options.customers); setProducts(options.products); }
  } });
  const fetchSales = useCallback(async ({ signal }) => {
    const params = {};
    if (appliedFilters.product) params.product = appliedFilters.product;
    if (appliedFilters.customerId) params.customerId = appliedFilters.customerId;
    if (appliedFilters.status) params.status = appliedFilters.status;
    return fetchAllRows("/sales-on-approval", { signal, params });
  }, [appliedFilters]);
  const { data: resultRows, loading: searching, reload: reloadSales } = useAsyncQuery(fetchSales, {
    onError: () => toast.error("Failed to search approval inbox"),
  });
  const rows = resultRows || [];
  const runSearch = (overrideFilters = null) => {
    setAppliedFilters({ ...(overrideFilters || filters) });
    reloadSales();
  };

  const loadDetails = useCallback(async (id) => {
    if (!id) return;
    setLoadingDetails(true);
    try {
      const res = await api.get(`/sales-on-approval/${id}`);
      setSelectedSale(res.data?.data || null);
    } catch {
      toast.error("Failed to load sales on approval details");
      setSelectedSale(null);
    } finally {
      setLoadingDetails(false);
    }
  }, []);


  const handleResetFilters = async () => {
    const nextFilters = { product: "", customerId: "", status: "" };
    setFilters(nextFilters);
    await runSearch(nextFilters);
  };

  const handleView = async (rowId) => {
    setViewOpen(true);
    await loadDetails(rowId);
  };

  const handleApprove = async (row) => {
    if (!row?.id) return;
    if (toStatus(row.status) !== "pending") {
      toast.error("Only pending sales can be approved");
      return;
    }

    setActingId(row.id);
    setActingAction("approve");
    try {
      const res = await api.post(`/sales-on-approval/${row.id}/accept`);
      toast.success(res.data?.message || "Approved successfully");

      await runSearch();
      if (viewOpen && String(selectedSale?.id) === String(row.id)) {
        await loadDetails(row.id);
      }
      window.dispatchEvent(new Event("sales-on-approval-updated"));
    } catch (err) {
      toast.error(err?.response?.data?.message || "Failed to approve sale");
    } finally {
      setActingId(null);
      setActingAction("");
    }
  };

  const handleDecline = async (row) => {
    if (!row?.id) return;
    if (toStatus(row.status) !== "pending") {
      toast.error("Only pending sales can be declined");
      return;
    }

    setActingId(row.id);
    setActingAction("decline");
    try {
      const res = await api.post(`/sales-on-approval/${row.id}/reject`);
      toast.success(res.data?.message || "Declined successfully");

      await runSearch();
      if (viewOpen && String(selectedSale?.id) === String(row.id)) {
        await loadDetails(row.id);
      }
      window.dispatchEvent(new Event("sales-on-approval-updated"));
    } catch (err) {
      toast.error(err?.response?.data?.message || "Failed to decline sale");
    } finally {
      setActingId(null);
      setActingAction("");
    }
  };

  return (
    <Stack spacing={2} sx={{ minHeight: "100vh", bgcolor: "background.default", color: "text.primary" }}>
      <PageHeader
        onBack={() => navigate(-1)}
        backLabel="Back"
        title={<>
          <Typography component="span">Sales Approval Inbox</Typography>
        </>}
      />

      <Stack spacing={2} sx={{ p: 2, pb: 6 }}>
        <Box sx={{ bgcolor: "background.paper", border: "1px solid", borderColor: "divider", borderRadius: "7px", boxShadow: 1, p: 2 }}>
          <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", md: "repeat(12, 1fr)" }, gap: 1, alignItems: "end" }}>
            <Box sx={{ gridColumn: { md: "span 4" } }}>
              <Typography component="label" sx={{ display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary", mb: 0.5 }}>Product</Typography>
              <AsyncSearchSelect
                name="product"
                value={filters.product}
                onChange={(e) => setFilters((prev) => ({ ...prev, product: e.target.value }))}
                options={products}
                onAsyncSearch={handleAsyncProductSearch}
                placeholder="All products"
                searchPlaceholder="Search product..."
                disabled={loadingFilters}
              />
            </Box>

            <Box sx={{ gridColumn: { md: "span 4" } }}>
              <Typography component="label" sx={{ display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary", mb: 0.5 }}>Customer</Typography>
              <AsyncSearchSelect
                name="customerId"
                value={filters.customerId}
                onChange={(e) => setFilters((prev) => ({ ...prev, customerId: e.target.value }))}
                options={customers}
                onAsyncSearch={handleAsyncCustomerSearch}
                placeholder="All customers"
                searchPlaceholder="Search customer..."
              />
            </Box>

            <Box sx={{ gridColumn: { md: "span 2" } }}>
              <Typography component="label" sx={{ display: "block", fontSize: TYPE.label, fontWeight: 500, color: "text.secondary", mb: 0.5 }}>Status</Typography>
              <TextField
                select
                value={filters.status}
                onChange={(e) => setFilters((prev) => ({ ...prev, status: e.target.value }))}
                size="small"
                fullWidth
                sx={muiFieldSx}
              >
                <MenuItem value="">All status</MenuItem>
                {statusOptions.map((row) => (
                  <MenuItem key={row.value} value={row.value}>
                    {row.label}
                  </MenuItem>
                ))}
              </TextField>
            </Box>

            <Box sx={{ gridColumn: { md: "span 1" } }}>
              <Button
                onClick={() => runSearch()}
                className="glass-btn glass-btn-primary"
                fullWidth
                sx={{ height: FIELD_HEIGHT, minHeight: FIELD_HEIGHT, display: "inline-flex", alignItems: "center", justifyContent: "center" }}
                title="Search"
              >
                <Search size={16} />
              </Button>
            </Box>

            <Box sx={{ gridColumn: { md: "span 1" } }}>
              <Button
                onClick={handleResetFilters}
                className="glass-btn glass-btn-secondary"
                fullWidth
                sx={{ height: FIELD_HEIGHT, minHeight: FIELD_HEIGHT, display: "inline-flex", alignItems: "center", justifyContent: "center" }}
                title="Reset"
              >
                <RotateCcw size={16} />
              </Button>
            </Box>
          </Box>
        </Box>

        <Box sx={{ bgcolor: "background.paper", border: "1px solid", borderColor: "divider", borderRadius: "7px", boxShadow: 1, overflowX: "auto" }}>
          <Box sx={{ px: 2, py: 1.5, borderBottom: 1, borderColor: "divider", bgcolor: "action.hover", fontSize: 12.25, fontWeight: 600, color: "text.secondary" }}>
            Approval Rows
          </Box>
          <Table sx={{ width: "100%", fontSize: 12.25 }}>
            <TableHead sx={{ bgcolor: (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.16 : 0.08), color: "text.secondary" }}>
              <TableRow>
                <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "left" }}>Approval No</TableCell>
                <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "left" }}>Date</TableCell>
                <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "left" }}>Customer</TableCell>
                <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "left" }}>Status</TableCell>
                <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "left" }}>Bill #</TableCell>
                <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>Amount</TableCell>
                <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>Action</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {rows.length === 0 ? (
                <TableRow>
                  <TableCell colSpan={7} sx={{ px: 1.5, py: 4, textAlign: "center", color: "text.disabled" }}>
                    {searching ? "Searching..." : "No entries found"}
                  </TableCell>
                </TableRow>
              ) : (
                rows.map((row) => (
                  <TableRow key={row.id} sx={{ "&:hover": { bgcolor: "action.hover" } }}>
                    <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, fontWeight: 600 }}>{row.approval_no}</TableCell>
                    <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1 }}>{formatDateTime(row.sale_at)}</TableCell>
                    <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1 }}>{row.customer_name || row.customer?.name || "-"}</TableCell>
                    <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textTransform: "capitalize" }}>{toStatus(row.status) || "-"}</TableCell>
                    <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1 }}>{row.bill_no || "-"}</TableCell>
                    <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>{formatMoney(row.amount || 0)}</TableCell>
                    <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1 }}>
                      <Stack direction="row" spacing={1} sx={{ justifyContent: "flex-end" }}>
                        <Button
                          onClick={() => handleView(row.id)}
                          className="glass-btn glass-btn-primary"
                          sx={{ display: "inline-flex", alignItems: "center" }}
                        >
                          <Eye size={14} style={{marginRight: 4}} />
                          View
                        </Button>
                        <Button
                          onClick={() => handleApprove(row)}
                          disabled={!!actingId || toStatus(row.status) !== "pending"}
                          className="glass-btn glass-btn-success"
                          sx={{ display: "inline-flex", alignItems: "center" }}
                        >
                          <CheckCircle2 size={14} style={{marginRight: 4}} />
                          {actingId === row.id && actingAction === "approve" ? "Approving..." : "Approve"}
                        </Button>
                        <Button
                          onClick={() => handleDecline(row)}
                          disabled={!!actingId || toStatus(row.status) !== "pending"}
                          className="glass-btn glass-btn-danger"
                          sx={{ display: "inline-flex", alignItems: "center" }}
                        >
                          <X size={14} style={{marginRight: 4}} />
                          {actingId === row.id && actingAction === "decline" ? "Declining..." : "Decline"}
                        </Button>
                      </Stack>
                    </TableCell>
                  </TableRow>
                ))
              )}
            </TableBody>
          </Table>
        </Box>
      </Stack>

      {viewOpen && (
        <Box sx={{ position: "fixed", inset: 0, zIndex: 50, bgcolor: "rgba(0,0,0,0.4)", display: "flex", alignItems: "center", justifyContent: "center", p: 2 }}>
          <Box sx={{ bgcolor: "background.paper", width: "100%", maxWidth: 1152, maxHeight: "90vh", borderRadius: "7px", boxShadow: 8, overflow: "hidden" }}>
            <Stack direction="row" sx={{ alignItems: "center", justifyContent: "space-between", px: 2, py: 1.5, borderBottom: 1, borderColor: "divider", bgcolor: "action.hover" }}>
              <Typography component="h2" sx={{ fontSize: 12.25, fontWeight: 600, color: "text.secondary" }}>Sales On Approval Details</Typography>
              <IconButton
                onClick={() => setViewOpen(false)}
                sx={{ color: "text.secondary" }}
                aria-label="Close details"
              >
                <X size={20} />
              </IconButton>
            </Stack>

            <Stack spacing={2} sx={{ p: 2, overflowY: "auto", maxHeight: "calc(90vh - 56px)", color: "text.primary" }}>
              {loadingDetails ? (
                <LoadingSkeleton variant="list" rows={3} label="Loading details" />
              ) : !selectedSale ? (
                <Typography sx={{ fontSize: 12.25, color: "text.secondary" }}>Unable to load details.</Typography>
              ) : (
                <>
                  <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", md: "repeat(3, 1fr)" }, gap: 1, fontSize: 12.25 }}>
                    <Stack direction="row" sx={{ justifyContent: "space-between", border: 1, borderColor: "divider", borderRadius: "3.5px", px: 1.5, py: 1 }}>
                      <Box component="span" sx={{ color: "text.secondary" }}>Approval No</Box>
                      <Box component="span" sx={{ fontWeight: 600 }}>{selectedSale.approval_no || "-"}</Box>
                    </Stack>
                    <Stack direction="row" sx={{ justifyContent: "space-between", border: 1, borderColor: "divider", borderRadius: "3.5px", px: 1.5, py: 1 }}>
                      <Box component="span" sx={{ color: "text.secondary" }}>Status</Box>
                      <Box component="span" sx={{ fontWeight: 600, textTransform: "capitalize" }}>{toStatus(selectedSale.status) || "-"}</Box>
                    </Stack>
                    <Stack direction="row" sx={{ justifyContent: "space-between", border: 1, borderColor: "divider", borderRadius: "3.5px", px: 1.5, py: 1 }}>
                      <Box component="span" sx={{ color: "text.secondary" }}>Bill No</Box>
                      <Box component="span" sx={{ fontWeight: 600 }}>{selectedSale.bill_no || "-"}</Box>
                    </Stack>
                    <Stack direction="row" sx={{ justifyContent: "space-between", border: 1, borderColor: "divider", borderRadius: "3.5px", px: 1.5, py: 1 }}>
                      <Box component="span" sx={{ color: "text.secondary" }}>Date</Box>
                      <Box component="span" sx={{ fontWeight: 600 }}>{formatDateTime(selectedSale.sale_at)}</Box>
                    </Stack>
                    <Stack direction="row" sx={{ justifyContent: "space-between", border: 1, borderColor: "divider", borderRadius: "3.5px", px: 1.5, py: 1 }}>
                      <Box component="span" sx={{ color: "text.secondary" }}>Total Qty</Box>
                      <Box component="span" sx={{ fontWeight: 600 }}>{selectedSale.total_qty || 0}</Box>
                    </Stack>
                    <Stack direction="row" sx={{ justifyContent: "space-between", border: 1, borderColor: "divider", borderRadius: "3.5px", px: 1.5, py: 1 }}>
                      <Box component="span" sx={{ color: "text.secondary" }}>Amount</Box>
                      <Box component="span" sx={{ fontWeight: 600 }}>{formatMoney(selectedSale.amount || 0)}</Box>
                    </Stack>
                  </Box>

                  <Stack spacing={0.5} sx={{ border: "1px solid", borderColor: "divider", borderRadius: "5.25px", p: 1.5, fontSize: 12.25 }}>
                    <Typography component="h2" sx={{ fontWeight: 600, color: "text.secondary" }}>Customer Details</Typography>
                    <Box sx={{ display: "grid", gridTemplateColumns: { xs: "1fr", md: "1fr 1fr" }, gap: 0.5 }}>
                      <Box>Name: {selectedSale.customer_name || selectedSale.customer?.name || "-"}</Box>
                      <Box>Mobile: {selectedSale.customer_mobile || selectedSale.customer?.phone || "-"}</Box>
                      <Box>Billing Name: {selectedSale.customer?.billing_name || "-"}</Box>
                      <Box>Email: {selectedSale.customer?.email || "-"}</Box>
                      <Box sx={{ gridColumn: { md: "span 2" } }}>Address: {selectedSale.customer?.address || "-"}</Box>
                    </Box>
                  </Stack>

                  <Box sx={{ border: "1px solid", borderColor: "divider", borderRadius: "5.25px", overflowX: "auto" }}>
                    <Table sx={{ width: "100%", fontSize: 12.25 }}>
                      <TableHead sx={{ bgcolor: "action.hover", color: "text.secondary" }}>
                        <TableRow>
                          <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "left" }}>Barcode</TableCell>
                          <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "left" }}>Product</TableCell>
                          <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "center" }}>Qty</TableCell>
                          <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>Price</TableCell>
                          <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>Tax %</TableCell>
                          <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>Discount</TableCell>
                          <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>Total</TableCell>
                        </TableRow>
                      </TableHead>
                      <TableBody>
                        {(selectedSale.items || []).length === 0 ? (
                          <TableRow>
                            <TableCell colSpan={7} sx={{ px: 1.5, py: 3, textAlign: "center", color: "text.disabled" }}>
                              No items found
                            </TableCell>
                          </TableRow>
                        ) : (
                          (selectedSale.items || []).map((item) => (
                            <TableRow key={item.id}>
                              <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1 }}>{item.barcode || "-"}</TableCell>
                              <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1 }}>{item.product_name || "-"}</TableCell>
                              <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "center" }}>{Number(item.quantity || 0)}</TableCell>
                              <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>{formatMoney(item.price || 0)}</TableCell>
                              <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>{Number(item.tax_rate || 0).toFixed(2)}</TableCell>
                              <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>{formatMoney(item.discount || 0)}</TableCell>
                              <TableCell sx={{ border: 1, borderColor: "divider", px: 1, py: 1, textAlign: "right" }}>{formatMoney(item.total || 0)}</TableCell>
                            </TableRow>
                          ))
                        )}
                      </TableBody>
                    </Table>
                  </Box>

                  <Stack direction="row" spacing={1} sx={{ alignItems: "center", justifyContent: "flex-end" }}>
                    <Button
                      type="button"
                      onClick={() => handleApprove(selectedSale)}
                      disabled={!!actingId || toStatus(selectedSale.status) !== "pending"}
                      className="glass-btn glass-btn-success"
                      sx={{ display: "inline-flex", alignItems: "center" }}
                    >
                      <CheckCircle2 size={14} style={{marginRight: 4}} />
                      {actingId === selectedSale.id && actingAction === "approve" ? "Approving..." : "Approve"}
                    </Button>
                    <Button
                      type="button"
                      onClick={() => handleDecline(selectedSale)}
                      disabled={!!actingId || toStatus(selectedSale.status) !== "pending"}
                      className="glass-btn glass-btn-danger"
                      sx={{ display: "inline-flex", alignItems: "center" }}
                    >
                      <X size={14} style={{marginRight: 4}} />
                      {actingId === selectedSale.id && actingAction === "decline" ? "Declining..." : "Decline"}
                    </Button>
                  </Stack>
                </>
              )}
            </Stack>
          </Box>
        </Box>
      )}
    </Stack>
  );
};

export default ApprovalInbox;
