import { Box } from "@mui/material";
import { count, dayOf, money } from "./analyser";

const right = (format) => (value) => <Box sx={{ textAlign: "right" }}>{value === null || value === undefined ? "-" : format(value)}</Box>;

const NUMBER = right(count);
const date = (key, label) => ({ key, label, render: dayOf, searchValue: (row) => dayOf(row[key]) });

// "Purchases" and not "Bills": the Excel export keeps columns named after bills as text, and these are numbers to add up.
export const CUSTOMER_COLUMNS = [
  { key: "name", label: "Customer" },
  { key: "phone", label: "Phone" },
  { key: "group", label: "Group" },
  date("last_visit", "Last visit"),
  { key: "days_since", label: "Days since", render: NUMBER },
  { key: "bills", label: "Purchases", render: NUMBER },
  { key: "spent", label: "Total spent", render: right(money) },
  { key: "average_bill", label: "Average purchase", render: right(money) },
  { key: "usual_gap", label: "Usual gap (days)", render: NUMBER },
  { key: "points", label: "Points", render: NUMBER },
  date("first_visit", "First visit"),
];

export const CELEBRATION_COLUMNS = [
  date("date", "Date"),
  { key: "event", label: "Event" },
  { key: "name", label: "Customer" },
  { key: "phone", label: "Phone" },
  { key: "points", label: "Points", render: NUMBER },
];

export const EXPIRING_COLUMNS = [
  { key: "name", label: "Customer" },
  { key: "phone", label: "Phone" },
  date("expires_at", "First expiry"),
  { key: "points", label: "Points expiring", render: NUMBER },
];
