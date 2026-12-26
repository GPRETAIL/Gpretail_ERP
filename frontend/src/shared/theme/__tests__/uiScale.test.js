import { act, renderHook } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { scaleSizes } from "../scaleSizes";
import { scaleForWindow, screenPx, uiScale, useScreenScale, useUiScale } from "../uiScale";

const s = (size) => `calc(${size} * var(--vy-scale, 1))`;

describe("how much the pages grow", () => {
  it.each([
    ["a phone or small window", 1024, 700, 1],
    ["a 1366 laptop", 1366, 650, 1],
    ["a 1920 laptop at 125%", 1536, 730, 1],
    ["a 20 inch 1600 x 900 monitor", 1600, 820, 1.05],
    ["a 22 inch 1920 x 1080 monitor", 1920, 990, 1.25],
    ["the same monitor zoomed out to 80%", 2400, 1240, 1.55],
    ["a wide but low window", 1920, 740, 1],
    ["a very large monitor", 3840, 2000, 1.75],
  ])("%s", (_name, width, height, scale) => expect(scaleForWindow(width, height)).toBe(scale));
});

describe("which sizes grow", () => {
  it("text, boxes and spacing, in px and rem", () => {
    expect(scaleSizes("font-size", "12.25px")).toBe(s("12.25px"));
    expect(scaleSizes("padding", "0 .5rem -4px")).toBe(`0 ${s(".5rem")} ${s("-4px")}`);
    expect(scaleSizes("height", "calc(100vh - 120px)")).toBe(`calc(100vh - ${s("120px")})`);
    expect(scaleSizes("border-radius", "7px")).toBe(s("7px"));
  });
  it("the company's text size grows once, with its fallback", () => {
    expect(scaleSizes("font-size", "var(--erp-font-body, 14px)")).toBe(s("var(--erp-font-body, 14px)"));
    expect(scaleSizes("font-size", "calc(var(--erp-font-label, 13px) - 1px)")).toBe(`calc(${s("var(--erp-font-label, 13px)")} - 1px)`);
  });
  it("lines, shadows, other units, names and text do not", () => {
    for (const [property, value] of [["border", "3px solid red"], ["box-shadow", "0 4px 8px #000"], ["height", "1px"], ["width", "0px"], ["width", "50%"], ["width", "25mm"],
      ["width", "1.5em"], ["grid-area", "col-12px"], ["background", 'url(a-12px.png)'], ["content", '"12px"'], ["color", "#112233"], ["flex", "1 1 0"]]) {
      expect(scaleSizes(property, value)).toBe(value);
    }
  });
});

describe("the desktop layout", () => {
  const resize = (width, height) => act(() => {
    Object.assign(window, { innerWidth: width, innerHeight: height });
    window.dispatchEvent(new Event("resize"));
  });
  const cssScale = () => document.documentElement.style.getPropertyValue("--vy-scale");

  it("follows the window, and leaves the sign-in page and phone app at their own sizes", () => {
    const { innerWidth, innerHeight } = window;
    Object.assign(window, { innerWidth: 1920, innerHeight: 990 });
    const { result, unmount } = renderHook(() => { useScreenScale(); return useUiScale(); });
    expect(cssScale()).toBe("1.25");
    expect(result.current).toBe(1.25);
    resize(1366, 650);
    expect(cssScale()).toBe("");
    expect(result.current).toBe(1);
    resize(1920, 990);
    unmount();
    expect(cssScale()).toBe("");
    expect(uiScale()).toBe(1);
    Object.assign(window, { innerWidth, innerHeight });
  });

  it("gives a style attribute the same growth", () => expect(screenPx(28)).toBe(s("28px")));
});
