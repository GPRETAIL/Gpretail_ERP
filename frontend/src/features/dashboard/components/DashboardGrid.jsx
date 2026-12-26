import { TYPE } from "@/shared/theme/typeScale";
import { useUiScale } from "@/shared/theme/uiScale";
import React, { useCallback, useMemo } from "react";
import { Responsive, useContainerWidth } from "react-grid-layout";
import "react-grid-layout/css/styles.css";
import "react-resizable/css/styles.css";
import { GripVertical, X, Plus } from "lucide-react";
import { Box, Chip, IconButton, Typography } from "@mui/material";
import { alpha } from "@mui/material/styles";
import { useDashboardLayout } from "@/features/dashboard/context/DashboardLayoutContext";
import ErrorBoundary from "@/shared/components/ErrorBoundary";

const BREAKPOINTS = { lg: 1024, md: 768, sm: 480, xs: 0 };
const COLS = { lg: 12, md: 12, sm: 6, xs: 1 };

/**
 * The tablet arrangement: small tiles two in a row, wide ones on a row of their own, in reading order.
 * Left to itself the grid keeps the 12-column positions and the tiles step diagonally down the page.
 */
const tabletLayout = (items) => {
  const placed = [];
  let y = 0;
  let open = null; // a small tile still alone in its row
  [...items].sort((a, b) => a.y - b.y || a.x - b.x).forEach((item) => {
    const small = item.w <= 4;
    if (open && small) {
      placed.push({ ...item, x: 3, y: open.y, w: 3, minW: Math.min(item.minW ?? 1, 3) });
      y = open.y + Math.max(open.h, item.h);
      open = null;
      return;
    }
    if (open) {
      open.w = 6;
      y = open.y + open.h;
      open = null;
    }
    const next = { ...item, x: 0, y, w: small ? 3 : 6, minW: Math.min(item.minW ?? 1, small ? 3 : 6) };
    placed.push(next);
    if (small) open = next;
    else y += item.h;
  });
  if (open) open.w = 6;
  return placed;
};

/**
 * Renders a tab's widgets as a draggable/resizable grid, backed by DashboardLayoutContext.
 * Falls back to each widget's own defaultLayout when the user has never customized this tab --
 * so an uncustomized Dashboard looks exactly like it did before this feature existed.
 *
 * widgets: [{ key, title, component: Component, props, defaultLayout: {x,y,w,h,minW,minH} }]
 *
 * Every tile clips and inner-scrolls its own content instead of growing past its grid row --
 * react-grid-layout positions siblings absolutely by their fixed layout height, so a tile that's
 * allowed to render taller than its own box doesn't push the row below it down, it just visually
 * overlaps it. (This used to be togglable via a "fitContent" prop that opted Overview out of
 * clipping "so the page scrolls instead" -- removed after that caused exactly this overlap on any
 * tile whose content (a long Action Required list, a wide table) exceeded its row height.)
 *
 * A content-driven auto-height mode (ResizeObserver measuring each tile's real scrollHeight and
 * feeding that back into its own layout h) was tried here and reverted -- react-grid-layout
 * animates a tile's height/transform on layout change, and the observer kept catching those
 * mid-transition sizes, ratcheting every tile in a row up to the same inflated height instead of
 * settling. Every Overview widget's own root now uses height:"100%" instead (see e.g.
 * DashboardTables.jsx's tableCardSx) so its card fills the tile it's given rather than sizing to
 * its own sparse/empty content and leaving dead space below -- consistent with every other tab's
 * widgets, which already sized themselves this way.
 */
