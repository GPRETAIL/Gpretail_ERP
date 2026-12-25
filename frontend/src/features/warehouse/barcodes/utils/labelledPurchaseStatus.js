/** The status a purchase gets once its goods are labelled. Read fresh: one already completed (here or on another screen) stays completed. */
export const labelledPurchaseStatus = async (api, purchaseId) => {
  const purchase = (await api.get(`/direct-purchases/${purchaseId}`)).data?.data;
  const status = String(purchase?.invoice_workflow_status || "").trim().toLowerCase();
  return status === "invoice_completed" ? "invoice_completed" : "invoice_progress";
};
