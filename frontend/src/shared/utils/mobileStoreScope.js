// "All stores" on the mobile app: no store header is sent, so the server shows the user's stores that have mobile
// access and allow the screen. Saving needs one store: billing asks for it, and the user's own HR requests (check-in,
// leave, claims, requests, tax declaration, resignation) go to their home store.
export const ALL_STORES_KEY = "mobileAllStores";
export const HOME_STORE_KEY = "mobileHomeStoreId";

export const isMobileAllStores = () => sessionStorage.getItem(ALL_STORES_KEY) === "1";

export function chooseMobileStore(storeId) {
  sessionStorage.removeItem(ALL_STORES_KEY);
  sessionStorage.setItem("activeStoreId", String(storeId));
}

export function chooseMobileAllStores() {
  sessionStorage.removeItem("activeStoreId");
  sessionStorage.setItem(ALL_STORES_KEY, "1");
}

export function setMobileHomeStore(storeId) {
  if (storeId && /^[1-9]\d*$/.test(String(storeId))) sessionStorage.setItem(HOME_STORE_KEY, String(storeId));
  else sessionStorage.removeItem(HOME_STORE_KEY);
}

// Only the user's own requests (approving someone else's stays with that record's store).
const OWN_HR_WRITE = /^\/?(attendance\/self-punch|(staff-requests|staff-loans|expense-claims|leave-applications)(\/\d+\/cancel)?|separations\/(resign|\d+\/withdraw)|tax-declarations\/mine(\/submit)?|tax-declaration-items\/\d+\/proof)$/;

/** The store a save goes to while viewing all stores: the home store for the user's own HR requests, else none. */
export function mobileWriteStore(method, url) {
  if (!isMobileAllStores() || ["get", "head", "options"].includes(String(method || "get").toLowerCase())) return null;
  const path = String(url || "").replace(/^https?:\/\/[^/]+/, "").replace(/^\/?api(\/v1)?/, "").split("?")[0];
  return OWN_HR_WRITE.test(path) ? sessionStorage.getItem(HOME_STORE_KEY) : null;
}
