// Pure helper, also used by vite.config.js for the .css files: no imports here.

/** Lines, shadows and names keep their size: a 1px line that becomes 1.25px looks blurred. */
const KEEP = /^(?:border(?!.*radius)|outline|box-shadow|text-shadow|content|font-family|filter|backdrop-filter|transition|animation|--vy-)/;
// A company's text size (typeScale.js) scales as a whole, its fallback included. Quoted text and url() are left alone.
const SIZE = /("[^"]*"|'[^']*'|url\([^)]*\))|(var\(--erp-font-[\w-]+(?:,[^()]*)?\))|(?<![\w.#-])(-?\d*\.?\d+)(px|rem)\b/g;

/** "12px 1px" becomes "calc(12px * var(--vy-scale, 1)) 1px". See uiScale.js for where --vy-scale comes from. */
export function scaleSizes(property, value) {
  if (KEEP.test(property) || typeof value !== "string") return value;
  return value.replace(SIZE, (match, quoted, fontSize, number, unit) => {
    if (quoted) return match;
    if (!fontSize && (Number(number) === 0 || (unit === "px" && Math.abs(Number(number)) <= 2))) return match;
    return `calc(${match} * var(--vy-scale, 1))`;
  });
}
