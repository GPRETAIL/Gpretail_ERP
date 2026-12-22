import { Avatar } from "@mui/material";

const initials = (name) => {
  const words = String(name || "").trim().split(/\s+/).filter(Boolean);
  return words.length ? `${[...words[0]][0]}${words.length > 1 ? [...words.at(-1)][0] : ""}`.toUpperCase() : "?";
};

/** The user's photo, or their initials when there is none (or it does not load). */
export default function UserAvatar({ name, picture, sx }) {
  return <Avatar src={picture || undefined} alt={name} slotProps={{ img: { referrerPolicy: "no-referrer" } }} sx={sx}>{initials(name)}</Avatar>;
}
