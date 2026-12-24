import React, { useEffect, useState } from "react";
import { useDispatch, useSelector } from "react-redux";
import { Navigate, useNavigate } from "react-router-dom";
import { loginUser } from "./authSlice";
import { Alert, Box, Button, Divider, IconButton, InputAdornment, TextField, Tooltip, Typography } from "@mui/material";
import ArrowForwardRounded from "@mui/icons-material/ArrowForwardRounded";
import DarkModeOutlined from "@mui/icons-material/DarkModeOutlined";
import ErrorOutlineRounded from "@mui/icons-material/ErrorOutlineRounded";
import LightModeOutlined from "@mui/icons-material/LightModeOutlined";
import VisibilityOffOutlined from "@mui/icons-material/VisibilityOffOutlined";
import VisibilityOutlined from "@mui/icons-material/VisibilityOutlined";
import WifiOffRounded from "@mui/icons-material/WifiOffRounded";
import WifiRounded from "@mui/icons-material/WifiRounded";
import { getHomePathForUser } from "./utils/accessControl";
import GoogleSignInButton from "./components/GoogleSignInButton";
import { isDesktopApp } from "@/shared/utils/desktopApp";
import LoginFlow from "./components/LoginFlow";
import ActivationWizard from "@/features/activation/ActivationWizard";
import VynerixLogo from "@/shared/brand/VynerixLogo";
import { useTheme } from "@/shared/theme/themeContext";
import "./Login.css";

const buildLabel = (() => {
  try {
    // eslint-disable-next-line no-undef
    const built = typeof __APP_BUILD__ === "string" ? new Date(__APP_BUILD__) : null;
    return built && !Number.isNaN(built.getTime()) ? `Build ${built.toLocaleDateString("en-IN", { day: "numeric", month: "short", year: "numeric" })}` : "";
  } catch {
    return "";
  }
})();

const useOnline = () => {
  const [online, setOnline] = useState(() => (typeof navigator === "undefined" ? true : navigator.onLine !== false));
  useEffect(() => {
    const update = () => setOnline(navigator.onLine !== false);
    window.addEventListener("online", update);
    window.addEventListener("offline", update);
    return () => {
      window.removeEventListener("online", update);
      window.removeEventListener("offline", update);
    };
  }, []);
  return online;
};

