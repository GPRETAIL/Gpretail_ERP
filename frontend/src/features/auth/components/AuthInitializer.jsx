// src/features/auth/components/AuthInitializer.jsx
import React, { useEffect, useState } from "react";
import { useDispatch } from "react-redux";
import { Box } from "@mui/material";
import checkAuth from "@/features/auth/utils/checkAuth";
import { loginSuccess, logout } from "@/features/auth/authSlice";

// How long to wait for the screen's files once the sign-in is confirmed. After that the page placeholder shows.
const PRELOAD_WAIT_MS = 300;

/** `preload` loads the signed-in desktop screen; it must be a stable function. */
const AuthInitializer = ({ children, preload }) => {
  const dispatch = useDispatch();
  const isMobileApp = typeof window !== "undefined" && window.location.pathname.startsWith("/app");
  const [loading, setLoading] = useState(!isMobileApp);

  useEffect(() => {
    const init = async () => {
      // Signed out: only the sign-in page is needed.
      const files = !isMobileApp && localStorage.getItem("token") ? preload?.().catch(() => {}) : null; // A failed file is loaded again, and reported, by the page itself.
      await checkAuth(dispatch);
      if (files && localStorage.getItem("token")) await Promise.race([files, new Promise((resolve) => setTimeout(resolve, PRELOAD_WAIT_MS))]);
      setLoading(false);
    };
    init();
  }, [dispatch, isMobileApp, preload]);

  // checkAuth above only catches a token that's already bad at page load.
  // This catches one going bad mid-session (exactly what enabling real
  // auth:sanctum enforcement does to any tab that was open before it landed)
  // - the axios response interceptor already cleared storage and fired this
  // event, so flipping isAuthenticated here is what sends the user back to
  // the login screen instead of leaving them on a dead session.
  useEffect(() => {
    const handleAuthExpired = () => dispatch(logout());
    // A counter that signed in on the cloud during an on-prem outage got an on-prem sign-in on its return.
    const handleSessionExchanged = (event) => {
      if (event.detail?.token && event.detail?.user) dispatch(loginSuccess({ token: event.detail.token, user: event.detail.user }));
    };
    window.addEventListener("vx-auth-expired", handleAuthExpired);
    window.addEventListener("vx-session-exchanged", handleSessionExchanged);
    return () => {
      window.removeEventListener("vx-auth-expired", handleAuthExpired);
      window.removeEventListener("vx-session-exchanged", handleSessionExchanged);
    };
  }, [dispatch]);

  // Mobile App (/app/*) bypasses desktop loading screen entirely
  // It handles its own branded Splash -> Mobile Login -> Dashboard flow
  if (isMobileApp) {
    return children;
  }

  if (loading) {
    return (
      <Box sx={{ display: "flex", alignItems: "center", justifyContent: "center", height: "100vh", bgcolor: "#0f172a" }}>
        <Box
          sx={{ width: 32, height: 32, border: "2px solid #818cf8", borderTopColor: "transparent", borderRadius: "50%", animation: "app-spin 1s linear infinite" }}
        />
      </Box>
    );
  }

  return children;
};

export default AuthInitializer;
