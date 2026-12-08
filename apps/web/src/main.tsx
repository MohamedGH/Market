import React from "react";
import ReactDOM from "react-dom/client";
import App from "./App";
import ConsumerStorefront from "./marketplace/ConsumerStorefront";
import "./styles.css";
import "./auth/auth.css";
import "./vendor/seller.css";
import { registerOfflineAppShell } from "./offline/registerServiceWorker";

const Root = window.location.pathname.startsWith("/shop") ? ConsumerStorefront : App;

ReactDOM.createRoot(document.getElementById("root")!).render(
  <React.StrictMode><Root /></React.StrictMode>,
);

void registerOfflineAppShell();
