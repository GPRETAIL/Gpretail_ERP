import api from "@/shared/api/apiClient";

/** What billing screens use as a service's stock: always enough (matches Product::SERVICE_STOCK on the server). */
export const SERVICE_STOCK = 999999;

/** Active services (stitching, alteration) as billable rows. They have no stock and no barcode label. */
export async function fetchServiceRows() {
  try {
    const res = await api.get("/services");
    return (res.data?.data || []).map((service) => ({
      id: `service:${service.id}`,
      productId: service.id,
      variantId: null,
      barcode: service.code || "",
      productName: service.name,
      qty: SERVICE_STOCK,
      cost: 0,
      price: Number(service.selling_price || 0),
      tax: Number(service.tax_rate || 0),
      taxName: service.tax_name || "",
      taxType: service.tax_type || "",
      taxInclusive: Boolean(service.tax_inclusive),
      hsnCode: service.hsn_code || "",
      isService: true,
    }));
  } catch {
    return [];
  }
}
