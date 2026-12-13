import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from "react";
import {
  Activity, AlertTriangle, ArrowUpRight, Bell, Boxes, ChartNoAxesCombined, CheckCircle2,
  CircleDollarSign, ClipboardList, Clock3, LogOut, Menu, Package, Plus, Receipt,
  RefreshCw, Search, ShoppingCart, ShoppingBag, Store, TrendingDown, TrendingUp, X, CreditCard,
} from "lucide-react";
import { ApiError, apiRequest } from "../lib/api";
import type { VendorProfile, AuthUser } from "../auth/types";
import StripePaymentsSettings from "./StripePaymentsSettings";
import StockManagement from "./StockManagement";
import PurchaseOrders from "./PurchaseOrders";
import {
  enqueueOfflineOperation, failOfflineOperation, listOfflineOperations,
  loadVendorSnapshot, removeOfflineOperation, retryOfflineOperations,
  saveVendorSnapshot, type OfflineExpensePayload, type OfflineLossPayload,
  type OfflineOperation, type OfflineSalePayload, type OfflineStockPayload,
} from "../offline/offlineQueue";

type Props = { token: string; user: AuthUser; vendor: VendorProfile; onLogout: () => void };
type Product = {
  id: number; sku: string | null; name: string; category: string | null; description: string | null;
  price: number; cost_price: number; unit: string; is_published: boolean; stock_quantity: number; alert_threshold: number;
};
type StockMovement = { id: number | string; product_id: number; movement_type: string; quantity: number; reason: string | null; occurred_at: string; product?: { name: string; unit: string }; pending?: boolean; syncError?: string };
type Stock = { product_id: number; name: string; sku: string | null; unit: string; quantity: number; alert_threshold: number; is_low: boolean };
type MarketOption = { id: number; name: string; city: string };
type SaleItem = { id: number; label: string; quantity: number; unit_price: number; line_total: number };
type Sale = { id: number | string; reference: string; total: number | string; payment_method: string; sold_at: string; items: SaleItem[]; pending?: boolean; syncError?: string };
type OrderEvent = {
  id: number; online_order_id: number; event_type: string; from_status: string | null;
  to_status: string | null; title: string; description: string | null;
  severity: "info" | "success" | "warning" | "critical"; metadata: Record<string, unknown>;
  read_at: string | null; created_at: string; order_reference?: string | null; order_status?: string | null;
};
type OnlineOrder = {
  id: number; reference: string; status: string; fulfillment_status: string; customer_name: string; customer_email: string;
  total: number; currency: string; created_at: string; paid_at: string | null; expires_at: string | null;
  needs_attention: boolean; attention_reason: string | null; issue_acknowledged_at: string | null;
  issue_acknowledgement_note: string | null; items: Array<{ label: string; unit: string; quantity: number; unit_price: number; line_total: number }>;
  events: OrderEvent[];
};
type Loss = { id: number | string; loss_type: string; quantity: number; unit_cost: number; occurred_at: string; product?: { name: string }; pending?: boolean; syncError?: string };
type Expense = { id: number | string; category: string; label: string; amount: number; spent_on: string; pending?: boolean; syncError?: string };
type SaleCartLine = { productId: number; quantity: number };
type TerminalPayment = {
  id: number;
  status: "creating" | "in_progress" | "failed" | "paid" | "cancelled" | "refunded" | "refund_pending" | "refund_required";
  total: number;
  currency: string;
  reader_action_status: string | null;
  failure_code: string | null;
  failure_message: string | null;
  sale_id: number | null;
  paid_at: string | null;
};
type Dashboard = {
  date: string; revenue: number; sales_count: number; average_basket: number; cost_of_goods: number;
  losses_cost: number; expenses: number; estimated_result: number; low_stock_count: number; active_products_count: number;
};
type View = "overview" | "products" | "stock" | "supplier-orders" | "sales" | "orders" | "losses" | "expenses" | "profitability" | "payments";
type Modal = "product" | "sale" | "stock" | "loss" | "expense" | null;

const currency = (value: number | string) => new Intl.NumberFormat("fr-FR", { style: "currency", currency: "EUR" }).format(Number(value) || 0);
const formatDate = (value: string) => new Intl.DateTimeFormat("fr-FR", { dateStyle: "short", timeStyle: "short" }).format(new Date(value));
const orderStatusLabel = (status: string) => ({
  pending: "En attente de paiement",
  paid: "Payée",
  expired: "Session expirée",
  failed: "Paiement échoué",
  refund_pending: "Remboursement en cours",
  refunded: "Remboursée",
  refund_required: "Remboursement à vérifier",
  awaiting_payment: "En attente du paiement",
  confirmed: "Commande confirmée",
  preparing: "En préparation",
  ready: "Prête à récupérer",
  completed: "Commande remise",
}[status] ?? "Statut inconnu");
const localDate = () => {
  const date = new Date();
  const offset = date.getTimezoneOffset() * 60000;
  return new Date(date.getTime() - offset).toISOString().slice(0, 10);
};

