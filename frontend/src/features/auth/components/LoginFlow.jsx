import React, { useEffect, useRef, useState } from "react";
import { Avatar, Box, IconButton, Paper, Tooltip, Typography } from "@mui/material";
import { keyframes } from "@mui/material/styles";
import CloseRounded from "@mui/icons-material/CloseRounded";
import CloudRounded from "@mui/icons-material/CloudRounded";
import DirectionsRunRounded from "@mui/icons-material/DirectionsRunRounded";
import DnsRounded from "@mui/icons-material/DnsRounded";
import Inventory2Rounded from "@mui/icons-material/Inventory2Rounded";
import PauseRounded from "@mui/icons-material/PauseRounded";
import PlayArrowRounded from "@mui/icons-material/PlayArrowRounded";
import PointOfSaleRounded from "@mui/icons-material/PointOfSaleRounded";
import ReceiptLongRounded from "@mui/icons-material/ReceiptLongRounded";

/**
 * The picture on the sign-in page: a round hub. Vynerix Cloud sits in the middle, and each store sits around it with its
 * own shop server and counters. A short film loops, built from MUI parts (Paper, Avatar, Material icons) and MUI keyframes:
 *   1. Everything runs. Little runners carry each counter's bills to its shop server, and the server's bills on to the cloud.
 *   2. Store 1's shop server fails to start.
 *   3. Store 1's counters switch to the cloud: runners go straight from each counter to Vynerix Cloud, billing goes on.
 *   4. Store 1's server comes back and the cloud sends it the changes it missed.
 * Stores 2 and 3 keep running the whole time. Every moving part runs on one clock, so they stay in step.
 * It plays for everyone, and has a Pause button.
 */

const STAGE = { width: 660, height: 610 };
const CYCLE = 20; // seconds for one lap
const CLOUD = { x: 330, y: 318 };
const FIGURE = 36; // size of a runner
const SERVER_SIZE = 54;
const COUNTER_SIZE = 42;
const FAIL_AT = 9;
const BACK_AT = 15.6;

/** A store: its shop server and two counters, placed around the cloud. */
const store = (title, server, counters, label) => ({
  title,
  label, // where the store's name goes: beside or below its server
  server: { id: `${title}-srv`, ...server, size: SERVER_SIZE },
  counters: counters.map((c, i) => ({ id: `${title}-c${i + 1}`, ...c, size: COUNTER_SIZE, name: `Counter ${i + 1}` })),
});
const STORE1 = store("Store 1", { x: 190, y: 430 }, [{ x: 188, y: 539 }, { x: 82, y: 407 }], "below");
const STORE2 = store("Store 2", { x: 330, y: 190 }, [{ x: 245, y: 120 }, { x: 415, y: 120 }], "side");
const STORE3 = store("Store 3", { x: 470, y: 430 }, [{ x: 472, y: 539 }, { x: 578, y: 407 }], "below");
const STORES = [STORE1, STORE2, STORE3];

const run = (name) => `${name} ${CYCLE}s linear infinite`;
const glass = { bgcolor: "rgba(255,255,255,0.12)", border: "1.5px solid rgba(255,255,255,0.4)", color: "#ffffff" };
const GREEN = "#34d399";
const RED = "#f87171";
const AMBER = "#fbbf24";

/** Keyframes from a list of [second, {css}] stops, held at the first and last values for the rest of the lap. */
const lap = (stops) => {
  const all = [[0, stops[0][1]], ...stops, [CYCLE, stops[stops.length - 1][1]]];
  const body = all.map(([s, css]) => `${((s / CYCLE) * 100).toFixed(3)}% { ${Object.entries(css).map(([k, v]) => `${k}: ${v};`).join(" ")} }`).join("\n");
  return keyframes`${body}`;
};
const on = (extra = {}) => ({ opacity: 1, ...extra });
const off = (extra = {}) => ({ opacity: 0, ...extra });
/** An element that is shown from `a` to `b` seconds, fading over 0.4s. */
const between = (a, b) => lap([[a - 0.4, off()], [a, on()], [b, on()], [b + 0.4, off()]]);

