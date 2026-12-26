import { useEffect, useLayoutEffect, useSyncExternalStore } from "react";
import createCache from "@emotion/cache";
import { prefixer } from "stylis";
import { scaleSizes } from "./scaleSizes";

/**
 * Text, boxes and spacing follow the size of the window. The pages are drawn for a laptop window (BASE); on a larger
 * monitor everything grows by --vy-scale, so there is the same amount on the page and the words are not small. A browser
 * that is zoomed out has a larger window in CSS pixels, so it gets larger text too.
 *
 * It works in one place: every sx/styled size passes through screenScaleCache, and the shared .css files through
 * vite.config.js. Sizes worked out in JavaScript (a style attribute, a measured position) are real pixels and are not
 * scaled: multiply a design size with uiScale() or useUiScale(). A part that must keep its size, such as a preview of a
 * sheet of paper, sets NO_SCREEN_SCALE.
 */
const BASE = { width: 1520, height: 740 };
const LARGEST = 1.75;

export const NO_SCREEN_SCALE = { "--vy-scale": 1 };

/** Steps of 5%, never below 1: a small window keeps the sizes it always had. */
export const scaleForWindow = (width, height) =>
  Math.max(1, Math.min(LARGEST, Math.floor(Math.min(width / BASE.width, height / BASE.height) * 20 + 1e-6) / 20));

let current = 1;
const listeners = new Set();

const setScale = (next) => {
  if (next === current) return;
  current = next;
  if (next === 1) document.documentElement.style.removeProperty("--vy-scale");
  else document.documentElement.style.setProperty("--vy-scale", String(next));
  listeners.forEach((listener) => listener());
};

export const uiScale = () => current;

/** A design size for a style attribute: grows with the window, like the same number in sx. */
export const screenPx = (size) => `calc(${size}px * var(--vy-scale, 1))`;

const subscribe = (listener) => {
  listeners.add(listener);
  return () => listeners.delete(listener);
};
export const useUiScale = () => useSyncExternalStore(subscribe, uiScale, () => 1);

/** Used by the desktop layout only: the sign-in page, the phone app and the staff app have their own sizes. */
export function useScreenScale() {
  useLayoutEffect(() => {
    setScale(scaleForWindow(window.innerWidth, window.innerHeight));
    return () => setScale(1);
  }, []);
  useEffect(() => {
    const onResize = () => setScale(scaleForWindow(window.innerWidth, window.innerHeight));
    window.addEventListener("resize", onResize);
    return () => window.removeEventListener("resize", onResize);
  }, []);
}

const scaleDeclarations = (element) => {
  if (element.type !== "decl" || element.return) return;
  const value = scaleSizes(element.props, element.children);
  if (value === element.children) return;
  element.children = value;
  element.value = `${element.props}:${value};`;
};

export const screenScaleCache = createCache({ key: "css", stylisPlugins: [scaleDeclarations, prefixer] });

/**
 * Icons have their size in an attribute (lucide) or a style attribute (heroicons), which the cache above never sees.
 * ":where" weighs nothing, so a size given in sx still wins.
 */
export const ICON_SCALE_STYLES = {
  ...Object.fromEntries(Array.from({ length: 57 }, (_, index) => index + 8).map((size) => [
    `:where(svg.lucide[width="${size}"])`, { width: `${size}px`, height: `${size}px` },
  ])),
  ':where(svg[data-slot="icon"][style*="width"])': { zoom: "var(--vy-scale, 1)" },
};
