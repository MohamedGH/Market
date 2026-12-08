import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from "react";
import {
  Activity, ArrowUpRight, Boxes, ChartNoAxesCombined, CircleDollarSign,
  LogOut, Package, Plus, Receipt, RefreshCw, Search, ShoppingCart,
  Store, TrendingDown, TrendingUp, X,
} from "lucide-react";
import { ApiError, apiRequest } from "../lib/api";
import type { VendorProfile, AuthUser } from "../auth/types";
import {
  enqueueOfflineOperation, failOfflineOperation, listOfflineOperations,
  loadVendorSnapshot, removeOfflineOperation, retryOfflineOperations,
  saveVendorSnapshot, type OfflineOperation, type OfflineSalePayload, type OfflineStockPayload,
} from "../offline/offlineQueue";

type Props = { token: string; user: AuthUser; vendor: VendorProfile; onLogout: () => void };
type Product = {
  id: number; sku: string | null; name: string; category: string | null; description: string | null;
  price: number; cost_price: number; unit: string; is_published: boolean; stock_quantity: number; alert_threshold: number;
};
type StockMovement = { id: number | string; product_id: number; movement_type: string; quantity: number; reason: string | null; occurred_at: string; product?: { name: string; unit: string }; pending?: boolean; syncError?: string };
type Stock = { product_id: number; name: string; sku: string | null; unit: string; quantity: number; alert_threshold: number; is_low: boolean };
type SaleItem = { id: number; label: string; quantity: number; unit_price: number; line_total: number };
type Sale = { id: number | string; reference: string; total: number | string; payment_method: string; sold_at: string; items: SaleItem[]; pending?: boolean; syncError?: string };
type Loss = { id: number; loss_type: string; quantity: number; unit_cost: number; occurred_at: string; product?: { name: string } };
type Expense = { id: number; category: string; label: string; amount: number; spent_on: string };
type Dashboard = {
  date: string; revenue: number; sales_count: number; average_basket: number; cost_of_goods: number;
  losses_cost: number; expenses: number; estimated_result: number; low_stock_count: number; active_products_count: number;
};
type View = "overview" | "products" | "stock" | "sales" | "losses" | "expenses" | "profitability";
type Modal = "product" | "sale" | "stock" | "loss" | "expense" | null;

const currency = (value: number | string) => new Intl.NumberFormat("fr-FR", { style: "currency", currency: "EUR" }).format(Number(value) || 0);
const formatDate = (value: string) => new Intl.DateTimeFormat("fr-FR", { dateStyle: "short", timeStyle: "short" }).format(new Date(value));
const localDate = () => {
  const date = new Date();
  const offset = date.getTimezoneOffset() * 60000;
  return new Date(date.getTime() - offset).toISOString().slice(0, 10);
};

const nav: { id: View; label: string; icon: typeof Store }[] = [
  { id: "overview", label: "Vue d'ensemble", icon: Activity },
  { id: "products", label: "Produits", icon: Package },
  { id: "stock", label: "Stocks", icon: Boxes },
  { id: "sales", label: "Ventes & caisse", icon: ShoppingCart },
  { id: "losses", label: "Pertes & invendus", icon: TrendingDown },
  { id: "expenses", label: "Dépenses", icon: Receipt },
  { id: "profitability", label: "Rentabilité", icon: ChartNoAxesCombined },
];

function Metric({ label, value, note, icon: Icon, tone = "green" }: {
  label: string; value: string; note: string; icon: typeof Store; tone?: "green" | "blue" | "orange" | "purple";
}) {
  return <article className="seller-metric"><span className={"seller-metric-icon " + tone}><Icon size={18} /></span><small>{label}</small><strong>{value}</strong><span>{note}</span></article>;
}

function Empty({ title, description, action }: { title: string; description: string; action?: ReactNode }) {
  return <div className="seller-empty"><Package size={28} /><strong>{title}</strong><p>{description}</p>{action}</div>;
}

