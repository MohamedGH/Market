import { useCallback, useEffect, useMemo, useState } from "react";
import { ArrowLeft, ArrowRight, Bell, CheckCircle2, CircleAlert, LoaderCircle, Minus, PackageCheck, Plus, RefreshCw, ShoppingBag, Store } from "lucide-react";
import { ApiError, apiRequest } from "../lib/api";
import "./consumer.css";

type MarketplaceProduct = {
  id: number;
  name: string;
  category: string | null;
  description: string | null;
  price: number;
  unit: string;
  stock_quantity: number;
  vendor: { id: number; name: string; slug: string; city: string | null; checkout_enabled: boolean };
};
type CheckoutResponse = { checkout_url?: string; tracking_url?: string; order_reference?: string; total?: number; currency?: string; already_paid?: boolean; status?: string };
type PublicOrderEvent = { id: number; event_type: string; from_status: string | null; to_status: string | null; title: string; description: string | null; severity: string; created_at: string };
type PublicOrder = {
  reference: string; status: string; fulfillment_status: string; total: number; currency: string;
  paid_at: string | null; created_at: string; updated_at: string;
  vendor: { id?: number; name: string | null; city: string | null };
  items: Array<{ product_id: number | null; label: string; quantity: number; line_total: number }>;
  events: PublicOrderEvent[];
};
const money = new Intl.NumberFormat("fr-FR", { style: "currency", currency: "EUR" });
function statusLabel(status: string): string {
  switch (status) {
    case "paid": return "Paiement confirmé";
    case "refund_pending": return "Remboursement en cours";
    case "refunded": return "Paiement remboursé";
    case "refund_required": return "Le remboursement doit être vérifié par le vendeur";
    case "awaiting_payment": return "En attente du paiement";
    case "confirmed": return "Commande confirmée";
    case "preparing": return "En préparation";
    case "ready": return "Prête à récupérer";
    case "completed": return "Commande remise";
    case "expired": return "Session de paiement expirée";
    case "failed": return "Paiement refusé";
    default: return "Paiement en cours de vérification";
  }
}

const fulfillmentSteps = [
  { key: "confirmed", label: "Confirmée", detail: "Le paiement est validé" },
  { key: "preparing", label: "Préparation", detail: "Le vendeur prépare les articles" },
  { key: "ready", label: "Prête", detail: "Vous pouvez récupérer la commande" },
  { key: "completed", label: "Remise", detail: "Commande récupérée" },
];

