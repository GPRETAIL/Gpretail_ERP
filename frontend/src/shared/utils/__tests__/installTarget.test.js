import fs from "node:fs";
import { beforeEach, describe, expect, it } from "vitest";
import { chooseInstallManifest, isAppleTouchDevice, isPhoneOrTablet } from "@/shared/utils/installTarget";

const WINDOWS = { userAgent: "Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/150.0.0.0 Safari/537.36", maxTouchPoints: 10 };
const MAC = { userAgent: "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Version/18.0 Safari/605.1.15", maxTouchPoints: 0 };
const IPAD = { ...MAC, maxTouchPoints: 5 };
const ANDROID = { userAgent: "Mozilla/5.0 (Linux; Android 15; Pixel 8) Chrome/150.0.0.0 Mobile Safari/537.36", maxTouchPoints: 5 };
const IPHONE = { userAgent: "Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Version/18.0 Mobile/15E148 Safari/604.1", maxTouchPoints: 5 };

const manifest = (name) => JSON.parse(fs.readFileSync(`public/${name}`, "utf8"));
const chosen = (nav) => {
  chooseInstallManifest(document, nav);
  return document.querySelector('link[rel="manifest"]').getAttribute("href").slice(1);
};

describe("what an install opens", () => {
  beforeEach(() => {
    // The link exactly as index.html has it.
    document.head.innerHTML = fs.readFileSync("index.html", "utf8").match(/<link rel="manifest"[^>]*>/)[0];
  });

  it.each([["Windows with a touch screen", WINDOWS], ["Mac", MAC]])("opens the website on %s", (_, nav) => {
    const file = manifest(chosen(nav));
    expect(file.start_url).toBe("/");
    expect(file.shortcuts.filter(({ url }) => url.startsWith("/app"))).toEqual([]);
  });

  it.each([["Android", ANDROID], ["iPhone", IPHONE], ["iPad", IPAD]])("opens the mobile app on %s", (_, nav) => {
    const file = manifest(chosen(nav));
    expect(file.start_url).toBe("/app/");
    // A website page asks a mobile session to sign in again, so no shortcut may leave the mobile app.
    expect(file.shortcuts.filter(({ url }) => !url.startsWith("/app/"))).toEqual([]);
  });

  it("keeps one app identity, so an earlier install is updated and not added twice", () => {
    expect(manifest("manifest-desktop.webmanifest").id).toBe(manifest("manifest.webmanifest").id);
  });

  it("knows an iPad from a Mac", () => {
    expect([isAppleTouchDevice(IPAD), isAppleTouchDevice(MAC), isAppleTouchDevice(ANDROID)]).toEqual([true, false, false]);
    expect(isPhoneOrTablet(WINDOWS)).toBe(false);
  });
});
