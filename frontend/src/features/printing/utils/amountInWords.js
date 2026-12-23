const ONES = ["", "One", "Two", "Three", "Four", "Five", "Six", "Seven", "Eight", "Nine", "Ten", "Eleven", "Twelve", "Thirteen",
  "Fourteen", "Fifteen", "Sixteen", "Seventeen", "Eighteen", "Nineteen"];
const TENS = ["", "", "Twenty", "Thirty", "Forty", "Fifty", "Sixty", "Seventy", "Eighty", "Ninety"];

const words = (n) => {
  if (n < 20) return ONES[n];
  if (n < 100) return [TENS[Math.floor(n / 10)], ONES[n % 10]].filter(Boolean).join(" ");
  const [size, name] = n >= 1e7 ? [1e7, "Crore"] : n >= 1e5 ? [1e5, "Lakh"] : n >= 1000 ? [1000, "Thousand"] : [100, "Hundred"];
  return [words(Math.floor(n / size)), name, words(n % size)].filter(Boolean).join(" ");
};

/** 1250.5 -> "Rupees One Thousand Two Hundred Fifty and Fifty Paise Only" (lakh and crore, as used in India). */
export const amountInWords = (value) => {
  const paise = Math.round(Math.abs(Number(value) || 0) * 100);
  const rupees = Math.floor(paise / 100);
  const rest = paise % 100;
  return `${Number(value) < 0 && paise ? "Minus " : ""}Rupees ${words(rupees) || "Zero"}${rest ? ` and ${words(rest)} Paise` : ""} Only`;
};