export default function ConsumerStorefront() {
  const [products, setProducts] = useState<MarketplaceProduct[]>([]);
  const [cart, setCart] = useState<Record<number, number>>(() => {
    try {
      const saved = window.sessionStorage.getItem("market-checkout-cart");
      return saved ? JSON.parse(saved) as Record<number, number> : {};
    } catch {
      return {};
    }
  });
  const [customerName, setCustomerName] = useState("");
  const [customerEmail, setCustomerEmail] = useState("");
  const [loading, setLoading] = useState(true);
  const [busyVendor, setBusyVendor] = useState<number | null>(null);
  const [checkoutAttempts, setCheckoutAttempts] = useState<Record<number, { fingerprint: string; key: string }>>(() => {
    try {
      const saved = window.sessionStorage.getItem("market-checkout-attempts");
      return saved ? JSON.parse(saved) as Record<number, { fingerprint: string; key: string }> : {};
    } catch {
      return {};
    }
  });
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [order, setOrder] = useState<PublicOrder | null>(null);
  const [checkingOrder, setCheckingOrder] = useState(false);
  const [trackingReady, setTrackingReady] = useState(false);
  const [trackingBusy, setTrackingBusy] = useState(false);
  const [trackingError, setTrackingError] = useState("");
  const [lastTrackingUpdate, setLastTrackingUpdate] = useState<string | null>(null);
  const params = new URLSearchParams(window.location.search);
  const sessionId = params.get("session_id");
  const paymentResult = params.get("payment");
  const trackReference = params.get("track");
  const trackExpires = params.get("track_expires");
  const trackSignature = params.get("track_signature");
  const trackingPath = trackReference && trackExpires && trackSignature
    ? "/marketplace/orders/" + encodeURIComponent(trackReference) + "/tracking?expires=" + encodeURIComponent(trackExpires) + "&signature=" + encodeURIComponent(trackSignature)
    : null;

  const refreshProducts = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const result = await apiRequest<{ data: MarketplaceProduct[] }>("/marketplace/products");
      setProducts(result.data);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Impossible de charger le catalogue.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { void refreshProducts(); }, [refreshProducts]);

  useEffect(() => {
    window.sessionStorage.setItem("market-checkout-cart", JSON.stringify(cart));
  }, [cart]);

  useEffect(() => {
    window.sessionStorage.setItem("market-checkout-attempts", JSON.stringify(checkoutAttempts));
  }, [checkoutAttempts]);

  useEffect(() => {
    if (paymentResult === "cancelled") {
      setNotice("Paiement annulé : aucun encaissement n'a été confirmé. Vous pouvez vérifier votre panier et recommencer.");
      if (trackingPath) setTrackingReady(true);
      else window.history.replaceState(null, "", "/shop");
      return;
    }
    if (!sessionId) {
      if (trackingPath) setTrackingReady(true);
      return;
    }

    let active = true;
    setCheckingOrder(true);
    setError("");
    apiRequest<{ data: PublicOrder }>("/marketplace/checkout/" + encodeURIComponent(sessionId))
      .then(async (result) => {
        if (!active) return;
        setOrder(result.data);
        setNotice(result.data.status === "paid"
          ? "Votre paiement a été confirmé par Stripe. La commande a été transmise au vendeur."
          : statusLabel(result.data.status));
        if (result.data.status === "paid") {
          setCart((current) => {
            const remaining = { ...current };
            for (const item of result.data.items) {
              if (item.product_id !== null) delete remaining[item.product_id];
            }
            return remaining;
          });
          setCheckoutAttempts((current) => {
            const remaining = { ...current };
            if (result.data.vendor.id !== undefined) delete remaining[result.data.vendor.id];
            return remaining;
          });
        }
        if (trackingPath) {
          try {
            const tracked = await apiRequest<{ data: PublicOrder }>(trackingPath);
            if (active) {
              setOrder(tracked.data);
              setLastTrackingUpdate(tracked.data.updated_at);
              setTrackingReady(true);
            }
          } catch (reason) {
            if (active) setTrackingError(reason instanceof Error ? reason.message : "Le suivi de commande est indisponible.");
          }
        }
      })
      .catch((reason) => {
        if (active) setError(reason instanceof Error ? reason.message : "Le statut de cette commande est indisponible.");
      })
      .finally(() => {
        if (active) setCheckingOrder(false);
        const cleanUrl = trackingPath
          ? "/shop?track=" + encodeURIComponent(trackReference ?? "") + "&track_expires=" + encodeURIComponent(trackExpires ?? "") + "&track_signature=" + encodeURIComponent(trackSignature ?? "")
          : "/shop";
        window.history.replaceState(null, "", cleanUrl);
      });
    return () => { active = false; };
  }, [sessionId, paymentResult, trackingPath, trackReference, trackExpires, trackSignature]);

  useEffect(() => {
    if (!trackingPath || !trackingReady) return;
    let active = true;
    const refreshTracking = async () => {
      if (!navigator.onLine) return;
      setTrackingBusy(true);
      try {
        const result = await apiRequest<{ data: PublicOrder }>(trackingPath);
        if (!active) return;
        setOrder(result.data);
        setLastTrackingUpdate(result.data.updated_at);
        setTrackingError("");
      } catch (reason) {
        if (active) setTrackingError(reason instanceof Error ? reason.message : "Impossible d'actualiser le suivi.");
      } finally {
        if (active) setTrackingBusy(false);
      }
    };
    void refreshTracking();
    const interval = window.setInterval(() => void refreshTracking(), 20000);
    window.addEventListener("online", refreshTracking);
    return () => {
      active = false;
      window.clearInterval(interval);
      window.removeEventListener("online", refreshTracking);
    };
  }, [trackingPath, trackingReady]);

  const sellers = useMemo(() => {
    const groups = new Map<number, { vendor: MarketplaceProduct["vendor"]; products: MarketplaceProduct[] }>();
    for (const product of products) {
      const group = groups.get(product.vendor.id);
      if (group) group.products.push(product);
      else groups.set(product.vendor.id, { vendor: product.vendor, products: [product] });
    }
    return [...groups.values()];
  }, [products]);

  const cartTotal = useMemo(() => products.reduce((sum, product) =>
    sum + product.price * (cart[product.id] ?? 0), 0), [products, cart]);

  function changeQuantity(product: MarketplaceProduct, delta: number) {
    setCart((current) => {
      const step = product.unit === "kg" || product.unit === "liter" ? 0.1 : 1;
      const next = Math.round(Math.max(0, Math.min(product.stock_quantity, (current[product.id] ?? 0) + delta * step)) * 1000) / 1000;
      const updated = { ...current };
      if (next === 0) delete updated[product.id];
      else updated[product.id] = next;
      return updated;
    });
  }

  async function startCheckout(vendorId: number) {
    setError("");
    setNotice("");
    if (!customerName.trim()) { setError("Indiquez votre nom avant de commander."); return; }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(customerEmail.trim())) {
      setError("Indiquez une adresse e-mail valide pour recevoir le suivi de commande."); return;
    }
    const items = products
      .filter((product) => product.vendor.id === vendorId && (cart[product.id] ?? 0) > 0)
      .map((product) => ({ product_id: product.id, quantity: cart[product.id] }));
    if (items.length === 0) { setError("Ajoutez au moins un produit à votre panier."); return; }

    const fingerprint = JSON.stringify({ vendorId, customerName: customerName.trim(), customerEmail: customerEmail.trim(), items });
    const previousAttempt = checkoutAttempts[vendorId];
    const idempotencyKey = previousAttempt?.fingerprint === fingerprint ? previousAttempt.key : window.crypto.randomUUID();
    if (previousAttempt?.fingerprint !== fingerprint) {
      setCheckoutAttempts((current) => ({ ...current, [vendorId]: { fingerprint, key: idempotencyKey } }));
    }

    setBusyVendor(vendorId);
    try {
      const result = await apiRequest<CheckoutResponse>(
        "/marketplace/vendors/" + vendorId + "/checkout",
        undefined,
        { method: "POST", body: JSON.stringify({
          customer_name: customerName.trim(),
          customer_email: customerEmail.trim(),
          items,
          idempotency_key: idempotencyKey,
        }) },
      );
      if (result.checkout_url) { window.location.assign(result.checkout_url); return; }
      if (result.already_paid) { setNotice("Cette commande est déjà payée."); await refreshProducts(); }
      else setError("Stripe n'a pas fourni de lien de paiement. Réessayez.");
    } catch (reason) {
      if (reason instanceof ApiError && reason.status >= 400 && reason.status < 500) {
        setCheckoutAttempts((current) => {
          const remaining = { ...current };
          delete remaining[vendorId];
          return remaining;
        });
      }
      setError(reason instanceof Error ? reason.message : "Impossible de démarrer le paiement Stripe.");
    } finally {
      setBusyVendor(null);
    }
  }

  return (
    <main className="marketplace-page">
      <header className="marketplace-header">
        <a className="marketplace-brand" href="/"><span className="marketplace-brand-mark"><Store size={20} /></span><span>marché<strong>connect</strong><small>LE COMMERCE EN MOUVEMENT</small></span></a>
        <a className="marketplace-back" href="/"><ArrowLeft size={15} /> Espace professionnel</a>
      </header>
      <section className="marketplace-hero">
        <div>
          <span className="marketplace-kicker">LES MARCHÉS, DIRECTEMENT CHEZ VOUS</span>
          <h1>Commandez auprès<br />des commerçants locaux.</h1>
          <p>Choisissez vos produits, vérifiez les disponibilités et réglez votre commande sur la page de paiement sécurisée de Stripe.</p>
        </div>
        <div className="marketplace-hero-art" aria-hidden="true">🧺</div>
      </section>

      <div className="marketplace-layout">
        <section className="marketplace-catalogue">
          <div className="marketplace-section-heading">
            <div><span className="marketplace-kicker">CATALOGUE</span><h2>Produits disponibles</h2></div>
            <span className="marketplace-count"><ShoppingBag size={15} /> {products.length} produit{products.length > 1 ? "s" : ""}</span>
          </div>
          {error && <div className="marketplace-alert error" role="alert"><CircleAlert size={17} /> {error}</div>}
          {notice && <div className="marketplace-alert info" role="status"><CheckCircle2 size={17} /> {notice}</div>}

          {trackingError && <div className="marketplace-alert error" role="alert"><CircleAlert size={17} /> {trackingError}</div>}
          {order && (
            <section className="marketplace-order-status marketplace-customer-tracking" aria-live="polite">
              <div className="marketplace-order-status-head">
                <div><span className="marketplace-kicker">SUIVI DE COMMANDE · #{order.reference.slice(-8).toUpperCase()}</span><h3>{order.status === "paid" ? statusLabel(order.fulfillment_status) : statusLabel(order.status)}</h3></div>
                {order.status === "paid" ? <PackageCheck size={26} /> : <CircleAlert size={25} />}
              </div>
              <p>{order.vendor.name}{order.vendor.city ? " · " + order.vendor.city : ""}</p>
              {order.status === "paid" ? (
                <div className="marketplace-fulfillment-progress">
                  {fulfillmentSteps.map((step, index) => {
                    const activeIndex = fulfillmentSteps.findIndex((item) => item.key === order.fulfillment_status);
                    const complete = index <= activeIndex;
                    return <div key={step.key} className={"marketplace-fulfillment-step " + (complete ? "is-complete" : "") + (step.key === order.fulfillment_status ? " is-current" : "")}>
                      <span>{complete ? <CheckCircle2 size={16} /> : index + 1}</span><div><strong>{step.label}</strong><small>{step.detail}</small></div>
                    </div>;
                  })}
                </div>
              ) : <div className="marketplace-tracking-payment-state"><CircleAlert size={16} /><span>{statusLabel(order.status)}. La préparation commencera après confirmation du paiement.</span></div>}
              <ul>{order.items.map((item, index) => <li key={index}><span>{item.quantity} × {item.label}</span><strong>{money.format(item.line_total)}</strong></li>)}</ul>
              <div className="marketplace-order-total"><span>Total</span><strong>{money.format(order.total)}</strong></div>
              {order.paid_at && <small>Paiement enregistré le {new Date(order.paid_at).toLocaleString("fr-FR")}</small>}
              <div className="marketplace-customer-timeline">
                <div className="marketplace-customer-timeline-heading"><div><h4>Historique</h4><p>Les étapes sont actualisées automatiquement.</p></div><button type="button" className="marketplace-secondary" onClick={() => { if (!trackingPath) return; setTrackingBusy(true); void apiRequest<{ data: PublicOrder }>(trackingPath).then((result) => { setOrder(result.data); setLastTrackingUpdate(result.data.updated_at); setTrackingError(""); }).catch((reason) => setTrackingError(reason instanceof Error ? reason.message : "Actualisation impossible.")).finally(() => setTrackingBusy(false)); }} disabled={!trackingPath || trackingBusy}><RefreshCw size={14} /> {trackingBusy ? "Actualisation…" : "Actualiser"}</button></div>
                {order.events.length ? [...order.events].reverse().map((event) => <article key={event.id} className={"marketplace-customer-event " + event.severity}><span /><div><strong>{event.title}</strong><p>{event.description}</p><time>{new Date(event.created_at).toLocaleString("fr-FR")}</time></div></article>) : <p>Aucun événement enregistré pour le moment.</p>}
              </div>
              <div className="marketplace-tracking-footer"><span><Bell size={14} /> Notifications par e-mail lors des changements d'étape.</span><small>{lastTrackingUpdate ? "Dernière mise à jour : " + new Date(lastTrackingUpdate).toLocaleString("fr-FR") : "Suivi actualisé automatiquement."}</small></div>
            </section>
          )}
          {checkingOrder && <div className="marketplace-loading"><LoaderCircle size={18} /> Vérification du paiement auprès de Stripe…</div>}
          {loading && <div className="marketplace-loading"><LoaderCircle size={18} /> Chargement du catalogue…</div>}
          {!loading && sellers.length === 0 && (
            <div className="marketplace-empty"><Store size={28} /><h3>Aucun produit en vente pour le moment</h3><p>Les produits de démonstration et les catalogues des commerçants publiés apparaîtront ici. Le paiement sera disponible après activation de Stripe Connect par le vendeur.</p><button className="marketplace-secondary" onClick={() => void refreshProducts()}>Actualiser le catalogue</button></div>
          )}

          {!loading && sellers.map(({ vendor, products: vendorProducts }) => {
            const sellerQuantity = vendorProducts.reduce((sum, product) => sum + (cart[product.id] ?? 0), 0);
            const sellerTotal = vendorProducts.reduce((sum, product) => sum + product.price * (cart[product.id] ?? 0), 0);
            const busy = busyVendor === vendor.id;
            return (
              <section className="marketplace-vendor-section" key={vendor.id}>
                <div className="marketplace-vendor-heading">
                  <div className="marketplace-vendor-avatar"><Store size={18} /></div>
                  <div><h3>{vendor.name}</h3><p>{vendor.city || "Commerçant local"}</p></div>
                  <span>{vendorProducts.length} article{vendorProducts.length > 1 ? "s" : ""}</span>
                </div>
                <div className="marketplace-product-grid">
                  {vendorProducts.map((product) => {
                    const quantity = cart[product.id] ?? 0;
                    return (
                      <article className="marketplace-product-card" key={product.id}>
                        <div className="marketplace-product-art"><ShoppingBag size={27} /></div>
                        <div className="marketplace-product-body">
                          <span className="marketplace-product-category">{product.category || "Produit du marché"}</span>
                          <h4>{product.name}</h4>
                          {product.description && <p>{product.description}</p>}
                          <div className="marketplace-product-price">{money.format(product.price)} <small>/ {product.unit}</small></div>
                          <div className="marketplace-product-card-footer">
                            <small>{product.stock_quantity > 0 ? product.stock_quantity.toLocaleString("fr-FR", { maximumFractionDigits: 3 }) + " disponible(s)" : "Indisponible"}</small>
                            <div className="marketplace-quantity">
                              <button type="button" aria-label={"Retirer " + product.name} onClick={() => changeQuantity(product, -1)} disabled={quantity <= 0}><Minus size={13} /></button>
                              <strong>{quantity.toLocaleString("fr-FR", { maximumFractionDigits: 3 })}</strong>
                              <button type="button" aria-label={"Ajouter " + product.name} onClick={() => changeQuantity(product, 1)} disabled={quantity >= product.stock_quantity}><Plus size={13} /></button>
                            </div>
                          </div>
                        </div>
                      </article>
                    );
                  })}
                </div>
                <div className="marketplace-vendor-checkout">
                  <div><small>Votre panier chez ce vendeur</small><strong>{sellerQuantity} article{sellerQuantity > 1 ? "s" : ""} · {money.format(sellerTotal)}</strong></div>
                  <button type="button" onClick={() => void startCheckout(vendor.id)} disabled={sellerQuantity === 0 || busy || !vendor.checkout_enabled}>
                    {busy ? <><LoaderCircle size={16} /> Redirection…</> : vendor.checkout_enabled ? <>Commander et payer <ArrowRight size={16} /></> : <>Paiement bientôt disponible</>}
                  </button>
                  {!vendor.checkout_enabled && <small className="marketplace-payment-unavailable">Ce vendeur doit encore activer son compte Stripe Connect pour accepter les paiements en ligne.</small>}
                </div>
              </section>
            );
          })}
        </section>

        <aside className="marketplace-checkout-panel">
          <span className="marketplace-kicker">VOTRE PANIER</span>
          <h2>Finaliser la commande</h2>
          <p>Renseignez vos coordonnées. Le paiement s'effectue ensuite sur Stripe.</p>
          <label>Nom et prénom<input value={customerName} onChange={(event) => setCustomerName(event.target.value)} autoComplete="name" maxLength={120} placeholder="Camille Martin" /></label>
          <label>Adresse e-mail<input value={customerEmail} onChange={(event) => setCustomerEmail(event.target.value)} type="email" autoComplete="email" maxLength={190} placeholder="camille@exemple.fr" /></label>
          <div className="marketplace-checkout-summary">
            <span>Articles sélectionnés</span><strong>{Object.values(cart).reduce((sum, quantity) => sum + quantity, 0)}</strong>
            <span>Total de tous les vendeurs</span><strong>{money.format(cartTotal)}</strong>
          </div>
          <div className="marketplace-security-note"><CheckCircle2 size={16} /> Vos données de carte sont saisies uniquement sur le site sécurisé de Stripe. Market ne les stocke pas.</div>
          <div className="marketplace-separate-note">Chaque vendeur dispose de son propre paiement. Pour acheter auprès de plusieurs vendeurs, validez une commande par vendeur.</div>
          <a className="marketplace-secondary marketplace-clear-cart" href="/shop" onClick={(event) => { event.preventDefault(); setCart({}); setNotice("Panier vidé."); }}>Vider le panier</a>
          <a className="marketplace-secondary marketplace-home-link" href="/">Retour à l'accueil <ArrowLeft size={14} /></a>
        </aside>
      </div>
      <footer className="marketplace-footer">© 2026 Marché Connect · Paiements hébergés par Stripe</footer>
    </main>
  );
}
