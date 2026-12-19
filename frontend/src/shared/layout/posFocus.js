import { createContext, useCallback, useContext, useEffect, useState } from "react";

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

// The billing screen tells the bar how many lines its open bill has, so Exit can ask before throwing them away.
let unsavedLines = () => 0;

/** Called by a billing screen with its current bill. */
export const useReportUnsavedBill = (lines) => {
  const count = Array.isArray(lines) ? lines.length : 0;
  useEffect(() => {
    const read = () => count;
    unsavedLines = read;
    return () => {
      if (unsavedLines === read) unsavedLines = () => 0;
    };
  }, [count]);
};

/** Lines in the open bill that leaving the screen would lose. */
export const unsavedBillLines = () => unsavedLines();
