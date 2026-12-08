import { useCallback, useEffect, useState } from "react";
import { AlertCircle, CheckCircle2, CreditCard, ExternalLink, LoaderCircle, RefreshCw, ShieldCheck, Smartphone } from "lucide-react";
import { ApiError, apiRequest } from "../lib/api";
import type { VendorProfile } from "../auth/types";

type Props = { token: string; vendor: VendorProfile };

type StripeStatus = {
  configured: boolean;
  account: null | {
    id: string;
    charges_enabled: boolean;
    payouts_enabled: boolean;
    details_submitted: boolean;
    requirements_due: string[];
  };
  terminal: null | {
    location_id: string | null;
    reader: null | { id: string; label: string; status: string; action_status: string | null };
  };
};

export default function StripePaymentsSettings({ token, vendor }: Props) {
  const base = "/vendor/" + vendor.id;
  const [status, setStatus] = useState<StripeStatus | null>(null);
  const [line1, setLine1] = useState("");
  const [city, setCity] = useState(vendor.city ?? "");
  const [postalCode, setPostalCode] = useState(vendor.postal_code ?? "");
  const [registrationCode, setRegistrationCode] = useState("");
  const [readerLabel, setReaderLabel] = useState("Caisse - " + vendor.business_name);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");

  const refresh = useCallback(async () => {
    setBusy(true);
    setError("");
    try {
      const result = await apiRequest<StripeStatus>(base + "/payments/stripe/status", token);
      setStatus(result);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Impossible de lire la configuration Stripe.");
    } finally {
      setBusy(false);
    }
  }, [base, token]);

  useEffect(() => {
    void refresh();
  }, [refresh]);

  async function connectStripe() {
    setBusy(true);
    setError("");
    try {
      const result = await apiRequest<{ url: string }>(base + "/payments/stripe/onboarding", token, { method: "POST" });
      window.location.assign(result.url);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Impossible de démarrer l'inscription Stripe.");
      setBusy(false);
    }
  }

  async function createLocation(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    setError("");
    setMessage("");
    try {
      await apiRequest(base + "/payments/terminal/location", token, {
        method: "POST",
        body: JSON.stringify({ line1, city, postal_code: postalCode }),
      });
      setMessage("Emplacement du terminal créé dans le compte Stripe.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Impossible de créer l'emplacement.");
    } finally {
      setBusy(false);
    }
  }

  async function registerReader(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    setError("");
    setMessage("");
    try {
      await apiRequest(base + "/payments/terminal/readers", token, {
        method: "POST",
        body: JSON.stringify({ registration_code: registrationCode, label: readerLabel }),
      });
      setRegistrationCode("");
      setMessage("Lecteur enregistré. Vérifiez qu'il apparaît en ligne avant le premier encaissement.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Impossible d'enregistrer le lecteur.");
    } finally {
      setBusy(false);
    }
  }

  const accountReady = Boolean(status?.account?.charges_enabled);
  const readerReady = Boolean(status?.terminal?.reader?.id);
  const readerOnline = status?.terminal?.reader?.status === "online";

  return (
    <section className="seller-panel seller-stripe-settings">
      <div className="seller-panel-heading">
        <div>
          <h2>Paiements par carte avec Stripe</h2>
          <p>Reliez votre compte de paiement et votre lecteur bancaire au compte vendeur.</p>
        </div>
        <button className="seller-secondary" type="button" onClick={() => void refresh()} disabled={busy}>
          <RefreshCw size={14} /> Actualiser
        </button>
      </div>

      {error && <div className="seller-alert" role="alert"><span>{error}</span><AlertCircle size={16} /></div>}
      {message && <div className="seller-stripe-success" role="status"><CheckCircle2 size={16} /> {message}</div>}

      {!status && <div className="seller-loading"><LoaderCircle size={16} /> Lecture du statut Stripe…</div>}

      {status && !status.configured && <div className="seller-stripe-step">
        <span className="seller-stripe-step-icon"><ShieldCheck size={19} /></span>
        <div>
          <strong>Stripe n'est pas encore configuré sur le serveur</strong>
          <p>Ajoutez STRIPE_SECRET_KEY et STRIPE_WEBHOOK_SECRET dans apps/api/.env, puis redémarrez Laravel. Utilisez d'abord les clés de test Stripe.</p>
        </div>
      </div>}

      {status?.configured && <>
        <div className="seller-stripe-step">
          <span className={"seller-stripe-step-icon " + (accountReady ? "is-ready" : "")}>{accountReady ? <CheckCircle2 size={19} /> : <CreditCard size={19} />}</span>
          <div className="seller-stripe-step-body">
            <strong>1. Compte Stripe Connect</strong>
            <p>{!status.account
              ? "Aucun compte de paiement n'est encore lié à ce vendeur."
              : accountReady
                ? "Compte connecté et autorisé à accepter les paiements par carte."
                : status.account.details_submitted
                  ? "Le dossier est transmis à Stripe, mais certaines vérifications restent nécessaires."
                  : "L'inscription Stripe doit être terminée avant de pouvoir encaisser."}</p>
            {status.account?.id && <small className="seller-stripe-id">{status.account.id}</small>}
            {!accountReady && <button className="seller-primary" type="button" onClick={() => void connectStripe()} disabled={busy}>
              {status.account ? "Continuer la vérification Stripe" : "Connecter mon compte Stripe"} <ExternalLink size={14} />
            </button>}
          </div>
        </div>

        {accountReady && <div className="seller-stripe-step">
          <span className={"seller-stripe-step-icon " + (status.terminal?.location_id ? "is-ready" : "")}>{status.terminal?.location_id ? <CheckCircle2 size={19} /> : <Smartphone size={19} />}</span>
          <div className="seller-stripe-step-body">
            <strong>2. Adresse du terminal</strong>
            {status.terminal?.location_id
              ? <><p>Un emplacement Stripe Terminal est configuré pour ce commerce.</p><small className="seller-stripe-id">{status.terminal.location_id}</small></>
              : <>
                  <p>Renseignez l'adresse physique du commerce ou du lieu habituel d'encaissement. Stripe l'utilise pour configurer le lecteur dans le bon pays.</p>
                  <form className="seller-stripe-form" onSubmit={createLocation}>
                    <label>Adresse<input value={line1} onChange={(event) => setLine1(event.target.value)} required placeholder="Numéro et nom de rue" /></label>
                    <div className="seller-stripe-form-row">
                      <label>Ville<input value={city} onChange={(event) => setCity(event.target.value)} required /></label>
                      <label>Code postal<input value={postalCode} onChange={(event) => setPostalCode(event.target.value)} required maxLength={12} /></label>
                    </div>
                    <button className="seller-primary" type="submit" disabled={busy}>Créer l'emplacement</button>
                  </form>
                </>}
          </div>
        </div>}

        {accountReady && status.terminal?.location_id && <div className="seller-stripe-step">
          <span className={"seller-stripe-step-icon " + (readerOnline ? "is-ready" : "")}>{readerOnline ? <CheckCircle2 size={19} /> : <CreditCard size={19} />}</span>
          <div className="seller-stripe-step-body">
            <strong>3. Lecteur de carte</strong>
            {status.terminal.reader
              ? <>
                  <p>{status.terminal.reader.label} — état : <b>{status.terminal.reader.status}</b></p>
                  <small className="seller-stripe-id">{status.terminal.reader.id}</small>
                  {!readerOnline && <p className="seller-stripe-help">Allumez le lecteur et connectez-le à Internet. Le statut sera actualisé automatiquement à la prochaine vérification.</p>}
                </>
              : <>
                  <p>Utilisez un lecteur intelligent Stripe compatible avec l'intégration server-driven (par exemple Stripe Reader S700). Sur le lecteur, ouvrez l'écran d'enregistrement pour obtenir le code d'appairage.</p>
                  <form className="seller-stripe-form" onSubmit={registerReader}>
                    <label>Code d'enregistrement<input value={registrationCode} onChange={(event) => setRegistrationCode(event.target.value)} required autoComplete="off" /></label>
                    <label>Nom du lecteur<input value={readerLabel} onChange={(event) => setReaderLabel(event.target.value)} required maxLength={100} /></label>
                    <button className="seller-primary" type="submit" disabled={busy}>Associer le lecteur</button>
                  </form>
                </>}
          </div>
        </div>}

        {accountReady && readerReady && <div className="seller-stripe-ready">
          <CheckCircle2 size={18} />
          <div><strong>Configuration de paiement terminée</strong><span>Les ventes par carte de la caisse seront envoyées au lecteur Stripe et ne seront enregistrées comme payées qu'après autorisation et capture confirmées.</span></div>
        </div>}
      </>}
    </section>
  );
}
