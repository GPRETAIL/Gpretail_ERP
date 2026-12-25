import { useEffect, useRef, useState } from "react";
import { deleteRecords } from "@/shared/utils/deleteRecords";

// Shared confirmation and partial-failure handling for master list bulk deletion.
export default function useMasterBulkDelete({ endpoint, setSelectedRows, onDeleted }) {
  const [confirmation, setConfirmation] = useState(null);
  const pending = useRef(false);
  const currentEndpoint = useRef(endpoint);
  useEffect(() => { currentEndpoint.current = endpoint; }, [endpoint]);

  const requestDelete = (keys) => {
    if (!pending.current && keys.length) setConfirmation({ endpoint, keys: [...keys] });
  };
  const confirmDelete = async () => {
    if (pending.current || !confirmation) return;
    pending.current = true;
    const { endpoint: target, keys } = confirmation;
    setConfirmation(null);
    try {
      // The ones that could not be deleted stay selected.
      await deleteRecords(keys.map(id => ({ id, url: `${target}/${encodeURIComponent(id)}` })), handled => {
        if (currentEndpoint.current !== target || !handled.length) return;
        const done = new Set(handled.map(({ id }) => id));
        setSelectedRows(previous => previous.filter(id => !done.has(id)));
        onDeleted();
      });
    } finally {
      pending.current = false;
    }
  };

  return { confirmation, requestDelete, confirmDelete, cancelDelete: () => setConfirmation(null) };
}
