import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import "@fontsource-variable/inter/wght.css";
import "./index.css";
import "./shared/theme/themeStyles.css";
import App from "./app/App.jsx";
import { listenForUncaughtErrors } from "./shared/utils/clientErrors";
import { chooseInstallManifest } from "./shared/utils/installTarget";

import store from "./app/store.js";
import { BrowserRouter } from "react-router-dom";
import { Provider } from "react-redux";
import { CacheProvider } from "@emotion/react";
import { screenScaleCache } from "./shared/theme/uiScale.js";
import { ToastContainer } from "react-toastify";
import ThemeProvider from "./shared/theme/ThemeProvider.jsx";
import TenantThemeProvider from "./shared/theme/TenantThemeProvider.jsx";
import { PrintProvider } from "./features/printing/context/PrintContext.jsx";
import { SyncStatusProvider } from "./features/sync/context/SyncStatusContext.jsx";

chooseInstallManifest();

// Only register in production builds -- in dev (vite dev), the SW's own caching is exactly what
// was causing edited JS/CSS to silently keep serving old content after a normal reload, since a
// service worker intercepts requests independently of the browser's own cache and Vite's HMR has
// no way to know about or invalidate it. Production is unaffected: import.meta.env.PROD is true
// there, so the actual PWA offline behavior this exists for still registers normally.
if (import.meta.env.PROD && "serviceWorker" in navigator) {
  window.addEventListener("load", () => {
    navigator.serviceWorker
      .register("/sw.js", { scope: "/" })
      .catch((error) => {
        console.warn("[PWA] ServiceWorker registration failed:", error);
      });
  });
}

// Crashes outside React's render (event handlers, timers, promises) are reported too.
listenForUncaughtErrors();

createRoot(document.getElementById("root")).render(
  <CacheProvider value={screenScaleCache}>
  <Provider store={store}>
    <ThemeProvider>
      <TenantThemeProvider>
        <BrowserRouter>
          <PrintProvider>
            <SyncStatusProvider>
              <StrictMode>
                {/* Not top-right: the pages have their Save buttons there, and a notice stays while the mouse rests on it. */}
                <ToastContainer position="top-center" autoClose={3000} />
                <App />
              </StrictMode>
            </SyncStatusProvider>
          </PrintProvider>
        </BrowserRouter>
      </TenantThemeProvider>
    </ThemeProvider>
  </Provider>
  </CacheProvider>
);
