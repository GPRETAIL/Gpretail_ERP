/** A list row that is switched off, for the `off` mark of an option. */
export const isSwitchedOff = (row) => row?.is_active === false || row?.is_active === 0;

/**
 * The choices a drop-down offers for the value it holds now. A switched off choice is left out unless it is the one
 * chosen. A typed or imported name that is not in the list is added, so it still shows and stays selected; a number is
 * a record's id (its list is still loading, or it is gone) and is never shown as a name.
 */
export default function optionsWith(options = [], value = "") {
  const chosen = String(value ?? "");
  const offered = options.filter((option) => !(option.off || isSwitchedOff(option.raw)) || String(option.value) === chosen);
  const typed = chosen && Number.isNaN(Number(chosen)) && !offered.some((option) => String(option.value ?? option.label) === chosen);
  return typed ? [...offered, { value, label: value }] : offered;
}
