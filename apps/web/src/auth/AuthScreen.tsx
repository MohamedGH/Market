import { useState, type FormEvent } from "react";
import { ArrowRight, LockKeyhole, Store } from "lucide-react";
import { apiRequest } from "../lib/api";
import type { AuthSession } from "./types";

type Props = {
  onAuthenticated: (session: AuthSession) => void;
  onDemo: () => void;
};

export default function AuthScreen({ onAuthenticated, onDemo }: Props) {
  const [mode, setMode] = useState<"register" | "login">("register");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    setError("");

    const form = new FormData(event.currentTarget);
    const payload: Record<string, string> = Object.fromEntries(
      Array.from(form.entries()).map(([key, value]) => [key, String(value)]),
    );

    try {
      const session = await apiRequest<AuthSession>(
        mode === "register" ? "/auth/register" : "/auth/login",
        undefined,
        { method: "POST", body: JSON.stringify(payload) },
      );
      window.localStorage.setItem("marche-connect-token", session.token);
      window.localStorage.setItem("marche-connect-session", JSON.stringify({ user: session.user, vendors: session.vendors }));
      window.sessionStorage.removeItem("marche-connect-token");
      window.sessionStorage.removeItem("marche-connect-session");
      onAuthenticated(session);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Connexion impossible.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="auth-page">
      <section className="auth-brand-panel">
        <div className="auth-brand"><span className="auth-brand-mark"><Store size={23} /></span><span>marché<strong>connect</strong></span></div>
        <div className="auth-brand-copy">
          <span className="auth-eyebrow">LE COMMERCE EN MOUVEMENT</span>
          <h1>Votre marché.<br />Votre activité.<br /><em>Vos clients.</em></h1>
          <p>Un seul espace pour gérer vos produits, suivre vos ventes et comprendre ce que chaque marché vous rapporte.</p>
        </div>
        <div className="auth-benefits">
          <span><Store size={16} /> Catalogue et stocks</span>
          <span><LockKeyhole size={16} /> Accès personnel et sécurisé</span>
          <span><ArrowRight size={16} /> Rentabilité par journée</span>
        </div>
        <small className="auth-brand-footer">MARCHÉ CONNECT · ESPACE PROFESSIONNEL</small>
      </section>

      <section className="auth-form-panel">
        <div className="auth-form-wrap">
          <span className="auth-form-kicker">ESPACE VENDEUR</span>
          <h2>{mode === "register" ? "Créez votre espace" : "Ravi de vous retrouver"}</h2>
          <p className="auth-intro">{mode === "register" ? "Commencez à piloter votre activité sur les marchés." : "Connectez-vous pour retrouver votre activité."}</p>

          <div className="auth-tabs">
            <button type="button" className={mode === "register" ? "selected" : ""} onClick={() => { setMode("register"); setError(""); }}>Créer un compte</button>
            <button type="button" className={mode === "login" ? "selected" : ""} onClick={() => { setMode("login"); setError(""); }}>Se connecter</button>
          </div>

          <form className="auth-form" onSubmit={submit}>
            {mode === "register" && <>
              <label>Votre nom<input name="name" autoComplete="name" placeholder="Camille Marchand" required maxLength={120} /></label>
              <label>Nom du commerce<input name="business_name" autoComplete="organization" placeholder="Les Jardins du Marché" required maxLength={160} /></label>
              <div className="auth-form-grid">
                <label>Activité
                  <select name="business_type" defaultValue="Alimentation">
                    <option>Alimentation</option><option>Producteur</option><option>Textile</option><option>Artisanat</option><option>Fleurs et plantes</option><option>Autre</option>
                  </select>
                </label>
                <label>Ville<input name="city" placeholder="Lille" maxLength={120} /></label>
              </div>
            </>}
            <label>Adresse e-mail<input name="email" type="email" autoComplete="email" placeholder="vous@exemple.fr" required maxLength={190} /></label>
            <label>Mot de passe<input name="password" type="password" autoComplete={mode === "register" ? "new-password" : "current-password"} placeholder={mode === "register" ? "10 caractères minimum" : "Votre mot de passe"} required minLength={mode === "register" ? 10 : 1} /></label>
            {mode === "register" && <label>Confirmer le mot de passe<input name="password_confirmation" type="password" autoComplete="new-password" placeholder="Répétez le mot de passe" required minLength={10} /></label>}

            {error && <div className="auth-error" role="alert">{error}</div>}
            <button className="auth-submit" type="submit" disabled={busy}>
              {busy ? "Veuillez patienter…" : mode === "register" ? "Créer mon espace vendeur" : "Se connecter"}
              {!busy && <ArrowRight size={17} />}
            </button>
          </form>

          <p className="auth-security-note"><LockKeyhole size={13} /> Vos données professionnelles sont accessibles uniquement à votre compte.</p>
          <a className="auth-marketplace-link" href="/shop">Découvrir les produits et commander en ligne <ArrowRight size={14} /></a>
          <button type="button" className="auth-demo-link auth-offline-demo" onClick={onDemo}>Ouvrir le mode hors ligne avec fixtures locales</button>
          <p className="auth-offline-note">Sans création de compte, sans API et sans envoi de données. Les modifications restent sur cet appareil.</p>
        </div>
      </section>
    </main>
  );
}