export default function SellerPortal({ token, user, vendor, onLogout }: Props) {
  const [view, setView] = useState<View>("overview");
  const [products, setProducts] = useState<Product[]>([]);
  const [stock, setStock] = useState<Stock[]>([]);
  const [movements, setMovements] = useState<StockMovement[]>([]);
  const [sales, setSales] = useState<Sale[]>([]);
  const [losses, setLosses] = useState<Loss[]>([]);
  const [expenses, setExpenses] = useState<Expense[]>([]);
  const [dashboard, setDashboard] = useState<Dashboard | null>(null);
  const [modal, setModal] = useState<Modal>(null);
  const [editingProduct, setEditingProduct] = useState<Product | null>(null);
  const [operationKey, setOperationKey] = useState("");
  const [search, setSearch] = useState("");
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [offline, setOffline] = useState(!navigator.onLine);
  const [syncing, setSyncing] = useState(false);
  const [pendingOperations, setPendingOperations] = useState<OfflineOperation[]>([]);
  const syncingRef = useRef(false);

  const base = "/vendor/" + vendor.id;
  const snapshotKey = "vendor-" + vendor.id;

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [productResult, stockResult, movementResult, salesResult, lossResult, expenseResult, dashboardResult] = await Promise.all([
        apiRequest<{ data: Product[] }>(base + "/products", token),
        apiRequest<{ data: Stock[] }>(base + "/stock", token),
        apiRequest<{ data: StockMovement[] }>(base + "/stock/movements", token),
        apiRequest<{ data: Sale[] }>(base + "/sales", token),
        apiRequest<{ data: Loss[] }>(base + "/losses", token),
        apiRequest<{ data: Expense[] }>(base + "/expenses", token),
        apiRequest<Dashboard>(base + "/dashboard", token),
      ]);
      setProducts(productResult.data);
      setStock(stockResult.data);
      setMovements(movementResult.data);
      setSales(salesResult.data);
      setLosses(lossResult.data);
      setExpenses(expenseResult.data);
      setDashboard(dashboardResult);
      await saveVendorSnapshot({
        key: snapshotKey,
        updatedAt: new Date().toISOString(),
        products: productResult.data,
        stock: stockResult.data,
        movements: movementResult.data,
        sales: salesResult.data,
        losses: lossResult.data,
        expenses: expenseResult.data,
        dashboard: dashboardResult,
      });
      setOffline(false);
    } catch (reason) {
      if (reason instanceof ApiError && reason.status === 0) {
        setOffline(true);
      } else {
        setError(reason instanceof Error ? reason.message : "Le chargement des données a échoué.");
      }
    } finally {
      setLoading(false);
    }
  }, [base, token]);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        const [snapshot, queued] = await Promise.all([
          loadVendorSnapshot(snapshotKey),
          listOfflineOperations(vendor.id),
        ]);
        if (cancelled) return;
        if (snapshot) {
          setProducts(snapshot.products as Product[]);
          setStock(snapshot.stock as Stock[]);
          setMovements(snapshot.movements as StockMovement[]);
          setSales(snapshot.sales as Sale[]);
          setLosses(snapshot.losses as Loss[]);
          setExpenses(snapshot.expenses as Expense[]);
          setDashboard(snapshot.dashboard as Dashboard);
        }
        setPendingOperations(queued);
        if (navigator.onLine) void refresh();
        else setLoading(false);
      } catch (reason) {
        if (!cancelled) {
          setError(reason instanceof Error ? reason.message : "Le cache hors connexion est inaccessible.");
          setLoading(false);
        }
      }
    })();
    return () => { cancelled = true; };
  }, [refresh, snapshotKey, vendor.id]);

  const projected = useMemo(() => {
    const nextStock = stock.map((item) => ({ ...item }));
    const byProduct = new Map(nextStock.map((item) => [item.product_id, item]));
    for (const operation of pendingOperations) {
      if (operation.status !== "pending") continue;
      if (operation.kind === "sale") {
        const payload = operation.payload as OfflineSalePayload;
        for (const line of payload.items) {
          const item = byProduct.get(line.product_id);
          if (item) item.quantity = Math.round((item.quantity - line.quantity) * 1000) / 1000;
        }
      } else {
        const payload = operation.payload as OfflineStockPayload;
        const item = byProduct.get(payload.product_id);
        if (item) item.quantity = Math.round((item.quantity + payload.quantity) * 1000) / 1000;
      }
    }
    return {
      stock: nextStock.map((item) => ({
        ...item,
        is_low: item.quantity <= item.alert_threshold,
      })),
      products: products.map((product) => ({
        ...product,
        stock_quantity: byProduct.get(product.id)?.quantity ?? product.stock_quantity,
      })),
    };
  }, [pendingOperations, products, stock]);

  const visibleSales = useMemo(() => {
    const localSales = pendingOperations
      .filter((operation) => operation.kind === "sale")
      .map((operation): Sale => {
        const payload = operation.payload as OfflineSalePayload;
        const total = payload.items.reduce((sum, item) => sum + item.unit_price * item.quantity, 0);
        const firstProduct = products.find((product) => product.id === payload.items[0]?.product_id);
        return {
          id: "local-" + operation.id,
          reference: operation.status === "failed" ? "À vérifier · " + operation.id.slice(0, 8) : "En attente · " + operation.id.slice(0, 8),
          total,
          payment_method: payload.payment_method,
          sold_at: payload.sold_at,
          pending: true,
          syncError: operation.error,
          items: payload.items.map((item, index) => ({
            id: index,
            label: products.find((product) => product.id === item.product_id)?.name ?? firstProduct?.name ?? "Produit",
            quantity: item.quantity,
            unit_price: item.unit_price,
            line_total: item.unit_price * item.quantity,
          })),
        };
      });
    return [...localSales, ...sales].sort((a, b) => b.sold_at.localeCompare(a.sold_at));
  }, [pendingOperations, products, sales]);

  const visibleMovements = useMemo(() => {
    const localMovements = pendingOperations
      .filter((operation) => operation.kind === "stock")
      .map((operation): StockMovement => {
        const payload = operation.payload as OfflineStockPayload;
        const product = products.find((item) => item.id === payload.product_id);
        return {
          id: "local-" + operation.id,
          product_id: payload.product_id,
          movement_type: payload.movement_type,
          quantity: payload.quantity,
          reason: payload.reason ?? (operation.status === "failed" ? "À vérifier" : "Saisi hors connexion"),
          occurred_at: operation.createdAt,
          product: product ? { name: product.name, unit: product.unit } : undefined,
          pending: true,
          syncError: operation.error,
        };
      });
    return [...localMovements, ...movements].sort((a, b) => b.occurred_at.localeCompare(a.occurred_at));
  }, [movements, pendingOperations, products]);

  const syncQueue = useCallback(async () => {
    if (!navigator.onLine || syncingRef.current) return;
    syncingRef.current = true;
    setSyncing(true);
    let synchronizedAny = false;
    try {
      const queued = await listOfflineOperations(vendor.id);
      for (const operation of queued) {
        if (operation.status === "failed") break;
        try {
          const path = operation.kind === "sale" ? base + "/sales" : base + "/stock/movements";
          await apiRequest(path, token, {
            method: "POST",
            body: JSON.stringify(operation.payload),
          });
          await removeOfflineOperation(operation.id);
          synchronizedAny = true;
          setPendingOperations(await listOfflineOperations(vendor.id));
        } catch (reason) {
          if (reason instanceof ApiError && reason.status === 0) {
            setOffline(true);
            break;
          }
          const message = reason instanceof Error ? reason.message : "La synchronisation a échoué.";
          await failOfflineOperation(operation.id, message);
          setPendingOperations(await listOfflineOperations(vendor.id));
          setError("Une opération hors connexion nécessite une vérification : " + message);
          break;
        }
      }
      if (synchronizedAny) await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "La file de synchronisation est inaccessible.");
    } finally {
      syncingRef.current = false;
      setSyncing(false);
    }
  }, [base, refresh, token, vendor.id]);

  useEffect(() => {
    const handleOnline = () => {
      setOffline(false);
      void syncQueue();
      void refresh();
    };
    const handleOffline = () => setOffline(true);
    const handleVisibility = () => {
      if (document.visibilityState === "visible" && navigator.onLine) void syncQueue();
    };
    window.addEventListener("online", handleOnline);
    window.addEventListener("offline", handleOffline);
    document.addEventListener("visibilitychange", handleVisibility);
    return () => {
      window.removeEventListener("online", handleOnline);
      window.removeEventListener("offline", handleOffline);
      document.removeEventListener("visibilitychange", handleVisibility);
    };
  }, [refresh, syncQueue]);

  const filteredProducts = useMemo(
    () => products.filter((product) => (product.name + " " + (product.sku ?? "") + " " + (product.category ?? "")).toLowerCase().includes(search.toLowerCase())),
    [products, search],
  );

  function openModal(next: Exclude<Modal, null>, product: Product | null = null) {
    setEditingProduct(product);
    setOperationKey(next === "sale" || next === "stock" || next === "loss" ? crypto.randomUUID() : "");
    setError("");
    setModal(next);
  }

  async function submitModal(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!modal) return;
    setBusy(true);
    setError("");
    const data = new FormData(event.currentTarget);
    const value = (key: string) => String(data.get(key) ?? "").trim();

    try {
      if (modal === "sale" || modal === "stock") {
        const idempotencyKey = operationKey || crypto.randomUUID();
        let kind: OfflineOperation["kind"];
        let payload: OfflineSalePayload | OfflineStockPayload;

        if (modal === "sale") {
          const productId = Number(value("product_id"));
          const quantity = Number(value("quantity"));
          const product = products.find((item) => item.id === productId);
          const available = projected.stock.find((item) => item.product_id === productId)?.quantity ?? 0;
          if (!product) throw new Error("Le produit sélectionné n'est pas disponible dans le catalogue local.");
          if (!Number.isFinite(quantity) || quantity <= 0) throw new Error("La quantité doit être positive.");
          if (quantity > available) throw new Error("Stock local insuffisant : " + available + " " + product.unit + " disponible(s).");
          kind = "sale";
          payload = {
            items: [{ product_id: productId, quantity, unit_price: Number(product.price) }],
            payment_method: value("payment_method") as OfflineSalePayload["payment_method"],
            sold_at: new Date().toISOString(),
            idempotency_key: idempotencyKey,
          };
        } else {
          const productId = Number(value("product_id"));
          const quantity = Number(value("quantity"));
          const movementType = value("movement_type") as OfflineStockPayload["movement_type"];
          const available = projected.stock.find((item) => item.product_id === productId)?.quantity ?? 0;
          const product = products.find((item) => item.id === productId);
          if (!product) throw new Error("Le produit sélectionné n'est pas disponible dans le catalogue local.");
          if (!Number.isFinite(quantity) || quantity === 0) throw new Error("La quantité doit être différente de zéro.");
          if (movementType === "receipt" && quantity < 0) throw new Error("Une entrée de stock doit être positive.");
          if (movementType === "adjustment" && available + quantity < 0) throw new Error("Cet ajustement ferait passer le stock sous zéro.");
          kind = "stock";
          payload = {
            product_id: productId,
            movement_type: movementType,
            quantity,
            reason: value("reason") || null,
            idempotency_key: idempotencyKey,
          };
        }

        await enqueueOfflineOperation({
          id: idempotencyKey,
          vendorId: vendor.id,
          kind,
          payload,
          createdAt: new Date().toISOString(),
          status: "pending",
        });
        setPendingOperations(await listOfflineOperations(vendor.id));
        setModal(null);
        setEditingProduct(null);
        await syncQueue();
        return;
      }

      if (modal === "product") {
        const payload = {
          name: value("name"),
          sku: value("sku") || null,
          category: value("category") || null,
          description: value("description") || null,
          price: Number(value("price")),
          cost_price: Number(value("cost_price")),
          unit: value("unit"),
          is_published: data.get("is_published") === "on",
          ...(editingProduct ? {} : {
            initial_stock: Number(value("initial_stock") || 0),
            alert_threshold: Number(value("alert_threshold") || 0),
          }),
        };
        if (editingProduct) {
          await apiRequest(base + "/products/" + editingProduct.id, token, { method: "PATCH", body: JSON.stringify(payload) });
        } else {
          await apiRequest(base + "/products", token, { method: "POST", body: JSON.stringify(payload) });
        }
      }

      if (modal === "sale") {
        await apiRequest(base + "/sales", token, {
          method: "POST",
          body: JSON.stringify({
            items: [{ product_id: Number(value("product_id")), quantity: Number(value("quantity")) }],
            payment_method: value("payment_method"),
            idempotency_key: operationKey,
          }),
        });
      }

      if (modal === "stock") {
        await apiRequest(base + "/stock/movements", token, {
          method: "POST",
          body: JSON.stringify({
            product_id: Number(value("product_id")),
            movement_type: value("movement_type"),
            quantity: Number(value("quantity")),
            reason: value("reason") || null,
            idempotency_key: operationKey,
          }),
        });
      }

      if (modal === "loss") {
        await apiRequest(base + "/losses", token, {
          method: "POST",
          body: JSON.stringify({
            product_id: Number(value("product_id")),
            loss_type: value("loss_type"),
            quantity: Number(value("quantity")),
            unit_cost: value("unit_cost") ? Number(value("unit_cost")) : null,
            notes: value("notes") || null,
            idempotency_key: operationKey,
          }),
        });
      }

      if (modal === "expense") {
        await apiRequest(base + "/expenses", token, {
          method: "POST",
          body: JSON.stringify({
            category: value("category"),
            label: value("label"),
            amount: Number(value("amount")),
            spent_on: value("spent_on"),
          }),
        });
      }

      setModal(null);
      setEditingProduct(null);
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "L'enregistrement a échoué.");
    } finally {
      setBusy(false);
    }
  }

  async function retrySynchronization() {
    await retryOfflineOperations(vendor.id);
    setPendingOperations(await listOfflineOperations(vendor.id));
    setError("");
    await syncQueue();
  }

  async function archiveProduct(product: Product) {
    if (!window.confirm("Archiver « " + product.name + " » ?")) return;
    try {
      await apiRequest(base + "/products/" + product.id, token, { method: "DELETE" });
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "L'archivage a échoué.");
    }
  }

  const title = nav.find((item) => item.id === view)?.label ?? "Vue d'ensemble";

  return (
    <div className="seller-app">
      <aside className="seller-sidebar">
        <div className="seller-logo"><span><Store size={21} /></span><strong>marché<span>connect</span></strong></div>
        <div className="seller-sidebar-caption">ESPACE PROFESSIONNEL</div>
        <div className="seller-business">
          <span className="seller-business-avatar">{vendor.business_name.slice(0, 1).toUpperCase()}</span>
          <div><strong>{vendor.business_name}</strong><small>{vendor.city || "Commerce ambulant"}</small></div>
        </div>
        <nav className="seller-nav">
          <small>GESTION QUOTIDIENNE</small>
          {nav.map((item) => <button key={item.id} className={view === item.id ? "active" : ""} onClick={() => setView(item.id)}><item.icon size={17} /><span>{item.label}</span></button>)}
        </nav>
        <div className="seller-sidebar-bottom">
          <div className="seller-user"><span>{user.name.slice(0, 1).toUpperCase()}</span><div><strong>{user.name}</strong><small>{user.email}</small></div></div>
          <button className="seller-logout" onClick={onLogout}><LogOut size={16} /> Déconnexion</button>
        </div>
      </aside>

      <main className="seller-main">
        <header className="seller-topbar">
          <div><span>Marché Connect</span><b>/</b><strong>{title}</strong></div>
          <div className="seller-top-actions"><span className="seller-live"><i className={offline ? "offline" : pendingOperations.length ? "pending" : ""} /> {offline ? "Hors connexion" : syncing ? "Synchronisation…" : pendingOperations.length ? "En attente de synchronisation" : "Synchronisé"}</span><button className="seller-icon-button" onClick={() => { void refresh(); void syncQueue(); }} title="Actualiser et synchroniser"><RefreshCw size={17} /></button></div>
        </header>

        <div className="seller-content">
          {(offline || pendingOperations.length > 0 || syncing) && <div className={offline ? "seller-offline-banner is-offline" : "seller-offline-banner"} role="status">
            <div><strong>{offline ? "Mode hors connexion" : syncing ? "Synchronisation en cours" : "Opérations à synchroniser"}</strong><span>{pendingOperations.length} opération(s) conservée(s) sur cet appareil. Les ventes et les mouvements seront envoyés automatiquement dès que le réseau sera rétabli.</span></div>
            {pendingOperations.some((operation) => operation.status === "failed") && <button className="seller-secondary" onClick={() => void retrySynchronization()}>Réessayer</button>}
            {!offline && pendingOperations.length > 0 && !syncing && <button className="seller-secondary" onClick={() => void syncQueue()}>Synchroniser</button>}
          </div>}
          <div className="seller-page-heading">
            <div><span className="seller-eyebrow">VOTRE ACTIVITÉ COMMERCIALE</span><h1>{view === "overview" ? "Bonjour " + user.name.split(" ")[0] : title}</h1><p>{view === "overview" ? "Retrouvez les chiffres et les opérations de votre commerce." : "Données enregistrées pour " + vendor.business_name + "."}</p></div>
            <div className="seller-heading-actions">
              {view === "products" && <button className="seller-primary" onClick={() => openModal("product")}><Plus size={16} /> Ajouter un produit</button>}
              {view === "sales" && <button className="seller-primary" onClick={() => openModal("sale")}><Plus size={16} /> Enregistrer une vente</button>}
              {view === "stock" && <button className="seller-primary" onClick={() => openModal("stock")}><Plus size={16} /> Mouvement de stock</button>}
              {view === "losses" && <button className="seller-primary" onClick={() => openModal("loss")}><Plus size={16} /> Déclarer une perte</button>}
              {view === "expenses" && <button className="seller-primary" onClick={() => openModal("expense")}><Plus size={16} /> Ajouter une dépense</button>}
            </div>
          </div>

          {error && <div className="seller-alert" role="alert"><span>{error}</span><button onClick={() => setError("")} aria-label="Fermer"><X size={15} /></button></div>}
          {loading && <div className="seller-loading"><span className="seller-spinner" /> Chargement de vos données…</div>}

          {!loading && view === "overview" && dashboard && <>
            {pendingOperations.length > 0 && <p className="seller-offline-note">Les indicateurs ci-dessous reflètent le dernier état serveur synchronisé. Les opérations locales en attente sont visibles dans l'historique et prises en compte dans les quantités de stock affichées.</p>}
            <div className="seller-metrics-grid">
              <Metric label="Chiffre d'affaires" value={currency(dashboard.revenue)} note={dashboard.sales_count + " vente(s) aujourd'hui"} icon={CircleDollarSign} />
              <Metric label="Panier moyen" value={currency(dashboard.average_basket)} note="sur les ventes du jour" icon={ShoppingCart} tone="blue" />
              <Metric label="Résultat estimé" value={currency(dashboard.estimated_result)} note="après coûts, pertes et frais" icon={TrendingUp} tone="purple" />
              <Metric label="Stocks à surveiller" value={String(dashboard.low_stock_count)} note={dashboard.active_products_count + " produits actifs"} icon={Boxes} tone="orange" />
            </div>
            <div className="seller-dashboard-grid">
              <section className="seller-panel">
                <div className="seller-panel-heading"><div><h2>Dernières ventes</h2><p>Transactions enregistrées sur votre compte</p></div><button onClick={() => setView("sales")}>Tout voir <ArrowUpRight size={14} /></button></div>
                {visibleSales.length ? <div className="seller-table-wrap"><table><thead><tr><th>RÉFÉRENCE</th><th>DATE</th><th>PAIEMENT</th><th>MONTANT</th></tr></thead><tbody>{visibleSales.slice(0, 6).map((sale) => <tr key={sale.id}><td className="seller-code">{sale.reference}{sale.pending && <small>{sale.syncError ?? "Stocké sur cet appareil"}</small>}</td><td>{formatDate(sale.sold_at)}</td><td>{sale.payment_method}</td><td className="seller-amount">{currency(sale.total)}</td></tr>)}</tbody></table></div> : <Empty title="Aucune vente enregistrée" description="Enregistrez votre première vente pour commencer à suivre votre activité." action={<button className="seller-primary" onClick={() => openModal("sale")}><Plus size={15} /> Nouvelle vente</button>} />}
              </section>
              <section className="seller-panel seller-alert-panel">
                <div className="seller-panel-heading"><div><h2>À surveiller</h2><p>Produits au niveau d'alerte</p></div><Boxes size={17} /></div>
                {projected.stock.filter((item) => item.is_low).length ? projected.stock.filter((item) => item.is_low).slice(0, 6).map((item) => <div className="seller-low-stock" key={item.product_id}><div><strong>{item.name}</strong><small>{item.quantity} {item.unit} · seuil {item.alert_threshold}</small></div><span>Faible</span></div>) : <Empty title="Aucune alerte de stock" description="Vos niveaux de stock sont au-dessus des seuils définis." />}
              </section>
            </div>
            <section className="seller-insight-row"><div><Activity size={19} /><span><strong>Suivi des pertes et des frais</strong><small>Les pertes, le coût des marchandises et les dépenses sont déduits séparément du résultat estimé.</small></span></div><button onClick={() => setView("profitability")}>Voir la rentabilité <ArrowUpRight size={14} /></button></section>
          </>}

          {!loading && view === "products" && <section className="seller-panel">
            <div className="seller-panel-heading"><div><h2>Catalogue produits</h2><p>{products.length} produit(s) actif(s)</p></div><label className="seller-search"><Search size={15} /><input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Rechercher un produit…" /></label></div>
            {filteredProducts.length ? <div className="seller-table-wrap"><table><thead><tr><th>PRODUIT</th><th>CATÉGORIE</th><th>PRIX PUBLIC</th><th>COÛT D'ACHAT</th><th>STOCK</th><th>ACTIONS</th></tr></thead><tbody>{filteredProducts.map((product) => <tr key={product.id}><td><strong>{product.name}</strong><small>{product.sku || "Sans référence"}</small></td><td>{product.category || "—"}</td><td className="seller-amount">{currency(product.price)} / {product.unit}</td><td>{currency(product.cost_price)}</td><td><span className={(projected.products.find((item) => item.id === product.id)?.stock_quantity ?? product.stock_quantity) <= product.alert_threshold ? "seller-stock-badge low" : "seller-stock-badge"}>{projected.products.find((item) => item.id === product.id)?.stock_quantity ?? product.stock_quantity} {product.unit}</span></td><td><button className="seller-table-action" onClick={() => openModal("product", product)}>Modifier</button><button className="seller-table-action danger" onClick={() => void archiveProduct(product)} title="Archiver">Archiver</button></td></tr>)}</tbody></table></div> : <Empty title="Votre catalogue est vide" description="Ajoutez vos produits, leurs prix, leurs coûts d'achat et vos quantités de départ." action={<button className="seller-primary" onClick={() => openModal("product")}><Plus size={15} /> Ajouter un produit</button>} />}
          </section>}

          {!loading && view === "stock" && <section className="seller-panel">
            <div className="seller-panel-heading"><div><h2>État des stocks</h2><p>Quantités et seuils d'alerte enregistrés</p></div><button className="seller-secondary" onClick={() => openModal("stock")}><Plus size={15} /> Mouvement</button></div>
            {projected.stock.length ? <div className="seller-table-wrap"><table><thead><tr><th>PRODUIT</th><th>DISPONIBLE</th><th>SEUIL D'ALERTE</th><th>ÉTAT</th></tr></thead><tbody>{projected.stock.map((item) => <tr key={item.product_id}><td><strong>{item.name}</strong><small>{item.sku || "Sans référence"}</small></td><td className="seller-amount">{item.quantity} {item.unit}</td><td>{item.alert_threshold} {item.unit}</td><td><span className={item.is_low ? "seller-stock-badge low" : "seller-stock-badge"}>{item.is_low ? "À réapprovisionner" : "Disponible"}</span></td></tr>)}</tbody></table></div> : <Empty title="Aucun stock à suivre" description="Créez un produit avec un stock initial pour démarrer." />}
            {visibleMovements.length > 0 && <div className="seller-stock-history"><h3>Historique des mouvements</h3><div className="seller-table-wrap"><table><thead><tr><th>DATE</th><th>PRODUIT</th><th>MOUVEMENT</th><th>QUANTITÉ</th><th>MOTIF</th></tr></thead><tbody>{visibleMovements.slice(0, 20).map((movement) => <tr key={movement.id}><td>{formatDate(movement.occurred_at)}</td><td>{movement.product?.name || "Produit"}</td><td>{movement.movement_type}</td><td className={movement.quantity < 0 ? "seller-negative" : "seller-amount"}>{movement.quantity > 0 ? "+" : ""}{movement.quantity}</td><td>{movement.reason || "—"}{movement.pending && <small>{movement.syncError ?? " · en attente"}</small>}</td></tr>)}</tbody></table></div></div>}
          </section>}

          {!loading && view === "sales" && <section className="seller-panel">
            <div className="seller-panel-heading"><div><h2>Historique des ventes</h2><p>Les 100 dernières transactions</p></div><button className="seller-primary" onClick={() => openModal("sale")}><Plus size={15} /> Nouvelle vente</button></div>
            {visibleSales.length ? <div className="seller-table-wrap"><table><thead><tr><th>RÉFÉRENCE</th><th>DATE</th><th>ARTICLES</th><th>PAIEMENT</th><th>TOTAL</th></tr></thead><tbody>{visibleSales.map((sale) => <tr key={sale.id}><td className="seller-code">{sale.reference}{sale.pending && <small>{sale.syncError ?? "Stocké sur cet appareil"}</small>}</td><td>{formatDate(sale.sold_at)}</td><td>{sale.items?.map((item) => item.label + " × " + item.quantity).join(", ") || "—"}</td><td>{sale.payment_method}</td><td className="seller-amount">{currency(sale.total)}</td></tr>)}</tbody></table></div> : <Empty title="Aucune vente pour le moment" description="Les ventes enregistrées apparaîtront ici." action={<button className="seller-primary" onClick={() => openModal("sale")}><Plus size={15} /> Enregistrer une vente</button>} />}
          </section>}

          {!loading && view === "losses" && <section className="seller-panel">
            <div className="seller-panel-heading"><div><h2>Pertes et invendus</h2><p>Les quantités perdues sont automatiquement retirées du stock.</p></div><button className="seller-primary" onClick={() => openModal("loss")}><Plus size={15} /> Déclarer une perte</button></div>
            {losses.length ? <div className="seller-table-wrap"><table><thead><tr><th>DATE</th><th>PRODUIT</th><th>MOTIF</th><th>QUANTITÉ</th><th>COÛT ESTIMÉ</th></tr></thead><tbody>{losses.map((loss) => <tr key={loss.id}><td>{formatDate(loss.occurred_at)}</td><td>{loss.product?.name || "Produit"}</td><td>{loss.loss_type}</td><td>{loss.quantity}</td><td className="seller-amount">{currency(Number(loss.quantity) * Number(loss.unit_cost))}</td></tr>)}</tbody></table></div> : <Empty title="Aucune perte déclarée" description="Déclarez les invendus, produits abîmés ou détériorés pour mesurer leur coût réel." />}
          </section>}

          {!loading && view === "expenses" && <section className="seller-panel">
            <div className="seller-panel-heading"><div><h2>Dépenses professionnelles</h2><p>Frais d'emplacement, transport, approvisionnement et autres charges.</p></div><button className="seller-primary" onClick={() => openModal("expense")}><Plus size={15} /> Ajouter une dépense</button></div>
            {expenses.length ? <div className="seller-table-wrap"><table><thead><tr><th>DATE</th><th>CATÉGORIE</th><th>LIBELLÉ</th><th>MONTANT</th></tr></thead><tbody>{expenses.map((expense) => <tr key={expense.id}><td>{expense.spent_on}</td><td>{expense.category}</td><td>{expense.label}</td><td className="seller-amount">{currency(expense.amount)}</td></tr>)}</tbody></table></div> : <Empty title="Aucune dépense saisie" description="Ajoutez vos frais pour calculer un résultat plus représentatif de chaque journée." />}
          </section>}

          {!loading && view === "profitability" && dashboard && <section className="seller-panel">
            <div className="seller-panel-heading"><div><h2>Rentabilité du jour</h2><p>Calcul indicatif sur les opérations enregistrées le {dashboard.date}.</p></div><span className="seller-date-chip">{dashboard.date}</span></div>
            <div className="seller-financial-lines">
              <div><span>Chiffre d'affaires</span><strong>{currency(dashboard.revenue)}</strong></div>
              <div><span>Coût des marchandises vendues</span><strong>− {currency(dashboard.cost_of_goods)}</strong></div>
              <div><span>Coût des pertes et invendus</span><strong>− {currency(dashboard.losses_cost)}</strong></div>
              <div><span>Dépenses enregistrées</span><strong>− {currency(dashboard.expenses)}</strong></div>
              <div className="result"><span>Résultat estimé avant autres charges et cotisations</span><strong>{currency(dashboard.estimated_result)}</strong></div>
            </div>
            <p className="seller-financial-footnote">Cette estimation dépend des coûts d'achat renseignés et des opérations saisies. Elle ne constitue ni une comptabilité ni un calcul de bénéfice fiscal.</p>
          </section>}
        </div>
        <footer className="seller-footer"><span>© Marché Connect</span><span><i /> Données de votre compte vendeur</span><span>Version 0.2.0</span></footer>
      </main>

      {modal && <div className="seller-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) setModal(null); }}>
        <form className="seller-modal" onSubmit={submitModal}>
          <div className="seller-modal-heading"><div><span>GESTION DU COMMERCE</span><h2>{modal === "product" ? (editingProduct ? "Modifier le produit" : "Ajouter un produit") : modal === "sale" ? "Enregistrer une vente" : modal === "stock" ? "Mouvement de stock" : modal === "loss" ? "Déclarer une perte" : "Ajouter une dépense"}</h2></div><button type="button" onClick={() => setModal(null)} disabled={busy} aria-label="Fermer"><X size={18} /></button></div>

          {modal === "product" && <>
            <div className="seller-form-grid"><label>Nom du produit<input name="name" defaultValue={editingProduct?.name ?? ""} required maxLength={160} /></label><label>Référence / SKU<input name="sku" defaultValue={editingProduct?.sku ?? ""} maxLength={80} /></label><label>Catégorie<input name="category" defaultValue={editingProduct?.category ?? ""} maxLength={100} /></label><label>Unité<select name="unit" defaultValue={editingProduct?.unit ?? "piece"}><option value="piece">Pièce</option><option value="kg">Kilogramme</option><option value="100g">100 grammes</option><option value="liter">Litre</option><option value="lot">Lot</option><option value="barquette">Barquette</option><option value="botte">Botte</option><option value="boite">Boîte</option><option value="pot">Pot</option><option value="pack">Pack</option></select></label><label>Prix de vente (€)<input name="price" type="number" step="0.01" min="0.01" defaultValue={editingProduct?.price ?? ""} required /></label><label>Coût d'achat unitaire (€)<input name="cost_price" type="number" step="0.01" min="0" defaultValue={editingProduct?.cost_price ?? 0} required /></label>
              {!editingProduct && <><label>Stock initial<input name="initial_stock" type="number" step="0.001" min="0" defaultValue="0" /></label><label>Seuil d'alerte<input name="alert_threshold" type="number" step="0.001" min="0" defaultValue="2" /></label></>}
            </div>
            <label className="seller-checkbox"><input type="checkbox" name="is_published" defaultChecked={editingProduct?.is_published ?? false} /> Publier ce produit dans la vitrine consommateur</label>
          </>}

          {modal === "sale" && <div className="seller-form-grid"><label className="span-two">Produit<select name="product_id" required defaultValue=""><option value="" disabled>Choisir un produit</option>{products.filter((product) => (projected.products.find((item) => item.id === product.id)?.stock_quantity ?? product.stock_quantity) > 0).map((product) => <option key={product.id} value={product.id}>{product.name} · {currency(product.price)} / {product.unit} · stock {projected.products.find((item) => item.id === product.id)?.stock_quantity ?? product.stock_quantity}</option>)}</select></label><label>Quantité<input name="quantity" type="number" min="0.001" step="0.001" defaultValue="1" required /></label><label>Moyen de paiement<select name="payment_method"><option value="cash">Espèces</option><option value="card">Carte (saisie manuelle)</option><option value="transfer">Virement</option><option value="other">Autre</option></select></label><p className="seller-modal-note span-two">Le prix est repris du catalogue. Cette saisie enregistre un règlement déclaré par le vendeur ; aucun terminal bancaire n'est connecté.</p></div>}

          {modal === "stock" && <div className="seller-form-grid"><label className="span-two">Produit<select name="product_id" required defaultValue=""><option value="" disabled>Choisir un produit</option>{projected.products.map((product) => <option key={product.id} value={product.id}>{product.name} · stock {projected.products.find((item) => item.id === product.id)?.stock_quantity ?? product.stock_quantity} {product.unit}</option>)}</select></label><label>Type de mouvement<select name="movement_type"><option value="receipt">Entrée de stock</option><option value="adjustment">Ajustement (+ ou −)</option></select></label><label>Quantité<input name="quantity" type="number" step="0.001" defaultValue="1" required /></label><label className="span-two">Motif<input name="reason" placeholder="Réapprovisionnement, correction…" maxLength={120} /></label><p className="seller-modal-note span-two">Une sortie ne peut pas faire passer le stock sous zéro. Les mouvements restent historisés.</p></div>}

          {modal === "loss" && <div className="seller-form-grid"><label className="span-two">Produit<select name="product_id" required defaultValue=""><option value="" disabled>Choisir un produit</option>{projected.products.map((product) => <option key={product.id} value={product.id}>{product.name} · stock {projected.products.find((item) => item.id === product.id)?.stock_quantity ?? product.stock_quantity} {product.unit}</option>)}</select></label><label>Motif<select name="loss_type"><option value="unsold">Invendu</option><option value="spoiled">Périmé / détérioré</option><option value="damaged">Abîmé</option><option value="other">Autre</option></select></label><label>Quantité<input name="quantity" type="number" min="0.001" step="0.001" defaultValue="1" required /></label><label className="span-two">Coût d'achat unitaire (€)<input name="unit_cost" type="number" min="0" step="0.01" placeholder="Vide = coût d'achat du produit" /></label><label className="span-two">Commentaire<input name="notes" maxLength={2000} placeholder="Détail facultatif" /></label></div>}

          {modal === "expense" && <div className="seller-form-grid"><label>Catégorie<select name="category"><option>Emplacement</option><option>Transport</option><option>Approvisionnement</option><option>Matériel</option><option>Énergie</option><option>Autre</option></select></label><label>Date<input name="spent_on" type="date" defaultValue={localDate()} required /></label><label className="span-two">Libellé<input name="label" placeholder="Ex. droit de place du marché" required maxLength={160} /></label><label className="span-two">Montant (€)<input name="amount" type="number" min="0.01" step="0.01" required /></label></div>}

          <div className="seller-modal-actions"><button type="button" className="seller-secondary" disabled={busy} onClick={() => setModal(null)}>Annuler</button><button type="submit" className="seller-primary" disabled={busy}>{busy ? "Enregistrement…" : "Enregistrer"}</button></div>
        </form>
      </div>}
    </div>
  );
}