/** Where a link starts and ends, kept clear of the tiles, nudged sideways so two-way traffic uses its own lane. */
const gapOf = (p) => (p === CLOUD ? 60 : p.size / 2 + 6);
const route = (from, to, lane = 0) => {
  const dx = to.x - from.x;
  const dy = to.y - from.y;
  const len = Math.hypot(dx, dy);
  const ux = dx / len;
  const uy = dy / len;
  const px = -uy * lane;
  const py = ux * lane;
  const g1 = gapOf(from);
  const g2 = gapOf(to);
  const a = { x: from.x + ux * g1 + px, y: from.y + uy * g1 + py };
  const b = { x: to.x - ux * g2 + px, y: to.y - uy * g2 + py };
  return { path: `M${a.x.toFixed(1)} ${a.y.toFixed(1)} L${b.x.toFixed(1)} ${b.y.toFixed(1)}`, flip: b.x < a.x };
};

const [A1, B1] = STORE1.counters;
const [A2, B2] = STORE2.counters;
const [A3, B3] = STORE3.counters;
/** A trip: when it starts and how long it takes, and the animations that go with it (walk and parcel). */
const TRIPS = [
  // Store 1: running, then its server fails and its counters go straight to the cloud, then it is back
  { id: "a1", kind: "bill", from: A1, to: STORE1.server, start: 0.4, dur: 1.3 },
  { id: "a2", kind: "bill", from: STORE1.server, to: CLOUD, start: 2.0, dur: 1.8 },
  { id: "a3", kind: "bill", from: B1, to: STORE1.server, start: 3.8, dur: 1.3 },
  { id: "a4", kind: "bill", from: STORE1.server, to: CLOUD, start: 5.8, dur: 1.8 },
  { id: "a5", kind: "bill", from: A1, to: CLOUD, start: 10.4, dur: 2.6, amber: true },
  { id: "a6", kind: "bill", from: B1, to: CLOUD, start: 11.8, dur: 2.6, amber: true },
  { id: "a7", kind: "data", from: CLOUD, to: STORE1.server, start: 16.4, dur: 1.8, lane: 9 },
  // Store 2: runs the whole time
  { id: "b1", kind: "bill", from: A2, to: STORE2.server, start: 1.2, dur: 1.3 },
  { id: "b2", kind: "bill", from: STORE2.server, to: CLOUD, start: 2.8, dur: 1.5 },
  { id: "b3", kind: "data", from: CLOUD, to: STORE2.server, start: 7.4, dur: 1.5, lane: 9 },
  { id: "b4", kind: "bill", from: B2, to: STORE2.server, start: 9.6, dur: 1.3 },
  { id: "b5", kind: "bill", from: STORE2.server, to: CLOUD, start: 11.2, dur: 1.5 },
  { id: "b6", kind: "data", from: CLOUD, to: STORE2.server, start: 15.4, dur: 1.5, lane: 9 },
  // Store 3: runs the whole time
  { id: "c1", kind: "bill", from: B3, to: STORE3.server, start: 4.4, dur: 1.3 },
  { id: "c2", kind: "bill", from: STORE3.server, to: CLOUD, start: 6.0, dur: 1.8 },
  { id: "c3", kind: "data", from: CLOUD, to: STORE3.server, start: 10.2, dur: 1.8, lane: 9 },
  { id: "c4", kind: "bill", from: A3, to: STORE3.server, start: 13.0, dur: 1.3 },
  { id: "c5", kind: "bill", from: STORE3.server, to: CLOUD, start: 14.6, dur: 1.8 },
  { id: "c6", kind: "data", from: CLOUD, to: STORE3.server, start: 17.8, dur: 1.6, lane: 9 },
].map((t) => {
  const r = route(t.from, t.to, t.lane || 0);
  const s = t.start;
  const e = t.start + t.dur;
  const lift = t.to === CLOUD ? "-30px" : "0";
  return {
    ...t,
    ...r,
    end: e,
    walk: lap([[s - 0.3, off({ "offset-distance": "0%" })], [s, on({ "offset-distance": "0%" })], [e, on({ "offset-distance": "100%" })], [e + 0.3, off({ "offset-distance": "100%" })]]),
    // a bill is carried in and lifted into the cloud or server; a box of data comes down out of the cloud
    parcel: t.kind === "bill"
      ? lap([[s - 0.3, off({ transform: "translateY(0)" })], [s, on({ transform: "translateY(0)" })], [e - 0.5, on({ transform: "translateY(0)" })], [e, off({ transform: `translateY(${lift})` })]])
      : lap([[s - 0.3, off({ transform: "translateY(-30px)" })], [s + 0.1, on({ transform: "translateY(-30px)" })], [s + 0.6, on({ transform: "translateY(0)" })], [e - 0.1, on({ transform: "translateY(0)" })], [e + 0.2, off({ transform: "translateY(0)" })]]),
  };
});
const stride = keyframes`
  0% { transform: translateY(0) rotate(-4deg) scale(1, 0.96); }
  50% { transform: translateY(-5px) rotate(6deg) scale(1, 1.04); }
  100% { transform: translateY(0) rotate(-4deg) scale(1, 0.96); }
`;
// the cloud flashes whenever a bill reaches it
const cloudPulse = lap(TRIPS.filter((t) => t.to === CLOUD).flatMap((t) => [[t.end - 0.3, off({ transform: "scale(0.9)" })], [t.end, on({ transform: "scale(1)" })], [t.end + 0.6, off({ transform: "scale(1.2)" })]]));
// Store 1's server tile: normal, then red and shaking when it fails, then back
const REDTILE = { "border-color": RED, "background-color": "rgba(248,113,113,0.22)" };
const OKTILE = { "border-color": "rgba(251,191,36,0.75)", "background-color": "rgba(251,191,36,0.14)" };
const serverTile = lap([
  [FAIL_AT - 0.1, { ...OKTILE, transform: "translateX(0)" }],
  [FAIL_AT + 0.1, { ...REDTILE, transform: "translateX(-4px)" }],
  [FAIL_AT + 0.25, { ...REDTILE, transform: "translateX(4px)" }],
  [FAIL_AT + 0.4, { ...REDTILE, transform: "translateX(-3px)" }],
  [FAIL_AT + 0.55, { ...REDTILE, transform: "translateX(0)" }],
  [BACK_AT, { ...REDTILE, transform: "translateX(0)" }],
  [BACK_AT + 0.6, { ...OKTILE, transform: "translateX(0)" }],
]);
// Store 1's links to its server fade while it is down; its counters' direct links to the cloud show while it is down
const serverLink = lap([[FAIL_AT - 0.1, { opacity: 1 }], [FAIL_AT + 0.3, { opacity: 0.12 }], [BACK_AT, { opacity: 0.12 }], [BACK_AT + 0.6, { opacity: 1 }]]);
const directLink = lap([[FAIL_AT + 1, { opacity: 0 }], [FAIL_AT + 1.6, { opacity: 1 }], [BACK_AT + 0.2, { opacity: 1 }], [BACK_AT + 0.8, { opacity: 0 }]]);

