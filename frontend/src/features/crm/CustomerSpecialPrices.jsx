import { useCallback, useEffect, useRef, useState } from "react";
import { Save, Trash2 } from "lucide-react";
import { toast } from "react-toastify";
import { Box, Button, IconButton, Stack, Table, TableBody, TableCell, TableHead, TableRow, TextField, Typography } from "@mui/material";
import api from "@/shared/api/apiClient";
import AsyncSearchSelect from "@/shared/components/AsyncSearchSelect";
import LoadingSkeleton from "@/shared/components/LoadingSkeleton";

const toNum = (value) => {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : 0;
};
const firstPrice = (...values) => values.map(toNum).find((value) => value > 0) ?? 0;

/** CRM > Customer profile > Special prices: products this customer buys at their own price. */
export default function CustomerSpecialPrices({ customerId }) {
  const [rows, setRows] = useState([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [dirty, setDirty] = useState(false);
  const found = useRef(new Map());

  useEffect(() => {
    let cancelled = false;
    api.get(`/customers/${customerId}/prices`)
      .then((res) => { if (!cancelled) setRows((res.data?.data || []).map((row) => ({ ...row, price: String(row.price) }))); })
      .catch(() => { if (!cancelled) toast.error("Could not load this customer's special prices. Try again."); })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, [customerId]);

  const searchProducts = useCallback(async (query) => {
    try {
      const res = await api.get("/products", { params: { mode: "dropdown", search: query, limit: 30 } });
      return (res.data?.data || []).map((product) => {
        found.current.set(String(product.id), product);
        return { value: String(product.id), label: product.code ? `${product.name} (${product.code})` : product.name };
      });
    } catch {
      return [];
    }
  }, []);

  const addProduct = (event) => {
    const product = found.current.get(String(event.target.value));
    if (!product) return;
    if (rows.some((row) => String(row.product_id) === String(product.id) && !row.variant_id)) {
      toast.info(`${product.name} is already in the list.`);
      return;
    }
    const listPrice = firstPrice(product.selling_price, product.mrp);
    setRows((prev) => [...prev, { product_id: product.id, variant_id: null, product_name: product.name, product_code: product.code, list_price: listPrice, price: String(listPrice) }]);
    setDirty(true);
  };

  const setPrice = (index, value) => {
    setRows((prev) => prev.map((row, at) => (at === index ? { ...row, price: value } : row)));
    setDirty(true);
  };
  const remove = (index) => {
    setRows((prev) => prev.filter((_, at) => at !== index));
    setDirty(true);
  };

  const save = async () => {
    if (rows.some((row) => row.price === "" || toNum(row.price) < 0)) {
      toast.error("Enter a price for every product, or remove it from the list.");
      return;
    }
    setSaving(true);
    try {
      const res = await api.put(`/customers/${customerId}/prices`, {
        prices: rows.map((row) => ({ product_id: row.product_id, variant_id: row.variant_id || null, price: toNum(row.price) })),
      });
      setRows((res.data?.data || []).map((row) => ({ ...row, price: String(row.price) })));
      setDirty(false);
      toast.success("Special prices saved.");
    } catch (error) {
      const errors = error?.response?.data?.errors;
      toast.error((errors && Object.values(errors)[0]?.[0]) || error?.response?.data?.message || "Could not save the special prices. Try again.");
    } finally {
      setSaving(false);
    }
  };

  if (loading) return <LoadingSkeleton variant="list" rows={4} label="Loading special prices" />;

  return (
    <Stack spacing={1.5}>
      <Typography sx={{ fontSize: "inherit", color: "text.secondary" }}>
        When this customer is picked on the POS Sales screen or on a dealer sales invoice, these products are billed at the price set here.
        Products not in the list are billed at their normal price. Selling at this price does not count as a discount.
      </Typography>
      <Stack direction={{ xs: "column", sm: "row" }} spacing={1} sx={{ alignItems: { sm: "center" } }}>
        <Box sx={{ width: { xs: "100%", sm: 360 } }}>
          <AsyncSearchSelect name="specialPriceProduct" value="" onChange={addProduct} options={[]} onAsyncSearch={searchProducts}
            placeholder="Add a product" searchPlaceholder="Search by name, code or barcode" />
        </Box>
        <Box sx={{ flex: 1 }} />
        <Button className="glass-btn glass-btn-primary" onClick={save} disabled={saving || !dirty}>
          <Save size={12} style={{ marginRight: 4 }} /> {saving ? "Saving..." : "Save"}
        </Button>
      </Stack>
      <Box sx={{ bgcolor: "background.paper", borderRadius: "7px", border: "1px solid", borderColor: "divider", overflow: "auto" }}>
        <Table size="small" sx={{ "& th, & td": { fontSize: "inherit" } }}>
          <TableHead sx={{ bgcolor: "action.hover" }}>
            <TableRow>
              <TableCell>Product</TableCell>
              <TableCell align="right">Normal price</TableCell>
              <TableCell align="right" sx={{ width: 160 }}>Special price</TableCell>
              <TableCell align="right">Difference</TableCell>
              <TableCell sx={{ width: 48 }} />
            </TableRow>
          </TableHead>
          <TableBody>
            {rows.length === 0 ? (
              <TableRow><TableCell colSpan={5} align="center" sx={{ py: 3, color: "text.secondary" }}>No special prices. Add a product to set one.</TableCell></TableRow>
            ) : rows.map((row, index) => {
              const difference = toNum(row.price) - toNum(row.list_price);
              return (
                <TableRow key={`${row.product_id}:${row.variant_id || 0}`}>
                  <TableCell>
                    {row.product_name}
                    {row.product_code ? <Typography component="span" sx={{ fontSize: "inherit", color: "text.secondary" }}> ({row.product_code})</Typography> : null}
                    {row.variant_sku ? <Typography component="span" sx={{ fontSize: "inherit", color: "text.secondary" }}> · {row.variant_sku}</Typography> : null}
                  </TableCell>
                  <TableCell align="right">{toNum(row.list_price).toFixed(2)}</TableCell>
                  <TableCell align="right">
                    <TextField size="small" type="number" value={row.price} onChange={(event) => setPrice(index, event.target.value)}
                      slotProps={{ htmlInput: { min: 0, step: "0.01", style: { textAlign: "right" }, "aria-label": `Special price for ${row.product_name}` } }} sx={{ width: 140 }} />
                  </TableCell>
                  <TableCell align="right" sx={{ color: difference < 0 ? "success.main" : difference > 0 ? "warning.main" : "text.secondary" }}>
                    {difference === 0 ? "—" : `${difference > 0 ? "+" : ""}${difference.toFixed(2)}`}
                  </TableCell>
                  <TableCell>
                    <IconButton size="small" aria-label={`Remove ${row.product_name}`} onClick={() => remove(index)}><Trash2 size={14} /></IconButton>
                  </TableCell>
                </TableRow>
              );
            })}
          </TableBody>
        </Table>
      </Box>
    </Stack>
  );
}
