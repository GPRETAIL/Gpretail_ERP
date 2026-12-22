import { useEffect, useState } from "react";
import { flushSync } from "react-dom";

const STEP = 150;

/**
 * Draws a long table a part at a time: the first rows at once, more as the marker below them scrolls into view.
 * Printing draws them all. Returns the rows to draw and the ref for a marker row placed after them (null when all are drawn).
 */
export default function useGrowingRows(rows) {
  const [count, setCount] = useState(STEP);
  const [marker, setMarker] = useState(null);
  const canWatch = typeof IntersectionObserver !== "undefined";
  const more = canWatch && count < rows.length;

  useEffect(() => {
    if (!marker || !more) return undefined;
    // A new observer after each step reports at once if the marker is still in view.
    const observer = new IntersectionObserver((entries) => {
      if (entries.some((entry) => entry.isIntersecting)) setCount((current) => current + STEP);
    }, { scrollMargin: "600px" });
    observer.observe(marker);
    return () => observer.disconnect();
  }, [marker, more, count]);

  useEffect(() => {
    if (!more) return undefined;
    const drawAll = () => flushSync(() => setCount(rows.length));
    window.addEventListener("beforeprint", drawAll);
    return () => window.removeEventListener("beforeprint", drawAll);
  }, [more, rows.length]);

  return { shown: more ? rows.slice(0, count) : rows, markerRef: more ? setMarker : null };
}
