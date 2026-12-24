import { describe, expect, it } from "vitest";
import { isDesktopApp } from "@/shared/utils/desktopApp";
import { isPhoneOrTablet } from "@/shared/utils/installTarget";

const EDGE = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36 Edg/159.0.0.0";

describe("the desktop app is recognised by the name its window sends", () => {
  it("is true only with the desktop app's own name and version", () => {
    expect(isDesktopApp({ userAgent: `${EDGE} VynerixDesktop/0.1.0` })).toBe(true);
    expect(isDesktopApp({ userAgent: EDGE })).toBe(false);
    expect(isDesktopApp({ userAgent: `${EDGE} NotVynerixDesktop/1.0` })).toBe(false);
    expect(isDesktopApp({ userAgent: "" })).toBe(false);
    expect(isDesktopApp(undefined)).toBe(false);
  });

  it("is still a computer, not a phone", () => {
    expect(isPhoneOrTablet({ userAgent: `${EDGE} VynerixDesktop/0.1.0`, maxTouchPoints: 10 })).toBe(false);
  });
});