const STEPS = [
  { text: "Store 1 server is running. Bills sync to Vynerix Cloud.", color: GREEN, from: 0, to: FAIL_AT - 0.3 },
  { text: "Store 1 shop server failed to start.", color: RED, from: FAIL_AT, to: 10.2 },
  { text: "Store 1 counters switch to Vynerix Cloud. Billing goes on.", color: AMBER, from: 10.4, to: BACK_AT - 0.4 },
  { text: "Store 1 server is back. Missed changes catch up.", color: GREEN, from: BACK_AT, to: CYCLE - 0.6 },
];
const SERVER_STATES = [
  { text: "Running", color: GREEN, from: 0, to: FAIL_AT - 0.3 },
  { text: "Down", color: RED, from: FAIL_AT, to: BACK_AT - 0.4 },
  { text: "Back", color: GREEN, from: BACK_AT, to: CYCLE - 0.6 },
];

/** A parcel the runner carries: a small round chip with an icon. */
function Parcel({ kind, animation, flip }) {
  const Icon = kind === "bill" ? ReceiptLongRounded : Inventory2Rounded;
  return (
    <Box sx={{ position: "absolute", top: -14, right: -12, transform: flip ? "scaleX(-1)" : "none" }}>
      <Avatar sx={{ width: 21, height: 21, bgcolor: kind === "bill" ? "#ffffff" : "#6ee7b7", color: "#0a1b4d", boxShadow: "0 2px 6px rgba(0,0,0,0.35)", opacity: 0, animation: run(animation) }}>
        <Icon sx={{ fontSize: 13 }} />
      </Avatar>
    </Box>
  );
}