export default function DashboardGrid({ tabKey, widgets }) {
  const { layouts, editMode, saveLayout } = useDashboardLayout();
  const { width, containerRef, mounted } = useContainerWidth();
  const savedLayout = layouts?.[tabKey];

  // Every widget's layout entry, including hidden ones -- react-grid-layout only ever sees the
  // visible subset below, but this full list is what gets persisted so a hidden widget's saved
  // position/size survives until it's restored.
  const layout = useMemo(() => {
    const byKey = new Map((Array.isArray(savedLayout) ? savedLayout : []).map((item) => [item.i, item]));
    return widgets.map((w) => {
      const saved = byKey.get(w.key);
      const merged = { ...w.defaultLayout, ...saved, i: w.key, minW: w.defaultLayout.minW, minH: w.defaultLayout.minH };
      // Self-heal any already-persisted layout that violates its own widget's minW/minH (see
      // handleLayoutChange below for how this could get saved in the first place) -- fall back to
      // that widget's own default size for just the dimension that's invalid, rather than
      // rendering a collapsed, sub-minimum tile every time this loads.
      if (merged.w < merged.minW) merged.w = w.defaultLayout.w;
      if (merged.h < merged.minH) merged.h = w.defaultLayout.h;
      return merged;
    });
  }, [savedLayout, widgets]);

  const hiddenKeys = useMemo(() => new Set(layout.filter((item) => item.hidden).map((item) => item.i)), [layout]);
  const visibleWidgets = useMemo(() => widgets.filter((w) => !hiddenKeys.has(w.key)), [widgets, hiddenKeys]);
  const hiddenWidgets = useMemo(() => widgets.filter((w) => hiddenKeys.has(w.key)), [widgets, hiddenKeys]);
  const visibleLayout = useMemo(() => layout.filter((item) => !item.hidden), [layout]);
  const gridLayouts = useMemo(() => ({ lg: visibleLayout, sm: tabletLayout(visibleLayout) }), [visibleLayout]);
  // Tiles are arranged on the 12-column grid only: a tablet or phone arrangement must never overwrite it.
  const canArrange = editMode && !(width < BREAKPOINTS.md);

  const handleLayoutChange = useCallback(
    (nextLayout) => {
      if (!canArrange) return;
      // nextLayout only reports the currently-rendered (visible) items -- merge their fresh
      // x/y/w/h back into the full layout rather than replacing it outright, or dragging any
      // one visible widget would silently wipe every hidden widget's hidden flag and saved spot.
      //
      // react-grid-layout fires this same callback for ANY layout recalculation, not just an
      // explicit drag/resize -- including a breakpoint change (e.g. the container briefly
      // measuring narrow while still mid-transition) that clamps every item down to whatever the
      // narrowest active breakpoint (cols: 1) allows. If that fires while editMode happens to be
      // on, every widget's real w/h gets silently overwritten with that clamped-for-1-column
      // value and persisted, permanently corrupting the tab's saved layout below its own minW/minH
      // (confirmed happened for real: a saved "warehouse" layout had w:1 on every widget against
      // minW as high as 6, collapsing every card into one narrow stacked column with no way to
      // fix it from the UI short of dragging each one back out individually). Guard against ever
      // persisting a value that violates the widget's own constraint -- keep its last-known-good
      // w/h instead of blindly trusting whatever this callback reports.
      const byKey = new Map(nextLayout.map(({ i, x, y, w, h }) => [i, { x, y, w, h }]));
      const merged = layout.map((item) => {
        const next = byKey.get(item.i);
        if (!next) return item;
        const w = next.w >= item.minW ? next.w : item.w;
        const h = next.h >= item.minH ? next.h : item.h;
        return { ...item, x: next.x, y: next.y, w, h };
      });
      saveLayout(tabKey, merged);
    },
    [canArrange, saveLayout, tabKey, layout]
  );

  const hideWidget = useCallback(
    (key) => {
      saveLayout(tabKey, layout.map((item) => (item.i === key ? { ...item, hidden: true } : item)));
    },
    [layout, saveLayout, tabKey]
  );

  const showWidget = useCallback(
    (key) => {
      saveLayout(tabKey, layout.map((item) => (item.i === key ? { ...item, hidden: false } : item)));
    },
    [layout, saveLayout, tabKey]
  );

  const screenScale = useUiScale();

  return (
    <div ref={containerRef}>
      {mounted && <Responsive
        width={width}
        className="dashboard-grid"
        layouts={gridLayouts}
        breakpoints={BREAKPOINTS}
        cols={COLS}
        rowHeight={72 * screenScale}
        margin={[16, 16]}
        dragConfig={{ enabled: canArrange, handle: ".dashboard-tile-handle" }}
        resizeConfig={{ enabled: canArrange }}
        onLayoutChange={handleLayoutChange}
      >
        {visibleWidgets.map((w) => (
          <Box
            key={w.key}
            sx={{
              borderRadius: "10.5px", border: "1px solid", bgcolor: "background.paper",
              overflow: "hidden",
              ...(editMode
                ? { borderColor: "primary.main", boxShadow: 2 }
                : { borderColor: "divider" }),
            }}
          >
            {editMode && (
              <Box
                className="dashboard-tile-handle"
                sx={{
                  display: "flex", alignItems: "center", gap: 0.75, cursor: "grab",
                  borderBottom: 1, borderColor: "primary.main",
                  bgcolor: (theme) => alpha(theme.palette.primary.main, theme.palette.mode === "dark" ? 0.24 : 0.1),
                  px: 1, py: 0.5, "&:active": { cursor: "grabbing" },
                }}
              >
                <Box sx={{ color: "primary.main", display: "inline-flex" }}>
                  <GripVertical size={14} />
                </Box>
                <Typography
                  sx={{ flex: 1, fontSize: TYPE.small, fontWeight: 600, textTransform: "uppercase", letterSpacing: "0.05em", color: "primary.dark" }}
                >
                  {w.title}
                </Typography>
                <IconButton
                  size="small"
                  onMouseDown={(e) => e.stopPropagation()}
                  onClick={() => hideWidget(w.key)}
                  aria-label={`Remove ${w.title} from dashboard`}
                  title="Remove from dashboard"
                  sx={{ p: 0.25, color: "primary.main" }}
                >
                  <X size={14} />
                </IconButton>
              </Box>
            )}
            <Box sx={{ height: "100%", overflow: "auto", p: 0.25 }}>
              <ErrorBoundary variant="widget" where={`dashboard:${tabKey}:${w.key}`} resetKeys={[w.key]}>
                <w.component {...(w.props || {})} />
              </ErrorBoundary>
            </Box>
          </Box>
        ))}
      </Responsive>}

      {editMode && hiddenWidgets.length > 0 && (
        <Box sx={{ mt: 2, borderRadius: "10.5px", border: "1px dashed", borderColor: "divider", bgcolor: "action.hover", p: 1.5 }}>
          <Typography sx={{ mb: 1, fontSize: TYPE.small, fontWeight: 600, textTransform: "uppercase", letterSpacing: "0.05em", color: "text.secondary" }}>
            Removed from this dashboard ({hiddenWidgets.length})
          </Typography>
          <Box sx={{ display: "flex", flexWrap: "wrap", gap: 1 }}>
            {hiddenWidgets.map((w) => (
              <Chip
                key={w.key}
                icon={<Plus size={12} />}
                label={w.title}
                onClick={() => showWidget(w.key)}
                variant="outlined"
                size="small"
                aria-label={`Add ${w.title} back to dashboard`}
                title="Add back to dashboard"
                sx={{ "&:hover": { borderColor: "primary.main", color: "primary.main" } }}
              />
            ))}
          </Box>
        </Box>
      )}
    </div>
  );
}