/** ERP sign-in: company account (username/email and password, or Google), in a brand panel with a picture of stores linked to the cloud, and the form beside it. */
const Login = () => {
  const [showPassword, setShowPassword] = useState(false);
  const [username, setUsername] = useState("");
  const [password, setPassword] = useState("");
  const [capsLock, setCapsLock] = useState(false);
  const [setup, setSetup] = useState(null);
  const { theme, setTheme } = useTheme();
  const dark = theme === "dark";
  const online = useOnline();

  const dispatch = useDispatch();
  const navigate = useNavigate();
  const { isAuthenticated, loading, error } = useSelector((state) => state.auth);
  const authUser = useSelector((state) => state.auth.user);

  const checkCapsLock = (event) => setCapsLock(Boolean(event.getModifierState?.("CapsLock")));

  const handleLocalLogin = async (e) => {
    e.preventDefault();
    const result = await dispatch(loginUser({ email: username, password }));
    if (loginUser.fulfilled.match(result)) {
      if (result.payload.setup) {
        setPassword("");
        setSetup(result.payload.setup);
        return;
      }
      navigate(getHomePathForUser(result.payload?.user), { replace: true });
    }
  };

  const handleGoogleLogin = async (idToken) => {
    const result = await dispatch(loginUser({ id_token: idToken }));
    if (loginUser.fulfilled.match(result)) {
      navigate(getHomePathForUser(result.payload?.user), { replace: true });
    }
  };

  if (setup) {
    return <ActivationWizard setup={setup} onCancel={() => setSetup(null)} onActivated={() => window.location.reload()} />;
  }
  // A phone-app (/app) session is not a website session: show the form instead of bouncing (see ProtectedRoute).
  if (isAuthenticated && authUser?.auth_client !== "mobile") {
    return <Navigate to={getHomePathForUser(authUser)} replace />;
  }

  return (
    <Box component="main" className="vy-login" data-color-mode={dark ? "dark" : "light"}>
      <Box component="aside" className="vy-login-brand-panel" aria-label="About Vynerix ERP">
        <Box className="vy-login-brand">
          <VynerixLogo sx={{ width: 42, height: 34 }} />
          <Box>
            <span className="vy-login-brand-name">Vynerix</span>
            <span className="vy-login-brand-product">ERP</span>
          </Box>
        </Box>
        <Box className="vy-login-network"><LoginFlow /></Box>
        <Box className="vy-login-pitch">
          <Typography component="p" className="vy-login-pitch-title">Every store. One platform.</Typography>
          <Typography className="vy-login-pitch-text">Billing, stock, customers, finance and people, kept in step across all your stores, with or without the internet.</Typography>
          <Box component="ul" className="vy-login-chips" aria-label="What is included">
            {["POS and billing", "Inventory", "CRM", "Finance", "HRMS"].map((name) => <li key={name}>{name}</li>)}
          </Box>
        </Box>
      </Box>

      <Box component="section" className="vy-login-form-panel" aria-labelledby="login-title">
        <Tooltip title={dark ? "Switch to light mode" : "Switch to dark mode"}>
          <IconButton className="vy-login-appearance" type="button" onClick={() => setTheme(dark ? "light" : "dark")} aria-label={dark ? "Switch to light mode" : "Switch to dark mode"}>
            {dark ? <LightModeOutlined fontSize="small" /> : <DarkModeOutlined fontSize="small" />}
          </IconButton>
        </Tooltip>

        <Box className="vy-login-form-content">
          <Typography component="h1" id="login-title" className="vy-login-title">Sign in</Typography>
          <Typography className="vy-login-subtitle">Use your company account.</Typography>

          <Box component="form" className="vy-login-form" onSubmit={handleLocalLogin} aria-busy={loading} noValidate={false}>
            <TextField id="login-username" variant="outlined" type="text" label="Username or email" autoComplete="username" autoCapitalize="none" autoCorrect="off" autoFocus required fullWidth
              value={username} onChange={(e) => setUsername(e.target.value)} />
            <TextField id="login-password" variant="outlined" type={showPassword ? "text" : "password"} label="Password" autoComplete="current-password" required fullWidth
              value={password} onChange={(e) => setPassword(e.target.value)} onKeyDown={checkCapsLock} onKeyUp={checkCapsLock} onBlur={() => setCapsLock(false)}
              slotProps={{ input: {
                endAdornment: (
                  <InputAdornment position="end">
                    <IconButton type="button" aria-label={showPassword ? "Hide password" : "Show password"} aria-pressed={showPassword} onClick={() => setShowPassword((prev) => !prev)} onMouseDown={(e) => e.preventDefault()} edge="end" size="small">
                      {showPassword ? <VisibilityOffOutlined fontSize="small" /> : <VisibilityOutlined fontSize="small" />}
                    </IconButton>
                  </InputAdornment>
                ),
              } }} />
            <Box className="vy-login-row">
              {capsLock ? <span className="vy-login-caps" role="status"><ErrorOutlineRounded sx={{ fontSize: 16 }} /> Caps Lock is on</span> : <span />}
              <Box component="a" href="/set-password" className="vy-login-link">Forgot your password?</Box>
            </Box>

            {error && <Alert severity="error" className="vy-login-error">{error}</Alert>}
            {!online && <Alert severity="warning" className="vy-login-error">You are offline. Connect to the internet to sign in.</Alert>}

            <Button className="vy-login-submit" type="submit" size="large" variant="contained" disableElevation fullWidth
              loading={loading} loadingPosition="end" disabled={!online} endIcon={<ArrowForwardRounded />}>
              Sign in
            </Button>

            {!isDesktopApp() && <Divider className="vy-login-divider"><span>or</span></Divider>}
            <Box className="vy-login-google"><GoogleSignInButton onCredential={handleGoogleLogin} disabled={loading || !online} theme={dark ? "filled_black" : "outline"} /></Box>
          </Box>

          <Box className="vy-login-help">
            <Box component="a" href="/hr" className="vy-login-link">Employee? Sign in to Vynerix HRMS <ArrowForwardRounded sx={{ fontSize: 16 }} /></Box>
            <Typography className="vy-login-muted">Trouble signing in? Ask your company administrator.</Typography>
          </Box>
        </Box>

        <Box className="vy-login-status">
          <span className={online ? "vy-login-online" : "vy-login-offline"}>{online ? <WifiRounded sx={{ fontSize: 15 }} /> : <WifiOffRounded sx={{ fontSize: 15 }} />} {online ? "Cloud online" : "Offline"}</span>
          {buildLabel && <span>{buildLabel}</span>}
          <span>© {new Date().getFullYear()} Vynerix</span>
        </Box>
      </Box>
    </Box>
  );
};

export default Login;