/** A little runner: a round avatar with a running figure inside, bobbing along a link. */
function Courier({ trip }) {
  const tone = trip.amber ? { bg: AMBER, fg: "#0a1b4d" } : trip.kind === "bill" ? { bg: "#ffffff", fg: "#123188" } : { bg: "#6ee7b7", fg: "#0a1b4d" };
  return (
    <Box sx={{
      position: "absolute", left: 0, top: 0, width: FIGURE, height: FIGURE, opacity: 0,
      offsetPath: `path("${trip.path}")`, offsetAnchor: "50% 100%", offsetRotate: "0deg",
      animation: run(trip.walk),
    }}>
      <Box sx={{ position: "relative", width: FIGURE, height: FIGURE, transform: trip.flip ? "scaleX(-1)" : "none" }}>
        <Avatar sx={{ width: FIGURE, height: FIGURE, bgcolor: tone.bg, color: tone.fg, boxShadow: "0 6px 12px rgba(0,0,0,0.3)", animation: `${stride} 0.3s ease-in-out infinite` }}>
          <DirectionsRunRounded sx={{ fontSize: 28 }} />
        </Avatar>
        <Parcel kind={trip.kind} animation={trip.parcel} flip={trip.flip} />
      </Box>
    </Box>
  );
}

/** A link between two places: a line from the edge of one to the edge of the other. */
function Link({ from, to, animation, dashed = false, color = "rgba(255,255,255,0.3)", hidden = false }) {
  const g1 = gapOf(from) - 3;
  const g2 = gapOf(to) - 3;
  const dx = to.x - from.x;
  const dy = to.y - from.y;
  const len = Math.hypot(dx, dy);
  const ux = dx / len;
  const uy = dy / len;
  return (
    <Box sx={{
      position: "absolute", left: from.x + ux * g1, top: from.y + uy * g1 - 1, width: len - g1 - g2, height: 0, transformOrigin: "0 50%", opacity: hidden ? 0 : 1,
      transform: `rotate(${(Math.atan2(dy, dx) * 180) / Math.PI}deg)`,
      borderTop: `2px ${dashed ? "dashed" : "solid"} ${color}`,
      animation: animation ? run(animation) : "none",
    }} />
  );
}

const caption = (extra) => ({ position: "absolute", textAlign: "center", color: "rgba(255,255,255,0.85)", fontSize: 11.5, fontWeight: 600, letterSpacing: "0.01em", ...extra });

/** A counter: a small rounded tile with a cash-register icon, and its name underneath. */
function Counter({ place }) {
  return (
    <>
      <Paper elevation={0} sx={{ position: "absolute", left: place.x - place.size / 2, top: place.y - place.size / 2, width: place.size, height: place.size, borderRadius: "13px", display: "grid", placeItems: "center", ...glass }}>
        <PointOfSaleRounded sx={{ fontSize: 26, color: AMBER }} />
      </Paper>
      <Typography component="span" sx={caption({ left: place.x - 45, top: place.y + place.size / 2 + 3, width: 90 })}>{place.name}</Typography>
    </>
  );
}

