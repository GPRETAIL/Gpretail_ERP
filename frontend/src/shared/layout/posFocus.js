import { createContext, useCallback, useContext, useEffect, useRef, useState } from "react";

/** The billing screens that take the whole window: no side menu, no top bar, only this slim bar and the status strip below. */
export const POS_FOCUS_PATHS = ["/sales/pos-sales", "/sales/touch-sales", "/sales/pos-old"];
const PREFERENCE_KEY = "vx:pos-focus";
export const POS_FOCUS_TITLES = { "/sales/pos-sales": "POS Sale", "/sales/touch-sales": "Touch Sale", "/sales/pos-old": "POS Old" };

/** Whether the person turned the full-window billing view off. On unless they chose otherwise; kept per browser. */
export const usePosFocusPreference = () => {
  const [on, setOn] = useState(() => {
    try {
      return localStorage.getItem(PREFERENCE_KEY) !== "off";
    } catch {
      return true;
    }
  });
  const update = useCallback((next) => {
    setOn(next);
    try {
      localStorage.setItem(PREFERENCE_KEY, next ? "on" : "off");
    } catch {
      // The choice only lasts until the page is reloaded.
    }
  }, []);
  return [on, update];
};

/** True while a billing screen is shown in the full-window view, so the page can drop its own back arrow and title:
 * the slim bar above already says where you are and holds Exit. */
export const PosFocusContext = createContext(false);
export const usePosFocusMode = () => useContext(PosFocusContext);

// What the open page would lose if it were left now: { lines, message(), discard() }. One page is open at a time.
const NOTHING = { lines: () => 0, message: () => "", discard: () => {} };
let open = NOTHING;
const report = (entry) => {
  open = entry;
  return () => {
    if (open === entry) open = NOTHING;
  };
};

/** Called by a billing screen with its current bill. */
export const useReportUnsavedBill = (lines) => {
  const count = Array.isArray(lines) ? lines.length : 0;
  useEffect(() => report({
    lines: () => count,
    message: () => (count > 0
      ? `This bill has ${count} ${count === 1 ? "item that is" : "items that are"} not saved. Leaving removes ${count === 1 ? "it" : "them"}. Stay to finish, save or hold the bill first.`
      : ""),
    discard: () => { open = NOTHING; },
  }), [count]);
};

// Things a person picks from a list or a calendar. Typing is seen through the input and change events.
const PICKED = "li, [role='option'], [role='gridcell'], [role='radio'], .MuiToggleButton-root";

/**
 * Called by an entry form: `what` is its name in plain words ("this supplier"), `values` everything it would lose.
 * Values the page fills in by itself (defaults, the next number, a loaded record) never count: only a difference
 * that is there after the person typed or picked something. Returns a function to call after saving, clearing or
 * loading a record: from then on the form counts as unchanged.
 */
export const useReportUnsavedForm = (what, values) => {
  const latest = useRef(values);
  const start = useRef(values);
  const touched = useRef(false);

  useEffect(() => {
    latest.current = values;
    if (!touched.current) start.current = values;
  });

  const markUnchanged = useCallback(() => {
    touched.current = false;
    start.current = latest.current;
  }, []);

  useEffect(() => {
    const touch = () => { touched.current = true; };
    const pick = (event) => {
      if (event.target?.closest?.(PICKED)) touch();
    };
    const press = (event) => {
      if (event.key === "Enter") touch();
    };
    document.addEventListener("input", touch, true);
    document.addEventListener("change", touch, true);
    document.addEventListener("mousedown", pick, true);
    document.addEventListener("click", pick, true);
    document.addEventListener("keydown", press, true);
    const changed = () => touched.current && JSON.stringify(latest.current) !== JSON.stringify(start.current);
    const stop = report({
      lines: () => 0,
      message: () => (changed() ? `What you entered for ${what} is not saved. Leaving removes it. Stay to finish and save it first.` : ""),
      discard: markUnchanged,
    });
    return () => {
      stop();
      document.removeEventListener("input", touch, true);
      document.removeEventListener("change", touch, true);
      document.removeEventListener("mousedown", pick, true);
      document.removeEventListener("click", pick, true);
      document.removeEventListener("keydown", press, true);
    };
  }, [what, markUnchanged]);

  return markUnchanged;
};

/** Lines in the open bill that leaving the screen would lose. */
export const unsavedBillLines = () => open.lines();

/** What leaving the open page would lose, as a sentence. Empty when nothing would be lost. */
export const unsavedMessage = () => open.message();

// Shows the question. Set by LeaveQuestion while it is on screen.
let ask = null;
export const setLeaveAsker = (show) => {
  ask = show;
  return () => {
    if (ask === show) ask = null;
  };
};

/** Runs `leave` at once when nothing would be lost, otherwise only after the person chose to leave. */
export const askBeforeLeaving = (leave) => {
  const message = unsavedMessage();
  if (!message || !ask) {
    leave();
    return;
  }
  const entry = open;
  ask({ message, leave: () => { entry.discard(); leave(); } });
};
