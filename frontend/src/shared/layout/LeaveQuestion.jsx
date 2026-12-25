import { useEffect, useState } from "react";
import { Button, Dialog, DialogActions, DialogContent, DialogContentText, DialogTitle } from "@mui/material";
import { setLeaveAsker, unsavedMessage } from "./posFocus";

/** The one question asked before typed work is lost. Closing or reloading the browser tab shows the browser's own. */
export default function LeaveQuestion() {
  const [question, setQuestion] = useState(null);
  const [open, setOpen] = useState(false);

  useEffect(() => setLeaveAsker((next) => {
    setQuestion(next);
    setOpen(true);
  }), []);

  useEffect(() => {
    const warn = (event) => {
      if (!unsavedMessage()) return;
      event.preventDefault();
      event.returnValue = "";
    };
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, []);

  return (
    <Dialog open={open} onClose={() => setOpen(false)} maxWidth="xs" fullWidth>
      <DialogTitle>Leave without saving?</DialogTitle>
      <DialogContent>
        <DialogContentText>{question?.message}</DialogContentText>
      </DialogContent>
      <DialogActions>
        <Button onClick={() => setOpen(false)} variant="contained" autoFocus>Stay</Button>
        <Button onClick={() => { setOpen(false); question.leave(); }} color="error">Leave and discard</Button>
      </DialogActions>
    </Dialog>
  );
}
