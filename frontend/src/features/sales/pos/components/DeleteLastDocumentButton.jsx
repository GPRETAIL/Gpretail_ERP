import { useState } from "react";
import { IconButton } from "@mui/material";
import { Trash2 } from "lucide-react";
import { toast } from "react-toastify";
import api from "@/shared/api/apiClient";
import ConfirmDialog from "@/shared/components/ConfirmDialog";
import { formatLatestPosDocumentNumber, getLatestPosDocumentDeletePath } from "../utils/posLatestDocument";
import { formatMoney } from "../utils/posSalesUtils";

/**
 * The bin beside the last saved document. It shows the store's newest bill, which can be another counter's, so the
 * question names the bill and its amount before anything is deleted. A saved return has no cancel on the server.
 */
export default function DeleteLastDocumentButton({ document, onDeleted }) {
  const [asking, setAsking] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const path = getLatestPosDocumentDeletePath(document);
  const number = formatLatestPosDocumentNumber(document);

  const remove = async () => {
    setAsking(false);
    setDeleting(true);
    try {
      await api.delete(path);
      toast.success(`Bill ${number} deleted. Its items are back in stock.`);
      await onDeleted();
    } catch (err) {
      toast.error(err?.response?.data?.message || "The bill was not deleted. Check the connection and try again.");
    } finally {
      setDeleting(false);
    }
  };

  return (
    <>
      {/* The span keeps the reason readable: a disabled button shows no title. */}
      <span title={path ? "Delete the last saved bill" : "A saved return cannot be cancelled"}>
        <IconButton
          type="button"
          size="small"
          aria-label="Delete the last saved bill"
          disabled={deleting || !path}
          onClick={() => setAsking(true)}
          sx={{ color: "error.main", "&:hover": { color: "error.dark" }, "&.Mui-disabled": { color: "text.disabled" } }}
        >
          <Trash2 size={16} />
        </IconButton>
      </span>
      <ConfirmDialog
        open={asking}
        title={`Delete bill ${number}?`}
        message={`Bill ${number} for ₹${formatMoney(document?.amount || 0)} is the last bill saved in this store, at any counter. Deleting it removes it from the sales and GST reports and puts its items back in stock. This cannot be undone.`}
        confirmLabel="Delete bill"
        onConfirm={remove}
        onCancel={() => setAsking(false)}
      />
    </>
  );
}
