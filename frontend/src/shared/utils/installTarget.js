/** iPhone, iPod or iPad. An iPad's browser says it is a Mac, but a Mac has no touch screen. */
export const isAppleTouchDevice = (nav = window.navigator) =>
  /iphone|ipad|ipod/i.test(nav.userAgent || "") || (/macintosh/i.test(nav.userAgent || "") && nav.maxTouchPoints > 1);

/** Phones and tablets install the mobile app (/app). Anything else is a computer and installs the website. */
export const isPhoneOrTablet = (nav = window.navigator) =>
  isAppleTouchDevice(nav) || /android|mobile/i.test(nav.userAgent || "");

/**
 * index.html names the phone's install file, which opens /app. On a computer this points the browser at the
 * website's one instead. Both files share one "id", so an app installed earlier is updated, not added a second time.
 */
export function chooseInstallManifest(doc = document, nav = window.navigator) {
  if (isPhoneOrTablet(nav)) return;
  doc.querySelector('link[rel="manifest"]')?.setAttribute("href", "/manifest-desktop.webmanifest");
}