const nav: { id: View; label: string; icon: typeof Store }[] = [
  { id: "overview", label: "Vue d'ensemble", icon: Activity },
  { id: "products", label: "Produits", icon: Package },
  { id: "stock", label: "Stocks", icon: Boxes },
  { id: "supplier-orders", label: "Commandes fournisseurs", icon: ClipboardList },
  { id: "sales", label: "Ventes & caisse", icon: ShoppingCart },
  { id: "orders", label: "Commandes en ligne", icon: ShoppingBag },
  { id: "losses", label: "Pertes & invendus", icon: TrendingDown },
  { id: "expenses", label: "Dépenses", icon: Receipt },
  { id: "profitability", label: "Rentabilité", icon: ChartNoAxesCombined },
  { id: "payments", label: "Paiements Stripe", icon: CreditCard },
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
  const [mobileNavOpen, setMobileNavOpen] = useState(false);
  const [products, setProducts] = useState<Product[]>([]);
  const [stock, setStock] = useState<Stock[]>([]);
  const [marketOptions, setMarketOptions] = useState<MarketOption[]>([]);
  const [stockMarketId, setStockMarketId] = useState<number | null>(null);
  const [sales, setSales] = useState<Sale[]>([]);
  const [onlineOrders, setOnlineOrders] = useState<OnlineOrder[]>([]);
  const [orderEvents, setOrderEvents] = useState<OrderEvent[]>([]);
  const [unreadOrderEvents, setUnreadOrderEvents] = useState(0);
  const [notificationsOpen, setNotificationsOpen] = useState(false);
  const [orderFilter, setOrderFilter] = useState<"all" | "attention" | "pending" | "paid" | "closed">("all");
  const [selectedOrderId, setSelectedOrderId] = useState<number | null>(null);
  const [orderActionBusy, setOrderActionBusy] = useState(false);
  const [losses, setLosses] = useState<Loss[]>([]);
  const [expenses, setExpenses] = useState<Expense[]>([]);
  const [dashboard, setDashboard] = useState<Dashboard | null>(null);
  const [modal, setModal] = useState<Modal>(null);
  const [editingProduct, setEditingProduct] = useState<Product | null>(null);
  const [operationKey, setOperationKey] = useState("");
  const [saleCart, setSaleCart] = useState<SaleCartLine[]>([]);
  const [saleDiscount, setSaleDiscount] = useState("0");
  const [terminalPayment, setTerminalPayment] = useState<TerminalPayment | null>(null);
  const [search, setSearch] = useState("");
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [offline, setOffline] = useState(!navigator.onLine);
  const [syncing, setSyncing] = useState(false);
  const [pendingOperations, setPendingOperations] = useState<OfflineOperation[]>([]);
  const syncingRef = useRef(false);
  const mobileMenuButtonRef = useRef<HTMLButtonElement | null>(null);
  const firstMobileNavItemRef = useRef<HTMLButtonElement | null>(null);
  const mobileNavWasOpen = useRef(false);

  useEffect(() => {
    if (!mobileNavOpen) return;
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key === "Escape") setMobileNavOpen(false);
    };
    window.addEventListener("keydown", closeOnEscape);
    return () => window.removeEventListener("keydown", closeOnEscape);
  }, [mobileNavOpen]);

  useEffect(() => {
    if (mobileNavOpen) {
      mobileNavWasOpen.current = true;
      firstMobileNavItemRef.current?.focus();
    } else if (mobileNavWasOpen.current) {
      mobileNavWasOpen.current = false;
      mobileMenuButtonRef.current?.focus();
    }
  }, [mobileNavOpen]);

  const base = "/vendor/" + vendor.id;
  const snapshotKey = "vendor-" + vendor.id;

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [productResult, stockResult, movementResult, salesResult, ordersResult, orderEventsResult, lossResult, expenseResult, dashboardResult, marketResult] = await Promise.all([
        apiRequest<{ data: Product[] }>(base + "/products", token),
        apiRequest<{ data: Stock[] }>(base + "/stock", token),
        apiRequest<{ data: StockMovement[] }>(base + "/stock/movements", token),
        apiRequest<{ data: Sale[] }>(base + "/sales", token),
        apiRequest<{ data: OnlineOrder[] }>(base + "/online-orders", token),
        apiRequest<{ data: OrderEvent[]; unread_count: number }>(base + "/online-order-events", token),
        apiRequest<{ data: Loss[] }>(base + "/losses", token),
        apiRequest<{ data: Expense[] }>(base + "/expenses", token),
        apiRequest<Dashboard>(base + "/dashboard", token),
        apiRequest<{ data: MarketOption[] }>(base + "/markets", token),
      ]);
      setProducts(productResult.data);
      setStock(stockResult.data);
      setSales(salesResult.data);
      setOnlineOrders(ordersResult.data);
      setOrderEvents(orderEventsResult.data);
      setUnreadOrderEvents(orderEventsResult.unread_count);
      setLosses(lossResult.data);
      setExpenses(expenseResult.data);
      setDashboard(dashboardResult);
      setMarketOptions(marketResult.data);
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
    const loadOrderNotifications = async () => {
      if (!navigator.onLine) return;
      try {
        const result = await apiRequest<{ data: OrderEvent[]; unread_count: number }>(base + "/online-order-events", token);
        if (!cancelled) {
          setOrderEvents(result.data);
          setUnreadOrderEvents(result.unread_count);
        }
      } catch {
        // The global refresh displays API errors; background polling stays quiet.
      }
    };
    const interval = window.setInterval(() => void loadOrderNotifications(), 30000);
    window.addEventListener("online", loadOrderNotifications);
    return () => {
      cancelled = true;
      window.clearInterval(interval);
      window.removeEventListener("online", loadOrderNotifications);
    };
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
      } else if (operation.kind === "loss") {
        const payload = operation.payload as OfflineLossPayload;
        const item = byProduct.get(payload.product_id);
        if (item) item.quantity = Math.round((item.quantity - payload.quantity) * 1000) / 1000;
      } else if (operation.kind === "stock") {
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
        const subtotal = payload.items.reduce((sum, item) => sum + Math.round(item.unit_price * item.quantity * 100) / 100, 0);
        const total = Math.max(0, subtotal - (payload.discount_total ?? 0));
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

  const visibleOnlineOrders = useMemo(() => onlineOrders.filter((order) => {
    if (orderFilter === "attention") return order.needs_attention;
    if (orderFilter === "pending") return order.status === "pending";
    if (orderFilter === "paid") return order.status === "paid";
    if (orderFilter === "closed") return ["expired", "failed", "refunded", "refund_required"].includes(order.status);
    return true;
  }), [onlineOrders, orderFilter]);
  const selectedOrder = onlineOrders.find((order) => order.id === selectedOrderId) ?? null;

  const visibleLosses = useMemo(() => {
    const localLosses = pendingOperations
      .filter((operation) => operation.kind === "loss")
      .map((operation): Loss => {
        const payload = operation.payload as OfflineLossPayload;
        return {
          id: "local-" + operation.id,
          loss_type: payload.loss_type,
          quantity: payload.quantity,
          unit_cost: payload.unit_cost,
          occurred_at: payload.occurred_at,
          product: { name: products.find((product) => product.id === payload.product_id)?.name ?? "Produit" },
          pending: true,
          syncError: operation.error,
        };
      });
    return [...localLosses, ...losses].sort((a, b) => b.occurred_at.localeCompare(a.occurred_at));
  }, [losses, pendingOperations, products]);

  const visibleExpenses = useMemo(() => {
    const localExpenses = pendingOperations
      .filter((operation) => operation.kind === "expense")
      .map((operation): Expense => {
        const payload = operation.payload as OfflineExpensePayload;
        return {
          id: "local-" + operation.id,
          category: payload.category,
          label: payload.label,
          amount: payload.amount,
          spent_on: payload.spent_on,
          pending: true,
          syncError: operation.error,
        };
      });
    return [...localExpenses, ...expenses].sort((a, b) => b.spent_on.localeCompare(a.spent_on));
  }, [expenses, pendingOperations]);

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
          const endpointByKind: Record<OfflineOperation["kind"], string> = {
            sale: "/sales",
            stock: "/stock/movements",
            loss: "/losses",
            expense: "/expenses",
          };
          const path = base + endpointByKind[operation.kind];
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

  useEffect(() => {
    if (!terminalPayment || ["paid", "failed", "cancelled", "refunded", "refund_required"].includes(terminalPayment.status)) return;

    let active = true;
    let timer: number | undefined;
    const poll = async () => {
      try {
        const result = await apiRequest<{ data: TerminalPayment }>(
          base + "/payments/terminal/sessions/" + terminalPayment.id,
          token,
        );
        if (!active) return;
        setTerminalPayment(result.data);
        if (result.data.status === "paid") {
          await refresh();
        } else if (!["failed", "cancelled", "refunded"].includes(result.data.status)) {
          timer = window.setTimeout(poll, 1800);
        }
      } catch (reason) {
        if (!active) return;
        setError(reason instanceof Error ? reason.message : "Le statut du paiement Stripe n'a pas pu être actualisé.");
        timer = window.setTimeout(poll, 3000);
      }
    };

    timer = window.setTimeout(poll, 1200);
    return () => {
      active = false;
      if (timer !== undefined) window.clearTimeout(timer);
    };
  }, [base, refresh, terminalPayment?.id, terminalPayment?.status, token]);

  async function retryTerminalPayment() {
    if (!terminalPayment) return;
    setBusy(true);
    setError("");
    try {
      const result = await apiRequest<{ data: TerminalPayment }>(
        base + "/payments/terminal/sessions/" + terminalPayment.id + "/retry",
        token,
        { method: "POST" },
      );
      setTerminalPayment(result.data);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Le paiement ne peut pas être relancé.");
    } finally {
      setBusy(false);
    }
  }

  const filteredProducts = useMemo(
    () => products.filter((product) => (product.name + " " + (product.sku ?? "") + " " + (product.category ?? "")).toLowerCase().includes(search.toLowerCase())),
    [products, search],
  );

  function openModal(next: Exclude<Modal, null>, product: Product | null = null) {
    setEditingProduct(product);
    setOperationKey(next === "sale" || next === "stock" || next === "loss" || next === "expense" ? crypto.randomUUID() : "");
    if (next === "sale") {
      const firstAvailable = stockMarketId === null ? projected.products.find((item) => item.stock_quantity > 0) : products[0];
      setSaleCart(firstAvailable ? [{ productId: firstAvailable.id, quantity: 1 }] : []);
      setSaleDiscount("0");
    }
    setError("");
    setModal(next);
  }

  function addSaleCartLine() {
    const alreadySelected = new Set(saleCart.map((line) => line.productId));
    const candidate = stockMarketId === null ? projected.products.find((item) => item.stock_quantity > 0 && !alreadySelected.has(item.id)) : products.find((item) => !alreadySelected.has(item.id));
    if (!candidate) {
      setError("Tous les produits disponibles sont déjà dans le panier. Modifiez la quantité de leurs lignes.");
      return;
    }
    setSaleCart((current) => [...current, { productId: candidate.id, quantity: 1 }]);
    setError("");
  }

  function updateSaleCartLine(index: number, patch: Partial<SaleCartLine>) {
    setSaleCart((current) => current.map((line, lineIndex) => lineIndex === index ? { ...line, ...patch } : line));
  }

  const saleSubtotal = saleCart.reduce((sum, line) => {
    const product = products.find((item) => item.id === line.productId);
    return sum + (product ? Math.round(Number(product.price) * line.quantity * 100) / 100 : 0);
  }, 0);
  const saleTotal = Math.max(0, saleSubtotal - (Number(saleDiscount) || 0));

  function exportSalesCsv() {
    const csvValue = (value: string | number) => {
      let text = String(value ?? "");
      if (/^[=+\-@\t\r]/.test(text)) text = "'" + text;
      return '"' + text.replaceAll('"', '""') + '"';
    };
    const header = ["Référence", "Date", "Articles", "Paiement", "Total", "Synchronisation"];
    const rows = visibleSales.map((sale) => [
      sale.reference,
      sale.sold_at,
      sale.items.map((item) => item.label + " x " + item.quantity).join(" | "),
      sale.payment_method,
      Number(sale.total).toFixed(2),
      sale.pending ? (sale.syncError ? "À vérifier" : "En attente") : "Synchronisée",
    ]);
    const csv = "\uFEFF" + [header, ...rows].map((row) => row.map(csvValue).join(";")).join("\r\n");
    const blob = new Blob([csv], { type: "text/csv;charset=utf-8;" });
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement("a");
    anchor.href = url;
    anchor.download = "market-ventes-" + localDate() + ".csv";
    anchor.click();
    URL.revokeObjectURL(url);
  }

  async function submitModal(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!modal) return;
    setBusy(true);
    setError("");
    const data = new FormData(event.currentTarget);
    const value = (key: string) => String(data.get(key) ?? "").trim();

    try {
      if (modal === "sale" || modal === "stock" || modal === "loss" || modal === "expense") {
        const idempotencyKey = operationKey || crypto.randomUUID();
        let kind: OfflineOperation["kind"];
        let payload: OfflineOperation["payload"];

        if (modal === "sale") {
          if (stockMarketId !== null && (offline || !navigator.onLine)) throw new Error("Les ventes sur un marché nécessitent une connexion Internet pour vérifier le stock de cet emplacement.");
          if (saleCart.length === 0) throw new Error("Ajoutez au moins un produit à la vente.");
          const groupedQuantities = new Map<number, number>();
          for (const line of saleCart) {
            if (!Number.isFinite(line.quantity) || line.quantity <= 0) throw new Error("Toutes les quantités doivent être positives.");
            groupedQuantities.set(line.productId, (groupedQuantities.get(line.productId) ?? 0) + line.quantity);
          }
          const saleStock = stockMarketId === null ? projected.stock : (await apiRequest<{ data: Stock[] }>(base + "/stock?market_id=" + stockMarketId, token)).data;
          for (const [productId, requestedQuantity] of groupedQuantities) {
            const available = saleStock.find((item) => item.product_id === productId)?.quantity ?? 0;
            const product = products.find((item) => item.id === productId);
            if (!product) throw new Error("Un produit du panier n'est plus disponible dans le catalogue local.");
            if (requestedQuantity > available) {
              throw new Error("Stock insuffisant pour " + product.name + " : " + available + " " + product.unit + " disponible(s).");
            }
          }
          const discount = Number(saleDiscount) || 0;
          if (!Number.isFinite(discount) || discount < 0 || discount > saleSubtotal) {
            throw new Error("La remise doit être comprise entre 0 et le sous-total.");
          }
          if (value("payment_method") === "card") {
            if (offline || !navigator.onLine) {
              throw new Error("Le paiement par terminal Stripe nécessite une connexion Internet. La vente n'a pas été enregistrée.");
            }

            const result = await apiRequest<{ data: TerminalPayment }>(
              base + "/payments/terminal/sessions",
              token,
              {
                method: "POST",
                body: JSON.stringify({
                  items: Array.from(groupedQuantities.entries()).map(([product_id, quantity]) => ({ product_id, quantity })),
                  discount_total: Math.round(discount * 100) / 100,
                  idempotency_key: idempotencyKey,
                  ...(stockMarketId === null ? {} : { market_id: stockMarketId }),
                }),
              },
            );

            setTerminalPayment(result.data);
            setModal(null);
            setEditingProduct(null);
            setSaleCart([]);
            return;
          }
          kind = "sale";
          payload = {
            items: saleCart.map((line) => {
              const product = products.find((item) => item.id === line.productId)!;
              return {
                product_id: line.productId,
                quantity: line.quantity,
                unit_price: Number(product.price),
                cost_price: Number(product.cost_price),
              };
            }),
            discount_total: Math.round(discount * 100) / 100,
            payment_method: value("payment_method") as OfflineSalePayload["payment_method"],
            sold_at: new Date().toISOString(),
            idempotency_key: idempotencyKey,
            ...(stockMarketId === null ? {} : { market_id: stockMarketId }),
          } satisfies OfflineSalePayload;
        } else if (modal === "stock") {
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
          } satisfies OfflineStockPayload;
        } else if (modal === "loss") {
          if (stockMarketId !== null && (offline || !navigator.onLine)) throw new Error("Les pertes sur un marché nécessitent une connexion Internet pour vérifier le stock de cet emplacement.");
          const productId = Number(value("product_id"));
          const quantity = Number(value("quantity"));
          const product = products.find((item) => item.id === productId);
          const lossStock = stockMarketId === null ? projected.stock : (await apiRequest<{ data: Stock[] }>(base + "/stock?market_id=" + stockMarketId, token)).data;
          const available = lossStock.find((item) => item.product_id === productId)?.quantity ?? 0;
          const enteredCost = value("unit_cost");
          if (!product) throw new Error("Le produit sélectionné n'est pas disponible dans le catalogue local.");
          if (!Number.isFinite(quantity) || quantity <= 0) throw new Error("La quantité perdue doit être positive.");
          if (quantity > available) throw new Error("Stock insuffisant pour déclarer cette perte.");
          kind = "loss";
          payload = {
            product_id: productId,
            loss_type: value("loss_type") as OfflineLossPayload["loss_type"],
            quantity,
            unit_cost: enteredCost ? Number(enteredCost) : Number(product.cost_price),
            notes: value("notes") || null,
            occurred_at: new Date().toISOString(),
            idempotency_key: idempotencyKey,
            ...(stockMarketId === null ? {} : { market_id: stockMarketId }),
          } satisfies OfflineLossPayload;
        } else {
          const amount = Number(value("amount"));
          if (!Number.isFinite(amount) || amount <= 0) throw new Error("Le montant de la dépense doit être positif.");
          kind = "expense";
          payload = {
            category: value("category"),
            label: value("label"),
            amount,
            spent_on: value("spent_on"),
            idempotency_key: idempotencyKey,
          } satisfies OfflineExpensePayload;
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
        if (modal === "sale") setSaleCart([]);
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

  async function openOrderNotification(event: OrderEvent) {
    try {
      if (!event.read_at) {
        await apiRequest(base + "/online-order-events/" + event.id + "/read", token, { method: "POST" });
      }
      await refresh();
      setSelectedOrderId(event.online_order_id);
      setView("orders");
      setNotificationsOpen(false);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "La notification n'a pas pu être ouverte.");
    }
  }

  async function updateOrderFulfillment(order: OnlineOrder, status: "preparing" | "ready" | "completed") {
    setOrderActionBusy(true);
    try {
      await apiRequest(base + "/online-orders/" + order.id + "/fulfillment", token, {
        method: "PATCH",
        body: JSON.stringify({ status }),
      });
      setSelectedOrderId(order.id);
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "La progression de la commande n'a pas pu être mise à jour.");
    } finally {
      setOrderActionBusy(false);
    }
  }

  async function acknowledgeOrderIssue(order: OnlineOrder) {
    const note = window.prompt(
      "Note de suivi interne (facultative) :",
      order.issue_acknowledgement_note ?? "",
    );
    if (note === null) return;
    setOrderActionBusy(true);
    try {
      await apiRequest(base + "/online-orders/" + order.id + "/acknowledge", token, {
        method: "POST",
        body: JSON.stringify({ note }),
      });
      setSelectedOrderId(order.id);
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "La prise en charge n'a pas pu être enregistrée.");
    } finally {
      setOrderActionBusy(false);
    }
  }

  const title = nav.find((item) => item.id === view)?.label ?? "Vue d'ensemble";

  return (
    <div className="seller-app">
      {mobileNavOpen && <button type="button" className="seller-nav-scrim" aria-label="Fermer le menu" onClick={() => setMobileNavOpen(false)} />}
      <aside className={"seller-sidebar" + (mobileNavOpen ? " is-open" : "")}>
        <div className="seller-logo"><span><Store size={21} /></span><strong>marché<span>connect</span></strong></div>
        <div className="seller-sidebar-caption">ESPACE PROFESSIONNEL</div>
        <div className="seller-business">
          <span className="seller-business-avatar">{vendor.business_name.slice(0, 1).toUpperCase()}</span>
          <div><strong>{vendor.business_name}</strong><small>{vendor.city || "Commerce ambulant"}</small></div>
        </div>
        <nav className="seller-nav" id="seller-primary-navigation" aria-label="Navigation principale">
          <small>GESTION QUOTIDIENNE</small>
          {nav.map((item, index) => <button key={item.id} ref={index === 0 ? firstMobileNavItemRef : undefined} type="button" className={view === item.id ? "active" : ""} aria-current={view === item.id ? "page" : undefined} onClick={() => { setView(item.id); setMobileNavOpen(false); }}><item.icon size={17} /><span>{item.label}</span></button>)}
        </nav>
        <div className="seller-sidebar-bottom">
          <div className="seller-user"><span>{user.name.slice(0, 1).toUpperCase()}</span><div><strong>{user.name}</strong><small>{user.email}</small></div></div>
          <button className="seller-logout" onClick={onLogout}><LogOut size={16} /> Déconnexion</button>
        </div>
      </aside>

      <main className="seller-main">
        <header className="seller-topbar">
          <div className="seller-topbar-crumb"><button ref={mobileMenuButtonRef} type="button" className="seller-mobile-menu" onClick={() => setMobileNavOpen((open) => !open)} aria-label={mobileNavOpen ? "Fermer le menu" : "Ouvrir le menu"} aria-expanded={mobileNavOpen} aria-controls="seller-primary-navigation">{mobileNavOpen ? <X size={19} /> : <Menu size={19} />}</button><span>Marché Connect</span><b>/</b><strong>{title}</strong></div>
          <div className="seller-top-actions">
            <span className="seller-live"><i className={offline ? "offline" : pendingOperations.length ? "pending" : ""} /> {offline ? "Hors connexion" : syncing ? "Synchronisation…" : pendingOperations.length ? "En attente de synchronisation" : "Synchronisé"}</span>
            <div className="seller-notification-wrap">
              <button type="button" className="seller-icon-button seller-notification-button" onClick={() => setNotificationsOpen((open) => !open)} aria-label={unreadOrderEvents ? "Notifications non lues : " + unreadOrderEvents : "Notifications"} aria-expanded={notificationsOpen}>
                <Bell size={17} />{unreadOrderEvents > 0 && <span className="seller-notification-count">{unreadOrderEvents > 99 ? "99+" : unreadOrderEvents}</span>}
              </button>
              {notificationsOpen && <div className="seller-notification-popover" role="dialog" aria-label="Notifications des commandes">
                <div className="seller-notification-heading"><div><strong>Notifications</strong><small>{unreadOrderEvents} non lue(s)</small></div><button type="button" onClick={() => setNotificationsOpen(false)} aria-label="Fermer"><X size={15} /></button></div>
                {orderEvents.length ? orderEvents.slice(0, 8).map((event) => <button type="button" className={"seller-notification-item " + (event.read_at ? "" : "is-unread")} key={event.id} onClick={() => void openOrderNotification(event)}>
                  <span className={"seller-notification-dot " + event.severity} />
                  <span className="seller-notification-copy"><strong>{event.title}</strong><small>{event.order_reference ? "#" + event.order_reference.slice(-6).toUpperCase() + " · " : ""}{event.description ?? "Mise à jour de la commande"}</small><time>{formatDate(event.created_at)}</time></span>
                </button>) : <div className="seller-notification-empty">Aucune notification pour le moment.</div>}
              </div>}
            </div>
            <button className="seller-icon-button" onClick={() => { void refresh(); void syncQueue(); }} title="Actualiser et synchroniser"><RefreshCw size={17} /></button>
          </div>
        </header>

        <div className="seller-content">
          {terminalPayment && <div className={"seller-terminal-payment " + (terminalPayment.status === "paid" ? "is-paid" : ["failed", "refund_required"].includes(terminalPayment.status) ? "is-failed" : "")} role="status">
            <div className="seller-terminal-payment-icon"><CreditCard size={18} /></div>
            <div className="seller-terminal-payment-copy">
              <strong>{terminalPayment.status === "paid" ? "Paiement carte confirmé" : terminalPayment.status === "failed" ? "Paiement carte non autorisé" : terminalPayment.status === "cancelled" ? "Paiement annulé" : terminalPayment.status === "refunded" ? "Paiement remboursé" : terminalPayment.status === "refund_pending" ? "Remboursement en cours" : terminalPayment.status === "refund_required" ? "Remboursement à vérifier" : "Présentez la carte sur le lecteur Stripe"}</strong>
              <span>{terminalPayment.status === "paid" ? "La vente a été enregistrée et le stock a été déduit." : terminalPayment.status === "refund_pending" ? "Le paiement a été capturé, mais le remboursement est en cours de confirmation auprès de Stripe." : terminalPayment.failure_message ?? "Montant : " + currency(terminalPayment.total) + ". Le lecteur attend la carte du client."}</span>
            </div>
            {terminalPayment.status === "failed" && <button type="button" className="seller-secondary" onClick={() => void retryTerminalPayment()} disabled={busy}>Réessayer</button>}
            {["paid", "cancelled", "refunded", "refund_required"].includes(terminalPayment.status) && <button type="button" className="seller-icon-button" onClick={() => setTerminalPayment(null)} aria-label="Masquer le statut"><X size={15} /></button>}
          </div>}
          {(offline || pendingOperations.length > 0 || syncing) && <div className={offline ? "seller-offline-banner is-offline" : "seller-offline-banner"} role="status">
            <div><strong>{offline ? "Mode hors connexion" : syncing ? "Synchronisation en cours" : "Opérations à synchroniser"}</strong><span>{pendingOperations.length} opération(s) conservée(s) sur cet appareil. Ventes, stocks, pertes et dépenses seront envoyés automatiquement dès le retour du réseau.</span></div>
            {pendingOperations.some((operation) => operation.status === "failed") && <button className="seller-secondary" onClick={() => void retrySynchronization()}>Réessayer</button>}
            {!offline && pendingOperations.length > 0 && !syncing && <button className="seller-secondary" onClick={() => void syncQueue()}>Synchroniser</button>}
          </div>}
          <div className="seller-page-heading">
            <div><span className="seller-eyebrow">VOTRE ACTIVITÉ COMMERCIALE</span><h1>{view === "overview" ? "Bonjour " + user.name.split(" ")[0] : title}</h1><p>{view === "overview" ? "Retrouvez les chiffres et les opérations de votre commerce." : "Données enregistrées pour " + vendor.business_name + "."}</p></div>
            <div className="seller-heading-actions">
              {view === "products" && <button className="seller-primary" onClick={() => openModal("product")}><Plus size={16} /> Ajouter un produit</button>}
              {view === "sales" && <button className="seller-primary" onClick={() => openModal("sale")}><Plus size={16} /> Enregistrer une vente</button>}
              {view === "stock" && stockMarketId === null && <button className="seller-secondary" onClick={() => openModal("stock")}><Plus size={16} /> Mouvement rapide (dépôt central)</button>}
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
                {visibleSales.length ? <>
                  <div className="seller-table-wrap seller-desktop-table"><table><thead><tr><th>RÉFÉRENCE</th><th>DATE</th><th>PAIEMENT</th><th>MONTANT</th></tr></thead><tbody>{visibleSales.slice(0, 6).map((sale) => <tr key={sale.id}><td className="seller-code">{sale.reference}{sale.pending && <small>{sale.syncError ?? "Stocké sur cet appareil"}</small>}</td><td>{formatDate(sale.sold_at)}</td><td>{sale.payment_method === "card" ? "Carte Stripe" : sale.payment_method === "cash" ? "Espèces" : sale.payment_method === "transfer" ? "Virement" : "Autre"}</td><td className="seller-amount">{currency(sale.total)}</td></tr>)}</tbody></table></div>
                  <div className="seller-mobile-cards seller-mobile-card-list">{visibleSales.slice(0, 6).map((sale) => <article className="seller-mobile-card" key={sale.id}>
                    <div className="seller-mobile-card-heading"><div><strong>{sale.reference}</strong><small>{formatDate(sale.sold_at)}</small></div><strong className="seller-amount">{currency(sale.total)}</strong></div>
                    <div className="seller-mobile-card-footer"><span className="seller-mobile-card-tag">{sale.payment_method === "card" ? "Carte Stripe" : sale.payment_method === "cash" ? "Espèces" : sale.payment_method === "transfer" ? "Virement" : "Autre"}</span>{sale.pending && <span className="seller-mobile-card-note">{sale.syncError ?? "Stocké sur cet appareil"}</span>}</div>
                  </article>)}</div>
                </> : <Empty title="Aucune vente enregistrée" description="Enregistrez votre première vente pour commencer à suivre votre activité." action={<button className="seller-primary" onClick={() => openModal("sale")}><Plus size={15} /> Nouvelle vente</button>} />}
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
            {filteredProducts.length ? <>
              <div className="seller-table-wrap seller-desktop-table"><table><thead><tr><th>PRODUIT</th><th>CATÉGORIE</th><th>PRIX PUBLIC</th><th>COÛT D'ACHAT</th><th>STOCK</th><th>ACTIONS</th></tr></thead><tbody>{filteredProducts.map((product) => <tr key={product.id}><td><strong>{product.name}</strong><small>{product.sku || "Sans référence"}</small></td><td>{product.category || "—"}</td><td className="seller-amount">{currency(product.price)} / {product.unit}</td><td>{currency(product.cost_price)}</td><td><span className={(projected.products.find((item) => item.id === product.id)?.stock_quantity ?? product.stock_quantity) <= product.alert_threshold ? "seller-stock-badge low" : "seller-stock-badge"}>{projected.products.find((item) => item.id === product.id)?.stock_quantity ?? product.stock_quantity} {product.unit}</span></td><td><button className="seller-table-action" onClick={() => openModal("product", product)}>Modifier</button><button className="seller-table-action danger" onClick={() => void archiveProduct(product)} title="Archiver">Archiver</button></td></tr>)}</tbody></table></div>
              <div className="seller-mobile-cards seller-mobile-card-list seller-product-card-list">{filteredProducts.map((product) => {
                const currentStock = projected.products.find((item) => item.id === product.id)?.stock_quantity ?? product.stock_quantity;
                const low = currentStock <= product.alert_threshold;
                return <article className="seller-mobile-card" key={product.id}>
                  <div className="seller-mobile-card-heading"><div><strong>{product.name}</strong><small>{product.sku || "Sans référence"}</small></div><span className={low ? "seller-stock-badge low" : "seller-stock-badge"}>{currentStock} {product.unit}</span></div>
                  <dl className="seller-mobile-card-grid">
                    <div><dt>Catégorie</dt><dd>{product.category || "—"}</dd></div>
                    <div><dt>Prix public</dt><dd className="seller-amount">{currency(product.price)} / {product.unit}</dd></div>
                    <div><dt>Coût d'achat</dt><dd>{currency(product.cost_price)}</dd></div>
                    <div><dt>Seuil d'alerte</dt><dd>{product.alert_threshold} {product.unit}</dd></div>
                  </dl>
                  <div className="seller-mobile-card-actions"><button className="seller-table-action" onClick={() => openModal("product", product)}>Modifier</button><button className="seller-table-action danger" onClick={() => void archiveProduct(product)}>Archiver</button></div>
                </article>;
              })}</div>
            </> : <Empty title="Votre catalogue est vide" description="Ajoutez vos produits, leurs prix, leurs coûts d'achat et vos quantités de départ." action={<button className="seller-primary" onClick={() => openModal("product")}><Plus size={15} /> Ajouter un produit</button>} />}
          </section>}

          {!loading && view === "stock" && <StockManagement token={token} vendorId={vendor.id} marketId={stockMarketId} onMarketChange={setStockMarketId} />}

          {!loading && view === "supplier-orders" && <PurchaseOrders token={token} vendorId={vendor.id} marketId={stockMarketId} onMarketChange={setStockMarketId} />}

          {!loading && view === "sales" && <section className="seller-panel">
            <div className="seller-panel-heading seller-mobile-stack-heading"><div><h2>Historique des ventes</h2><p>Les 100 dernières transactions, y compris les ventes locales en attente</p></div><div className="seller-heading-actions"><button className="seller-secondary" onClick={exportSalesCsv}><Receipt size={14} /> Exporter CSV</button><button className="seller-primary" onClick={() => openModal("sale")}><Plus size={15} /> Nouvelle vente</button></div></div>
            {visibleSales.length ? <>
              <div className="seller-table-wrap seller-desktop-table"><table><thead><tr><th>RÉFÉRENCE</th><th>DATE</th><th>ARTICLES</th><th>PAIEMENT</th><th>TOTAL</th></tr></thead><tbody>{visibleSales.map((sale) => <tr key={sale.id}><td className="seller-code">{sale.reference}{sale.pending && <small>{sale.syncError ?? "Stocké sur cet appareil"}</small>}</td><td>{formatDate(sale.sold_at)}</td><td>{sale.items?.map((item) => item.label + " × " + item.quantity).join(", ") || "—"}</td><td>{sale.payment_method === "card" ? "Carte Stripe" : sale.payment_method === "cash" ? "Espèces" : sale.payment_method === "transfer" ? "Virement" : "Autre"}</td><td className="seller-amount">{currency(sale.total)}</td></tr>)}</tbody></table></div>
              <div className="seller-mobile-cards seller-mobile-card-list seller-sale-card-list">{visibleSales.map((sale) => <article className="seller-mobile-card" key={sale.id}>
                <div className="seller-mobile-card-heading"><div><strong>{sale.reference}</strong><small>{formatDate(sale.sold_at)}</small></div><strong className="seller-amount">{currency(sale.total)}</strong></div>
                <p className="seller-mobile-card-description">{sale.items?.map((item) => item.label + " × " + item.quantity).join(", ") || "Aucun article détaillé"}</p>
                <div className="seller-mobile-card-footer"><span className="seller-mobile-card-tag">{sale.payment_method === "card" ? "Carte Stripe" : sale.payment_method === "cash" ? "Espèces" : sale.payment_method === "transfer" ? "Virement" : "Autre"}</span>{sale.pending && <span className="seller-mobile-card-note">{sale.syncError ?? "En attente de synchronisation"}</span>}</div>
              </article>)}</div>
            </> : <Empty title="Aucune vente pour le moment" description="Les ventes enregistrées apparaîtront ici." action={<button className="seller-primary" onClick={() => openModal("sale")}><Plus size={15} /> Enregistrer une vente</button>} />}
          </section>}


          {!loading && view === "orders" && <section className="seller-orders-workspace">
            <div className="seller-panel seller-orders-overview">
              <div className="seller-panel-heading seller-mobile-stack-heading"><div><h2>Suivi des commandes</h2><p>Statuts synchronisés avec Stripe, événements horodatés et incidents à traiter.</p></div><button className="seller-secondary" onClick={() => void refresh()}><RefreshCw size={14} /> Actualiser</button></div>
              <div className="seller-order-metrics">
                <div><small>Commandes</small><strong>{onlineOrders.length}</strong></div>
                <div><small>À surveiller</small><strong className="is-warning">{onlineOrders.filter((order) => order.needs_attention).length}</strong></div>
                <div><small>En attente</small><strong>{onlineOrders.filter((order) => order.status === "pending").length}</strong></div>
                <div><small>Payées</small><strong className="is-success">{onlineOrders.filter((order) => order.status === "paid").length}</strong></div>
              </div>
              <div className="seller-order-filters" role="group" aria-label="Filtrer les commandes">
                {([
                  ["all", "Toutes"],
                  ["attention", "À traiter"],
                  ["pending", "En attente"],
                  ["paid", "Payées"],
                  ["closed", "Clôturées"],
                ] as const).map(([key, label]) => <button type="button" key={key} className={orderFilter === key ? "active" : ""} onClick={() => setOrderFilter(key)}>{label}{key === "attention" && onlineOrders.some((order) => order.needs_attention) && <span>{onlineOrders.filter((order) => order.needs_attention).length}</span>}</button>)}
              </div>
              {visibleOnlineOrders.length ? <>
                <div className="seller-table-wrap seller-desktop-table"><table><thead><tr><th>COMMANDE</th><th>CLIENT</th><th>ARTICLES</th><th>STATUT</th><th>TOTAL</th><th>SUIVI</th></tr></thead><tbody>{visibleOnlineOrders.map((order) => <tr key={order.id} className={order.needs_attention ? "seller-order-row-attention" : ""}>
                  <td className="seller-code">{"#" + order.reference.slice(-6).toUpperCase()}<small>{formatDate(order.created_at)}</small></td>
                  <td><strong>{order.customer_name}</strong><small>{order.customer_email}</small></td>
                  <td>{order.items.map((item) => item.label + " × " + item.quantity + " " + item.unit).join(", ")}</td>
                  <td><span className={order.status === "paid" || order.status === "refunded" ? "seller-stock-badge" : "seller-stock-badge low"}>{orderStatusLabel(order.status)}</span></td>
                  <td className="seller-amount">{currency(order.total)}</td>
                  <td><button type="button" className="seller-table-action" onClick={() => setSelectedOrderId(order.id)}>{selectedOrderId === order.id ? "Ouverte" : "Détails"} <ArrowUpRight size={12} /></button></td>
                </tr>)}</tbody></table></div>
                <div className="seller-mobile-cards seller-mobile-card-list seller-order-card-list">{visibleOnlineOrders.map((order) => <article className={"seller-mobile-card " + (order.needs_attention ? "seller-order-mobile-attention" : "")} key={order.id}>
                  <div className="seller-mobile-card-heading"><div><strong>{"#" + order.reference.slice(-6).toUpperCase()}</strong><small>{formatDate(order.created_at)}</small></div><strong className="seller-amount">{currency(order.total)}</strong></div>
                  <div className="seller-mobile-card-customer"><strong>{order.customer_name}</strong><a href={"mailto:" + order.customer_email}>{order.customer_email}</a></div>
                  <p className="seller-mobile-card-description">{order.items.map((item) => item.label + " × " + item.quantity + " " + item.unit).join(", ")}</p>
                  <div className="seller-mobile-card-footer"><span className={order.status === "paid" || order.status === "refunded" ? "seller-stock-badge" : "seller-stock-badge low"}>{orderStatusLabel(order.status)}</span>{order.needs_attention && <span className="seller-order-attention-tag"><AlertTriangle size={12} /> À traiter</span>}</div>
                  <button type="button" className="seller-secondary seller-order-mobile-open" onClick={() => setSelectedOrderId(order.id)}>Voir le suivi <ArrowUpRight size={13} /></button>
                </article>)}</div>
              </> : <Empty title={onlineOrders.length ? "Aucun résultat pour ce filtre" : "Aucune commande en ligne"} description={onlineOrders.length ? "Choisissez un autre filtre pour afficher les commandes." : "Les commandes reçues via la boutique Market apparaîtront ici dès leur création."} />}
            </div>
            {selectedOrder && <section className="seller-panel seller-order-detail" aria-live="polite">
              <div className="seller-panel-heading seller-order-detail-heading"><div><span className="seller-eyebrow">DOSSIER DE COMMANDE</span><h2>{"#" + selectedOrder.reference.slice(-6).toUpperCase()} · {orderStatusLabel(selectedOrder.status)}</h2><p>{selectedOrder.customer_name} · {selectedOrder.customer_email} · {currency(selectedOrder.total)}</p></div><button type="button" className="seller-icon-button" aria-label="Fermer le détail" onClick={() => setSelectedOrderId(null)}><X size={16} /></button></div>
              {selectedOrder.needs_attention && <div className={"seller-order-issue " + (selectedOrder.issue_acknowledged_at ? "is-acknowledged" : "")}>
                <AlertTriangle size={18} />
                <div><strong>{selectedOrder.issue_acknowledged_at ? "Problème pris en charge" : "Action requise"}</strong><p>{selectedOrder.attention_reason ?? "Cette commande nécessite une vérification."}</p>{selectedOrder.issue_acknowledgement_note && <small>Note : {selectedOrder.issue_acknowledgement_note}</small>}</div>
                {!selectedOrder.issue_acknowledged_at && <button type="button" className="seller-primary" onClick={() => void acknowledgeOrderIssue(selectedOrder)} disabled={orderActionBusy}>{orderActionBusy ? "Enregistrement…" : "Marquer comme pris en charge"}</button>}
                {selectedOrder.issue_acknowledged_at && <span className="seller-issue-acknowledged"><CheckCircle2 size={15} /> {formatDate(selectedOrder.issue_acknowledged_at)}</span>}
              </div>}
              <div className="seller-order-detail-grid">
                <div><small>Créée le</small><strong>{formatDate(selectedOrder.created_at)}</strong></div>
                <div><small>Expiration du paiement</small><strong>{selectedOrder.expires_at ? formatDate(selectedOrder.expires_at) : "—"}</strong></div>
                <div><small>Paiement confirmé</small><strong>{selectedOrder.paid_at ? formatDate(selectedOrder.paid_at) : "Non confirmé"}</strong></div>
              </div>
              <div className="seller-order-fulfillment">
                <div><small>Avancement communiqué au client</small><strong>{orderStatusLabel(selectedOrder.fulfillment_status)}</strong><p>Chaque étape déclenche une notification e-mail et apparaît dans le lien de suivi client.</p></div>
                {selectedOrder.status === "paid" && selectedOrder.fulfillment_status !== "completed" && <button type="button" className="seller-primary" disabled={orderActionBusy} onClick={() => void updateOrderFulfillment(selectedOrder, selectedOrder.fulfillment_status === "confirmed" ? "preparing" : selectedOrder.fulfillment_status === "preparing" ? "ready" : "completed")}>{orderActionBusy ? "Enregistrement…" : selectedOrder.fulfillment_status === "confirmed" ? "Démarrer la préparation" : selectedOrder.fulfillment_status === "preparing" ? "Marquer comme prête" : "Confirmer la remise"} <ArrowUpRight size={14} /></button>}
              </div>
              <div className="seller-order-items"><strong>Articles</strong>{selectedOrder.items.map((item, index) => <div key={index}><span>{item.label} × {item.quantity} {item.unit}</span><strong>{currency(item.line_total)}</strong></div>)}</div>
              <div className="seller-order-timeline">
                <div className="seller-order-timeline-heading"><div><h3>Historique des événements</h3><p>Chronologie des changements reçus et enregistrés par Market.</p></div><span>{selectedOrder.events.length} événement(s)</span></div>
                {selectedOrder.events.length ? [...selectedOrder.events].reverse().map((event) => <article className={"seller-order-event " + event.severity} key={event.id}>
                  <span className="seller-order-event-marker" />
                  <div><div className="seller-order-event-title"><strong>{event.title}</strong><time>{formatDate(event.created_at)}</time></div><p>{event.description}</p>{event.from_status !== event.to_status && event.to_status && <small>{event.from_status ? orderStatusLabel(event.from_status) + " → " : "Statut initial : "}{orderStatusLabel(event.to_status)}</small>}</div>
                </article>) : <p className="seller-order-no-events">Aucun événement détaillé n'a encore été enregistré.</p>}
              </div>
              <p className="seller-order-safety-note"><Clock3 size={14} /> Les états de paiement et de remboursement proviennent de Stripe. La prise en charge interne ne modifie jamais le paiement.</p>
            </section>}
          </section>}

          {!loading && view === "losses" && <section className="seller-panel">
            <div className="seller-panel-heading"><div><h2>Pertes et invendus</h2><p>Les quantités perdues sont automatiquement retirées du stock.</p></div><button className="seller-primary" onClick={() => openModal("loss")}><Plus size={15} /> Déclarer une perte</button></div>
            {visibleLosses.length ? <div className="seller-table-wrap"><table><thead><tr><th>DATE</th><th>PRODUIT</th><th>MOTIF</th><th>QUANTITÉ</th><th>COÛT ESTIMÉ</th></tr></thead><tbody>{visibleLosses.map((loss) => <tr key={loss.id}><td>{formatDate(loss.occurred_at)}{loss.pending && <small>{loss.syncError ?? "En attente de synchronisation"}</small>}</td><td>{loss.product?.name || "Produit"}</td><td>{loss.loss_type}</td><td>{loss.quantity}</td><td className="seller-amount">{currency(Number(loss.quantity) * Number(loss.unit_cost))}</td></tr>)}</tbody></table></div> : <Empty title="Aucune perte déclarée" description="Déclarez les invendus, produits abîmés ou détériorés pour mesurer leur coût réel." />}
          </section>}

          {!loading && view === "expenses" && <section className="seller-panel">
            <div className="seller-panel-heading"><div><h2>Dépenses professionnelles</h2><p>Frais d'emplacement, transport, approvisionnement et autres charges.</p></div><button className="seller-primary" onClick={() => openModal("expense")}><Plus size={15} /> Ajouter une dépense</button></div>
            {visibleExpenses.length ? <div className="seller-table-wrap"><table><thead><tr><th>DATE</th><th>CATÉGORIE</th><th>LIBELLÉ</th><th>MONTANT</th></tr></thead><tbody>{visibleExpenses.map((expense) => <tr key={expense.id}><td>{expense.spent_on}{expense.pending && <small>{expense.syncError ?? "En attente de synchronisation"}</small>}</td><td>{expense.category}</td><td>{expense.label}</td><td className="seller-amount">{currency(expense.amount)}</td></tr>)}</tbody></table></div> : <Empty title="Aucune dépense saisie" description="Ajoutez vos frais pour calculer un résultat plus représentatif de chaque journée." />}
          </section>}

          {!loading && view === "payments" && <StripePaymentsSettings token={token} vendor={vendor} />}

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
          <div className="seller-modal-heading"><div><span>GESTION DU COMMERCE</span><h2>{modal === "product" ? (editingProduct ? "Modifier le produit" : "Ajouter un produit") : modal === "sale" ? "Enregistrer une vente" : modal === "stock" ? "Mouvement de stock" : modal === "loss" ? "Déclarer une perte" : "Ajouter une dépense"}</h2></div><button type="button" onClick={() => { if (!busy) setModal(null); }} disabled={busy} aria-label="Fermer"><X size={18} /></button></div>

          {modal === "product" && <>
            <div className="seller-form-grid"><label>Nom du produit<input name="name" defaultValue={editingProduct?.name ?? ""} required maxLength={160} /></label><label>Référence / SKU<input name="sku" defaultValue={editingProduct?.sku ?? ""} maxLength={80} /></label><label>Catégorie<input name="category" defaultValue={editingProduct?.category ?? ""} maxLength={100} /></label><label>Unité<select name="unit" defaultValue={editingProduct?.unit ?? "piece"}><option value="piece">Pièce</option><option value="kg">Kilogramme</option><option value="100g">100 grammes</option><option value="liter">Litre</option><option value="lot">Lot</option><option value="barquette">Barquette</option><option value="botte">Botte</option><option value="boite">Boîte</option><option value="pot">Pot</option><option value="pack">Pack</option></select></label><label>Prix de vente (€)<input name="price" type="number" step="0.01" min="0.01" defaultValue={editingProduct?.price ?? ""} required /></label><label>Coût d'achat unitaire (€)<input name="cost_price" type="number" step="0.01" min="0" defaultValue={editingProduct?.cost_price ?? 0} required /></label>
              {!editingProduct && <><label>Stock initial<input name="initial_stock" type="number" step="0.001" min="0" defaultValue="0" /></label><label>Seuil d'alerte<input name="alert_threshold" type="number" step="0.001" min="0" defaultValue="2" /></label></>}
            </div>
            <label className="seller-checkbox"><input type="checkbox" name="is_published" defaultChecked={editingProduct?.is_published ?? false} /> Publier ce produit dans la vitrine consommateur</label>
          </>}

          {modal === "sale" && <>
            <label className="seller-cart-payment">Emplacement de vente<select value={stockMarketId ?? ""} onChange={(event) => setStockMarketId(event.target.value ? Number(event.target.value) : null)}><option value="">Dépôt central vendeur</option>{marketOptions.map((market) => <option key={market.id} value={market.id}>{market.name} · {market.city}</option>)}</select></label>
            <div className="seller-cart-toolbar"><strong>Articles de la vente</strong><button type="button" className="seller-secondary" onClick={addSaleCartLine}><Plus size={14} /> Ajouter un produit</button></div>
            <div className="seller-cart-list">
              {saleCart.map((line, index) => {
                const product = products.find((item) => item.id === line.productId);
                const available = projected.stock.find((item) => item.product_id === line.productId)?.quantity ?? 0;
                const lineTotal = product ? Math.round(Number(product.price) * line.quantity * 100) / 100 : 0;
                return <div className="seller-cart-line" key={index}>
                  <label className="seller-cart-product">Produit
                    <select value={line.productId} onChange={(event) => updateSaleCartLine(index, { productId: Number(event.target.value) })}>
                      {products.filter((item) => {
                        if (stockMarketId !== null) return true;
                        const quantity = projected.stock.find((stockItem) => stockItem.product_id === item.id)?.quantity ?? 0;
                        return quantity > 0 || item.id === line.productId;
                      }).map((item) => <option key={item.id} value={item.id}>{item.name} · {currency(item.price)}</option>)}
                    </select>
                    <small>{stockMarketId === null ? `Disponible : ${available} ${product?.unit ?? ""}` : "Stock du marché contrôlé avant validation"}</small>
                  </label>
                  <label className="seller-cart-quantity">Quantité
                    <input type="number" min="0.001" step="0.001" value={line.quantity} onChange={(event) => updateSaleCartLine(index, { quantity: Number(event.target.value) })} />
                  </label>
                  <strong className="seller-cart-line-total">{currency(lineTotal)}</strong>
                  <button type="button" className="seller-cart-remove" onClick={() => setSaleCart((current) => current.filter((_, lineIndex) => lineIndex !== index))} aria-label="Retirer ce produit"><X size={15} /></button>
                </div>;
              })}
              {saleCart.length === 0 && <p className="seller-modal-note">Aucun produit dans la vente. Ajoutez un article pour continuer.</p>}
            </div>
            <div className="seller-cart-summary">
              <label>Remise sur la vente (€)<input type="number" min="0" max={saleSubtotal.toFixed(2)} step="0.01" value={saleDiscount} onChange={(event) => setSaleDiscount(event.target.value)} /></label>
              <div><span>Sous-total</span><strong>{currency(saleSubtotal)}</strong></div>
              <div className="seller-cart-grand-total"><span>Total à encaisser</span><strong>{currency(saleTotal)}</strong></div>
            </div>
            <label className="seller-cart-payment">Moyen de paiement<select name="payment_method"><option value="cash">Espèces</option><option value="card">Carte bancaire — terminal Stripe</option><option value="transfer">Virement (déclaration)</option><option value="other">Autre (déclaration)</option></select></label>
            <p className="seller-modal-note">Les ventes en espèces, virements et autres moyens peuvent être enregistrées hors connexion. Le paiement par carte Stripe exige un lecteur associé au compte vendeur et une connexion Internet ; la vente n'est validée qu'après confirmation de Stripe.</p>
          </>}

          {modal === "stock" && <div className="seller-form-grid"><label className="span-two">Produit<select name="product_id" required defaultValue=""><option value="" disabled>Choisir un produit</option>{projected.products.map((product) => <option key={product.id} value={product.id}>{product.name} · stock {projected.products.find((item) => item.id === product.id)?.stock_quantity ?? product.stock_quantity} {product.unit}</option>)}</select></label><label>Type de mouvement<select name="movement_type"><option value="receipt">Entrée de stock</option><option value="adjustment">Ajustement (+ ou −)</option></select></label><label>Quantité<input name="quantity" type="number" step="0.001" defaultValue="1" required /></label><label className="span-two">Motif<input name="reason" placeholder="Réapprovisionnement, correction…" maxLength={120} /></label><p className="seller-modal-note span-two">Une sortie ne peut pas faire passer le stock sous zéro. Les mouvements restent historisés.</p></div>}

          {modal === "loss" && <div className="seller-form-grid"><label className="span-two">Emplacement<select value={stockMarketId ?? ""} onChange={(event) => setStockMarketId(event.target.value ? Number(event.target.value) : null)}><option value="">Dépôt central vendeur</option>{marketOptions.map((market) => <option key={market.id} value={market.id}>{market.name} · {market.city}</option>)}</select></label><label className="span-two">Produit<select name="product_id" required defaultValue=""><option value="" disabled>Choisir un produit</option>{projected.products.map((product) => <option key={product.id} value={product.id}>{product.name}{stockMarketId === null ? " · stock " + (projected.stock.find((item) => item.product_id === product.id)?.quantity ?? product.stock_quantity) + " " + product.unit : ""}</option>)}</select></label><label>Motif<select name="loss_type"><option value="unsold">Invendu</option><option value="spoiled">Périmé / détérioré</option><option value="damaged">Abîmé</option><option value="other">Autre</option></select></label><label>Quantité<input name="quantity" type="number" min="0.001" step="0.001" defaultValue="1" required /></label><label className="span-two">Coût d'achat unitaire (€)<input name="unit_cost" type="number" min="0" step="0.01" placeholder="Vide = coût d'achat du produit" /></label><label className="span-two">Commentaire<input name="notes" maxLength={2000} placeholder="Détail facultatif" /></label></div>}

          {modal === "expense" && <div className="seller-form-grid"><label>Catégorie<select name="category"><option>Emplacement</option><option>Transport</option><option>Approvisionnement</option><option>Matériel</option><option>Énergie</option><option>Autre</option></select></label><label>Date<input name="spent_on" type="date" defaultValue={localDate()} required /></label><label className="span-two">Libellé<input name="label" placeholder="Ex. droit de place du marché" required maxLength={160} /></label><label className="span-two">Montant (€)<input name="amount" type="number" min="0.01" step="0.01" required /></label></div>}

          <div className="seller-modal-actions"><button type="button" className="seller-secondary" disabled={busy} onClick={() => setModal(null)}>Annuler</button><button type="submit" className="seller-primary" disabled={busy}>{busy ? "Enregistrement…" : "Enregistrer"}</button></div>
        </form>
      </div>}
    </div>
  );
}