/** A store's shop server, with the store's name beside it. The failing one gets the red/shake animation and a cross. */
function Server({ shop, failing = false }) {
  const { server, title, label } = shop;
  const side = label === "side"; // the name goes beside the server instead of under it
  return (
    <>
      <Paper elevation={0} sx={{ position: "absolute", left: server.x - server.size / 2, top: server.y - server.size / 2, width: server.size, height: server.size, borderRadius: "15px", display: "grid", placeItems: "center", ...glass, ...OKTILE, ...(failing ? { animation: run(serverTile) } : {}) }}>
        <DnsRounded sx={{ fontSize: 32, color: "#ffffff" }} />
      </Paper>
      {failing && (
        <Avatar sx={{ position: "absolute", left: server.x + 12, top: server.y - 38, width: 24, height: 24, bgcolor: "#ef4444", color: "#ffffff", border: "2px solid #ffffff", opacity: 0, animation: run(between(FAIL_AT, BACK_AT - 0.3)) }}>
          <CloseRounded sx={{ fontSize: 16 }} />
        </Avatar>
      )}
      <Typography component="span" sx={caption({ left: side ? server.x + server.size / 2 + 10 : server.x - 60, width: 120, textAlign: side ? "left" : "center", top: side ? server.y - 17 : server.y + server.size / 2 + 3, fontSize: 13, fontWeight: 800, letterSpacing: "0.04em", color: "#ffffff" })}>{title}</Typography>
      <Typography component="span" sx={caption({ left: side ? server.x + server.size / 2 + 10 : server.x - 60, width: 120, textAlign: side ? "left" : "center", top: side ? server.y - 1 : server.y + server.size / 2 + 19 })}>Shop server</Typography>
    </>
  );
}

/** A dot-and-words badge that shows between two seconds of the lap. */
function StateBadge({ text, color, from, to, sx }) {
  return (
    <Box sx={{ position: "absolute", display: "inline-flex", alignItems: "center", gap: "7px", whiteSpace: "nowrap", opacity: 0, animation: run(between(from, to)), ...sx }}>
      <Box sx={{ width: 10, height: 10, borderRadius: "50%", bgcolor: color, boxShadow: `0 0 0 3px ${color}33` }} />
      <Typography component="span" sx={{ fontSize: 13, fontWeight: 700, color: "#ffffff", letterSpacing: "0.01em" }}>{text}</Typography>
    </Box>
  );
}

/** Scales the fixed-size stage to fit the room it is given, in width and in height, so a short screen never scrolls. */
function useFitScale(ref) {
  const [scale, setScale] = useState(1);
  useEffect(() => {
    const el = ref.current;
    if (!el) return undefined;
    const update = () => {
      if (el.clientWidth > 0 && el.clientHeight > 0) setScale(Math.max(0.3, Math.min(1.1, el.clientWidth / STAGE.width, el.clientHeight / STAGE.height)));
    };
    update();
    if (typeof ResizeObserver === "undefined") return undefined;
    const watcher = new ResizeObserver(update);
    watcher.observe(el);
    return () => watcher.disconnect();
  }, [ref]);
  return scale;
}

