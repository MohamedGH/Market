import React from "react";
import ReactDOM from "react-dom/client";
import App from "./App";
import "./styles.css";
import "./auth/auth.css";
import "./vendor/seller.css";
import { registerOfflineAppShell } from "./offline/registerServiceWorker";

ReactDOM.createRoot(document.getElementById("root")!).render(
  <React.StrictMode><App /></React.StrictMode>,
);

void registerOfflineAppShell();
