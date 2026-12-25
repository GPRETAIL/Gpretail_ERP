import { formatSaleBillNo } from "./posBillNumbers";
import api from "@/shared/api/apiClient";

const toNum = (value, fallback = 0) => {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : fallback;
};

// The short number a return is known by everywhere else: RR/ and its id. return_no is the long one (RET-MAIN-20261225-0002).
const returnNumber = (doc) => doc.display_return_no || (doc.id ? `RR/${doc.id}` : doc.return_no || "");

const LATEST_POS_DOCUMENT_META = {
  sale: { label: "POS Sale", deletePath: (id) => `/pos-sales/${id}` },
  return: { label: "POS Return", deletePath: null },
  touch_sale: { label: "Touch Sale", deletePath: null },
  // POS Old writes into the same pos_sales table via storeLegacy() -> store(), so it deletes
  // through the same route as a regular POS Sale.
  pos_old_sale: { label: "POS Old", deletePath: (id) => `/pos-sales/${id}` },
};

// PosSale stores its bill total as `grand_total` and PosReturn as `total_refund` - neither
// row shape has a plain `amount` field, which is what the Last Bill panel displays.
const resolveDocumentAmount = (type, row) =>
  type === "return" ? toNum(row?.total_refund, 0) : toNum(row?.grand_total, 0);

const normalizeLatestDocument = (type, row) => {
  if (!row) return null;
  const documentAt =
    row.return_at
    || row.sale_at
    || row.created_at
    || row.createdAt
    || null;
  return {
    type,
    documentAt,
    ...row,
    amount: resolveDocumentAmount(type, row),
  };
};

export const formatLatestPosDocumentNumber = (doc) => {
  if (!doc) return "";
  if (doc.type === "return") {
    return returnNumber(doc);
  }
  return formatSaleBillNo(doc.bill_no || doc.id);
};

export const formatLatestPosDocumentLabel = (doc) => {
  if (!doc) return "";
  const meta = LATEST_POS_DOCUMENT_META[doc.type] || LATEST_POS_DOCUMENT_META.sale;
  if (doc.type === "return") {
    return `${meta.label} ${returnNumber(doc)}`;
  }
  return `${meta.label} ${formatSaleBillNo(doc.bill_no || doc.id)}`;
};

export const getLatestPosDocumentFetchPath = (doc) => {
  if (!doc?.id) return "";
  switch (doc.type) {
    case "return":
      return `/pos-returns/${doc.id}`;
    case "touch_sale":
      return `/touch-sales/${doc.id}`;
    case "pos_old_sale":
      // POS Old writes into the same pos_sales table via storeLegacy() -> store(), and
      // pos-old-sales only has list/create routes registered, no single-record GET.
      return `/pos-sales/${doc.id}`;
    default:
      return `/pos-sales/${doc.id}`;
  }
};

export const getLatestPosDocumentDeletePath = (doc) => {
  const deletePath = LATEST_POS_DOCUMENT_META[doc?.type]?.deletePath;
  return deletePath ? deletePath(doc.id) : "";
};

export const loadLatestPosDocument = async () => {
  const response = await api.get("/pos-sales/latest-document");
  const row = response.data?.data;
  return row?.id ? normalizeLatestDocument(row.type, row) : null;
};