export default function LoginFlow() {
  const holder = useRef(null);
  const scale = useFitScale(holder);
  const [paused, setPaused] = useState(false);

  return (
    <Box ref={holder} sx={{ width: "100%", height: "100%", minHeight: 0, display: "flex", alignItems: "center", justifyContent: "center" }}>
      <Box sx={{ width: STAGE.width * scale, height: STAGE.height * scale, flexShrink: 0 }}>
        <Box sx={{ position: "relative", width: STAGE.width, height: STAGE.height, transform: `scale(${scale})`, transformOrigin: "top left", "& *": { animationPlayState: paused ? "paused" : "running" } }}>
          <Box role="img" aria-label="Vynerix Cloud in the middle, with three stores around it, each with its own shop server and counters. Each shop server syncs its counters' bills to the cloud. When Store 1's shop server fails to start, its counters switch to the cloud and carry on billing, and when the server is back the cloud sends it the changes it missed. Stores 2 and 3 keep syncing the whole time."
            sx={{ position: "absolute", inset: 0 }}>

            {/* rings around the cloud */}
            {[100, 170, 240].map((r, i) => (
              <Box key={r} sx={{ position: "absolute", left: CLOUD.x - r, top: CLOUD.y - r, width: r * 2, height: r * 2, borderRadius: "50%", border: i === 2 ? "1.2px dashed rgba(255,255,255,0.16)" : "1.2px solid rgba(255,255,255,0.1)" }} />
            ))}

            {/* the links */}
            {STORES.map((shop, i) => (
              <React.Fragment key={shop.title}>
                {shop.counters.map((c) => <Link key={c.id} from={c} to={shop.server} animation={i === 0 ? serverLink : null} />)}
                <Link from={shop.server} to={CLOUD} animation={i === 0 ? serverLink : null} />
              </React.Fragment>
            ))}
            {STORE1.counters.map((c) => <Link key={`${c.id}-direct`} from={c} to={CLOUD} animation={directLink} dashed color={AMBER} hidden />)}

            {/* the stores: counters and shop server */}
            {STORES.map((shop, i) => (
              <React.Fragment key={shop.title}>
                {shop.counters.map((c) => <Counter key={c.id} place={c} />)}
                <Server shop={shop} failing={i === 0} />
              </React.Fragment>
            ))}
            {SERVER_STATES.map((s) => <StateBadge key={s.text} {...s} sx={{ left: STORE1.server.x - 28, top: STORE1.server.y + SERVER_SIZE / 2 + 38, "& span": { fontSize: 12 } }} />)}

            {/* the cloud, which flashes when a bill reaches it */}
            <Box sx={{ position: "absolute", left: CLOUD.x - 66, top: CLOUD.y - 66, width: 132, height: 132, borderRadius: "50%", border: "3px solid rgba(255,255,255,0.85)", opacity: 0, animation: run(cloudPulse) }} />
            <Avatar sx={{ position: "absolute", left: CLOUD.x - 52, top: CLOUD.y - 52, width: 104, height: 104, bgcolor: "rgba(255,255,255,0.18)", border: "2px solid rgba(255,255,255,0.6)", boxShadow: "0 0 0 9px rgba(255,255,255,0.08)" }}>
              <CloudRounded sx={{ fontSize: 66, color: "#ffffff" }} />
            </Avatar>
            <Typography component="span" sx={{ position: "absolute", left: CLOUD.x + 64, top: CLOUD.y - 10, color: "#ffffff", fontSize: 14, fontWeight: 700, letterSpacing: "0.02em" }}>Vynerix Cloud</Typography>

            {/* what is happening now */}
            {STEPS.map((s) => <StateBadge key={s.text} {...s} sx={{ left: 24, top: 26 }} />)}

            {/* the runners */}
            {TRIPS.map((t) => <Courier key={t.id} trip={t} />)}
          </Box>

          <Tooltip title={paused ? "Play the animation" : "Pause the animation"}>
            <IconButton size="small" onClick={() => setPaused((p) => !p)} aria-label={paused ? "Play the animation" : "Pause the animation"} aria-pressed={paused}
              sx={{ position: "absolute", right: 14, top: 18, color: "#ffffff", border: "1px solid rgba(255,255,255,0.35)", bgcolor: "rgba(255,255,255,0.1)", "&:hover": { bgcolor: "rgba(255,255,255,0.2)" } }}>
              {paused ? <PlayArrowRounded fontSize="small" /> : <PauseRounded fontSize="small" />}
            </IconButton>
          </Tooltip>
        </Box>
      </Box>
    </Box>
  );
}
