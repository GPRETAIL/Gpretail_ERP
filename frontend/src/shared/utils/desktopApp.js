/**
 * Whether this page is open in the Vynerix desktop app (desktop/). Its window adds "VynerixDesktop/<version>" to the
 * browser name it sends (desktop/src-tauri/src/shop.rs), so the page can tell without any access to the computer.
 */
export const isDesktopApp = (nav = globalThis.navigator) => /\bVynerixDesktop\/\d/.test(nav?.userAgent || "");
