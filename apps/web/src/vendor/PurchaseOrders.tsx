import { useCallback, useEffect, useMemo, useState, type FormEvent } from "react";
import { ArrowDownToLine, ClipboardList, Clock3, Plus, RefreshCw, ShoppingCart, Truck, X } from "lucide-react";
import { apiRequest } from "../lib/api";
import "./purchase-orders.css";

type Props = {
  token: string;
  vendorId: number;
  marketId: number | null;
  onMarketChange: (marketId: number | null) => void;
};

type Market = { id: number; name: string; city: string };
type Supplier = { id: number; name: string; email: string | null; is_active: boolean };
type StockProduct = {
  product_id: number; name: string; sku: string | null; unit: string;
  quantity: number; alert_threshold: number; is_low: boolean;
};
type SupplierOption = {
  supplier_id: number; supplier_name: string; unit_price: number | null;
  minimum_order_quantity: number; lead_time_days: number | null; is_preferred: boolean;
};
type Suggestion = {
  product_id: number; name: string; sku: string | null; unit: string; cost_price: number;
  quantity: number; alert_threshold: number; incoming_quantity: number; target_quantity: number;
  suggested_order_quantity: number; last_purchase_price: number | null; last_supplier_name: string | null;
  supplier_options: SupplierOption[];
};
type OrderItem = {
  id: number; product_id: number | null; product_name: string; sku: string | null; unit: string;
  ordered_quantity: number | string; received_quantity: number | string; unit_price: number | string;
  product?: { name: string; sku: string | null; unit: string } | null;
};
type PurchaseOrder = {
  id: number; reference: string; status: "draft" | "ordered" | "partially_received" | "received" | "cancelled";
  market_id: number | null; subtotal: number | string; currency: string; ordered_at: string | null;
  expected_delivery_at: string | null; received_at: string | null; notes: string | null;
  receipts_count?: number; supplier?: { id: number; name: string } | null;
  market?: { id: number; name: string } | null; items: OrderItem[];
};
type PriceHistory = {
  id: number; product_name: string; unit: string; supplier_name: string;
  purchase_order_reference: string; quantity: number | string; unit_price: number | string;
  received_at: string;
};
type DraftLine = { product_id: number; name: string; unit: string; quantity: string; unit_price: string };
type Tab = "suggestions" | "orders" | "prices";

const amount = (value: number | string) => new Intl.NumberFormat("fr-FR", { style: "currency", currency: "EUR" }).format(Number(value) || 0);
const quantity = (value: number | string) => new Intl.NumberFormat("fr-FR", { maximumFractionDigits: 3 }).format(Number(value) || 0);
const dateTime = (value: string) => new Intl.DateTimeFormat("fr-FR", { dateStyle: "short", timeStyle: "short" }).format(new Date(value));
const remaining = (item: OrderItem) => Math.max(0, Number(item.ordered_quantity) - Number(item.received_quantity));

function statusLabel(status: PurchaseOrder["status"]): string {
  return ({
    draft: "Brouillon",
    ordered: "Commandée",
    partially_received: "Partiellement reçue",
    received: "Reçue",
    cancelled: "Annulée",
  })[status];
}

export default function PurchaseOrders({ token, vendorId, marketId, onMarketChange }: Props) {
  const base = "/vendor/" + vendorId;
  const scopeQuery = marketId === null ? "" : "?market_id=" + marketId;
  const [tab, setTab] = useState<Tab>("suggestions");
  const [markets, setMarkets] = useState<Market[]>([]);
  const [suppliers, setSuppliers] = useState<Supplier[]>([]);
  const [products, setProducts] = useState<StockProduct[]>([]);
  const [suggestions, setSuggestions] = useState<Suggestion[]>([]);
  const [orders, setOrders] = useState<PurchaseOrder[]>([]);
  const [prices, setPrices] = useState<PriceHistory[]>([]);
  const [draftLines, setDraftLines] = useState<DraftLine[]>([]);
  const [supplierId, setSupplierId] = useState("");
  const [expectedDelivery, setExpectedDelivery] = useState("");
  const [orderNotes, setOrderNotes] = useState("");
  const [manualProductId, setManualProductId] = useState("");
  const [supplierMapping, setSupplierMapping] = useState({ supplier_id: "", product_id: "", supplier_sku: "", unit_price: "", minimum_order_quantity: "1", lead_time_days: "", is_preferred: false });
  const [creating, setCreating] = useState(false);
  const [receivingOrder, setReceivingOrder] = useState<PurchaseOrder | null>(null);
  const [receiptQuantities, setReceiptQuantities] = useState<Record<number, string>>({});
  const [receiptPrices, setReceiptPrices] = useState<Record<number, string>>({});
  const [receiptNotes, setReceiptNotes] = useState("");
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [marketResult, supplierResult, productResult, suggestionResult, orderResult, priceResult] = await Promise.all([
        apiRequest<{ data: Market[] }>(base + "/markets", token),
        apiRequest<{ data: Supplier[] }>(base + "/suppliers", token),
        apiRequest<{ data: StockProduct[] }>(base + "/stock" + scopeQuery, token),
        apiRequest<{ data: Suggestion[] }>(base + "/purchase-orders/suggestions" + scopeQuery, token),
        apiRequest<{ data: PurchaseOrder[] }>(base + "/purchase-orders?market_id=" + (marketId ?? ""), token),
        apiRequest<{ data: PriceHistory[] }>(base + "/purchase-orders/price-history", token),
      ]);
      setMarkets(marketResult.data);
      setSuppliers(supplierResult.data);
      setProducts(productResult.data);
      setSuggestions(suggestionResult.data);
      setOrders(orderResult.data);
      setPrices(priceResult.data);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Le chargement des commandes fournisseurs a échoué.");
    } finally {
      setLoading(false);
    }
  }, [base, scopeQuery, token]);

  useEffect(() => { void refresh(); }, [refresh]);

  const lowStockCount = useMemo(() => suggestions.length, [suggestions]);
  const estimatedTotal = useMemo(
    () => draftLines.reduce((sum, line) => sum + Math.max(0, Number(line.quantity) || 0) * Math.max(0, Number(line.unit_price) || 0), 0),
    [draftLines],
  );

  function marketLabel(id: number | null): string {
    return id === null ? "Dépôt central" : markets.find((market) => market.id === id)?.name ?? "Marché";
  }

  function supplierOffer(productId: number, selectedSupplierId: number): SupplierOption | undefined {
    return suggestions.find((item) => item.product_id === productId)?.supplier_options
      .find((offer) => offer.supplier_id === selectedSupplierId);
  }

  function addProduct(productId: number) {
    const product = products.find((item) => item.product_id === productId);
    if (!product) return;
    const suggestion = suggestions.find((item) => item.product_id === productId);
    const currentSupplier = Number(supplierId);
    const offer = Number.isFinite(currentSupplier) && currentSupplier > 0
      ? supplierOffer(productId, currentSupplier)
      : suggestion?.supplier_options.find((item) => item.is_preferred) ?? suggestion?.supplier_options[0];
    const suggestedQuantity = suggestion?.suggested_order_quantity
      ? suggestion.suggested_order_quantity
      : Math.max(1, Number(product.alert_threshold) * 2 - Number(product.quantity));
    const quantityValue = Math.max(suggestedQuantity, offer?.minimum_order_quantity ?? 1);
    const priceValue = offer?.unit_price ?? suggestion?.last_purchase_price ?? 0;

    setDraftLines((current) => {
      const existing = current.find((line) => line.product_id === productId);
      if (existing) {
        return current.map((line) => line.product_id === productId
          ? { ...line, quantity: String(Math.max(Number(line.quantity), quantityValue)) }
          : line);
      }
      return [...current, {
        product_id: product.product_id,
        name: product.name,
        unit: product.unit,
        quantity: String(quantityValue),
        unit_price: String(priceValue),
      }];
    });
    if (!supplierId && offer) setSupplierId(String(offer.supplier_id));
    setCreating(true);
    setTab("suggestions");
  }

  function changeSupplier(next: string) {
    setSupplierId(next);
    const id = Number(next);
    if (!id) return;
    setDraftLines((current) => current.map((line) => {
      const offer = supplierOffer(line.product_id, id);
      if (!offer) return line;
      return {
        ...line,
        quantity: String(Math.max(Number(line.quantity), offer.minimum_order_quantity)),
        unit_price: offer.unit_price === null ? line.unit_price : String(offer.unit_price),
      };
    }));
  }

  function updateLine(productId: number, field: "quantity" | "unit_price", value: string) {
    setDraftLines((current) => current.map((line) => line.product_id === productId ? { ...line, [field]: value } : line));
  }

  async function saveSupplierMapping(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const mapping = supplierMapping;
    if (!mapping.supplier_id || !mapping.product_id) {
      setError("Choisissez un fournisseur et un produit à référencer.");
      return;
    }
    const minimum = Number(mapping.minimum_order_quantity);
    const price = mapping.unit_price.trim() === "" ? null : Number(mapping.unit_price);
    const leadTime = mapping.lead_time_days.trim() === "" ? null : Number(mapping.lead_time_days);
    if (!Number.isFinite(minimum) || minimum <= 0 || (price !== null && (!Number.isFinite(price) || price < 0)) || (leadTime !== null && (!Number.isInteger(leadTime) || leadTime < 0))) {
      setError("Vérifiez le prix, la quantité minimale et le délai d'approvisionnement.");
      return;
    }

    setBusy(true);
    setError("");
    setNotice("");
    try {
      await apiRequest(base + "/suppliers/" + mapping.supplier_id + "/products/" + mapping.product_id, token, {
        method: "PUT",
        body: JSON.stringify({
          supplier_sku: mapping.supplier_sku.trim() || null,
          unit_price: price,
          minimum_order_quantity: minimum,
          lead_time_days: leadTime,
          is_preferred: mapping.is_preferred,
        }),
      });
      setNotice("Référence fournisseur enregistrée. Elle sera proposée dans les prochains réapprovisionnements.");
      setSupplierMapping({ ...mapping, supplier_sku: "", unit_price: "", minimum_order_quantity: "1", lead_time_days: "", is_preferred: false });
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "La référence fournisseur n'a pas pu être enregistrée.");
    } finally {
      setBusy(false);
    }
  }

  async function createOrder(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!supplierId || draftLines.length === 0) {
      setError("Choisissez un fournisseur et ajoutez au moins un produit.");
      return;
    }
    const items = draftLines.map((line) => ({
      product_id: line.product_id,
      quantity: Number(line.quantity),
      unit_price: Number(line.unit_price),
    }));
    if (items.some((line) => !Number.isFinite(line.quantity) || line.quantity <= 0 || !Number.isFinite(line.unit_price) || line.unit_price < 0)) {
      setError("Vérifiez les quantités et les prix d'achat saisis.");
      return;
    }

    setBusy(true);
    setError("");
    setNotice("");
    try {
      await apiRequest(base + "/purchase-orders", token, {
        method: "POST",
        body: JSON.stringify({
          supplier_id: Number(supplierId),
          market_id: marketId,
          expected_delivery_at: expectedDelivery || null,
          notes: orderNotes.trim() || null,
          currency: "EUR",
          idempotency_key: crypto.randomUUID(),
          items,
        }),
      });
      setDraftLines([]);
      setSupplierId("");
      setExpectedDelivery("");
      setOrderNotes("");
      setCreating(false);
      setNotice("Bon de commande créé en brouillon. Confirmez-le après l'avoir transmis au fournisseur.");
      setTab("orders");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Le bon de commande n'a pas pu être créé.");
    } finally {
      setBusy(false);
    }
  }

  async function runOrderAction(order: PurchaseOrder, action: "order" | "cancel") {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await apiRequest(base + "/purchase-orders/" + order.id + "/" + action, token, { method: "POST" });
      setNotice(action === "order" ? "Commande confirmée. Les quantités attendues sont maintenant prises en compte dans le réapprovisionnement." : "Commande annulée.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "L'opération sur la commande a échoué.");
    } finally {
      setBusy(false);
    }
  }

  function openReceipt(order: PurchaseOrder) {
    const quantities: Record<number, string> = {};
    const unitPrices: Record<number, string> = {};
    for (const item of order.items) {
      quantities[item.id] = String(remaining(item));
      unitPrices[item.id] = String(item.unit_price);
    }
    setReceivingOrder(order);
    setReceiptQuantities(quantities);
    setReceiptPrices(unitPrices);
    setReceiptNotes("");
  }

  async function submitReceipt(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!receivingOrder) return;
    const items = receivingOrder.items
      .map((item) => ({
        purchase_order_item_id: item.id,
        quantity: Number(receiptQuantities[item.id] ?? 0),
        unit_price: Number(receiptPrices[item.id] ?? item.unit_price),
      }))
      .filter((item) => Number.isFinite(item.quantity) && item.quantity > 0);
    if (!items.length) {
      setError("Saisissez au moins une quantité reçue supérieure à zéro.");
      return;
    }
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const result = await apiRequest<{ duplicate: boolean }>(base + "/purchase-orders/" + receivingOrder.id + "/receipts", token, {
        method: "POST",
        body: JSON.stringify({
          idempotency_key: crypto.randomUUID(),
          notes: receiptNotes.trim() || null,
          items,
        }),
      });
      setReceivingOrder(null);
      setNotice(result.duplicate ? "Cette réception avait déjà été enregistrée." : "Réception enregistrée. Le stock, les reliquats et l'historique des prix ont été mis à jour.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "La réception n'a pas pu être enregistrée.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="seller-purchase-orders">
      <div className="seller-po-toolbar">
        <div>
          <span className="seller-po-eyebrow">APPROVISIONNEMENT FOURNISSEURS</span>
          <h2>Commandes fournisseurs</h2>
          <p>Préparez vos réassorts, suivez les livraisons et comparez les prix réellement facturés.</p>
        </div>
        <label className="seller-po-location">
          <Truck size={16} />
          <span>Livraison vers</span>
          <select value={marketId ?? ""} onChange={(event) => onMarketChange(event.target.value ? Number(event.target.value) : null)}>
            <option value="">Dépôt central</option>
            {markets.map((market) => <option key={market.id} value={market.id}>{market.name} · {market.city}</option>)}
          </select>
        </label>
      </div>

      {error && <div className="seller-po-message error" role="alert">{error}<button onClick={() => setError("")} aria-label="Fermer"><X size={14} /></button></div>}
      {notice && <div className="seller-po-message success" role="status">{notice}<button onClick={() => setNotice("")}>Fermer</button></div>}
      {loading && <div className="seller-loading"><span className="seller-spinner" /> Chargement des commandes fournisseurs…</div>}

      <div className="seller-po-tabs" role="tablist" aria-label="Gestion des commandes fournisseurs">
        <button className={tab === "suggestions" ? "active" : ""} onClick={() => setTab("suggestions")}><ShoppingCart size={15} /> Réapprovisionnement <span>{lowStockCount}</span></button>
        <button className={tab === "orders" ? "active" : ""} onClick={() => setTab("orders")}><ClipboardList size={15} /> Bons de commande <span>{orders.length}</span></button>
        <button className={tab === "prices" ? "active" : ""} onClick={() => setTab("prices")}><Clock3 size={15} /> Historique des prix</button>
        <button className="seller-po-refresh" onClick={() => void refresh()} disabled={busy}><RefreshCw size={14} /> Actualiser</button>
      </div>

      {!loading && tab === "suggestions" && <>
        <div className="seller-po-summary">
          <article><span>Produits sous le seuil</span><strong>{suggestions.length}</strong><small>dans {marketLabel(marketId)}</small></article>
          <article><span>Commandes en cours</span><strong>{orders.filter((order) => order.status === "ordered" || order.status === "partially_received").length}</strong><small>livraisons attendues</small></article>
          <article><span>Produits ajoutés</span><strong>{draftLines.length}</strong><small>dans le bon en préparation</small></article>
        </div>

        <section className="seller-panel">
          <div className="seller-panel-heading">
            <div><h2>Propositions automatiques</h2><p>Objectif de stock : deux fois le seuil d'alerte, moins les quantités déjà attendues.</p></div>
            <button className="seller-primary" onClick={() => setCreating((value) => !value)}><Plus size={15} /> {creating ? "Masquer le bon" : "Préparer une commande"}</button>
          </div>
          {suggestions.length ? <div className="seller-table-wrap"><table><thead><tr><th>PRODUIT</th><th>DISPONIBLE</th><th>SEUIL</th><th>EN ATTENTE</th><th>À COMMANDER</th><th>FOURNISSEUR HABITUEL</th><th /></tr></thead><tbody>
            {suggestions.map((item) => {
              const preferred = item.supplier_options.find((offer) => offer.is_preferred) ?? item.supplier_options[0];
              return <tr key={item.product_id}>
                <td><strong>{item.name}</strong><small>{item.sku || "Sans référence"} · {item.unit}</small></td>
                <td>{quantity(item.quantity)} {item.unit}</td>
                <td>{quantity(item.alert_threshold)} {item.unit}</td>
                <td>{quantity(item.incoming_quantity)} {item.unit}</td>
                <td><strong className={item.suggested_order_quantity > 0 ? "seller-po-reorder" : "seller-po-covered"}>{quantity(item.suggested_order_quantity)} {item.unit}</strong></td>
                <td>{preferred ? <><strong>{preferred.supplier_name}</strong><small>{preferred.unit_price === null ? "Prix à renseigner" : amount(preferred.unit_price)}{preferred.lead_time_days === null ? "" : " · "+preferred.lead_time_days+" j"}</small></> : item.last_supplier_name ? <><strong>{item.last_supplier_name}</strong><small>{item.last_purchase_price === null ? "Prix non disponible" : amount(item.last_purchase_price)}</small></> : <small>Aucun fournisseur associé</small>}</td>
                <td><button className="seller-po-add" onClick={() => addProduct(item.product_id)} disabled={item.suggested_order_quantity <= 0}>Ajouter <Plus size={13} /></button></td>
              </tr>;
            })}
          </tbody></table></div> : <div className="seller-po-empty"><ShoppingCart size={25} /><strong>Aucun réapprovisionnement à prévoir</strong><p>Les quantités sont au-dessus des seuils ou déjà couvertes par des commandes fournisseurs en cours.</p></div>}
        </section>

        {creating && <form className="seller-panel seller-po-builder" onSubmit={(event) => void createOrder(event)}>
          <div className="seller-panel-heading"><div><h2>Nouveau bon de commande</h2><p>Un brouillon sera créé. Vous pourrez le marquer comme commandé après l'avoir transmis.</p></div><button type="button" className="seller-icon-button" onClick={() => setCreating(false)} aria-label="Fermer"><X size={16} /></button></div>
          <div className="seller-po-form-grid">
            <label>Fournisseur<select required value={supplierId} onChange={(event) => changeSupplier(event.target.value)}><option value="">Choisir un fournisseur</option>{suppliers.map((supplier) => <option key={supplier.id} value={supplier.id}>{supplier.name}</option>)}</select></label>
            <label>Livraison prévue<input type="date" value={expectedDelivery} onChange={(event) => setExpectedDelivery(event.target.value)} /></label>
            <label className="wide">Ajouter un produit<select value={manualProductId} onChange={(event) => { setManualProductId(event.target.value); if (event.target.value) addProduct(Number(event.target.value)); }}><option value="">Choisir dans le catalogue</option>{products.filter((product) => !draftLines.some((line) => line.product_id === product.product_id)).map((product) => <option key={product.product_id} value={product.product_id}>{product.name} · {quantity(product.quantity)} {product.unit}</option>)}</select></label>
            <label className="wide">Notes<input value={orderNotes} onChange={(event) => setOrderNotes(event.target.value)} maxLength={4000} placeholder="Conditions de livraison, référence fournisseur…" /></label>
          </div>
          {draftLines.length ? <div className="seller-table-wrap"><table><thead><tr><th>PRODUIT</th><th>QUANTITÉ</th><th>PRIX D'ACHAT UNITAIRE</th><th>TOTAL</th><th /></tr></thead><tbody>
            {draftLines.map((line) => <tr key={line.product_id}>
              <td><strong>{line.name}</strong><small>{line.unit}</small></td>
              <td><input className="seller-po-number" type="number" min="0.001" step="0.001" value={line.quantity} onChange={(event) => updateLine(line.product_id, "quantity", event.target.value)} /></td>
              <td><input className="seller-po-number" type="number" min="0" step="0.0001" value={line.unit_price} onChange={(event) => updateLine(line.product_id, "unit_price", event.target.value)} /> €</td>
              <td className="seller-amount">{amount(Number(line.quantity) * Number(line.unit_price))}</td>
              <td><button type="button" className="seller-po-remove" onClick={() => setDraftLines((current) => current.filter((entry) => entry.product_id !== line.product_id))} aria-label={"Retirer "+line.name}><X size={14} /></button></td>
            </tr>)}
          </tbody></table></div> : <p className="seller-po-help">Ajoutez des produits depuis les propositions ou le catalogue ci-dessus.</p>}
          <div className="seller-po-total"><span>Total estimé HT</span><strong>{amount(estimatedTotal)}</strong></div>
          <div className="seller-po-actions"><button type="button" className="seller-secondary" onClick={() => { setDraftLines([]); setCreating(false); }}>Annuler</button><button type="submit" className="seller-primary" disabled={busy || !supplierId || draftLines.length === 0}>{busy ? "Création…" : "Créer le brouillon"}</button></div>
          {!suppliers.length && <p className="seller-po-help">Aucun fournisseur actif. Créez d'abord vos fournisseurs dans Stocks → Fournisseurs.</p>}
        </form>}

        <section className="seller-panel seller-po-builder">
          <div className="seller-panel-heading"><div><h2>Référencer un produit chez un fournisseur</h2><p>Enregistrez les références, tarifs, quantités minimales et délais habituels pour améliorer les prochaines suggestions.</p></div></div>
          <form className="seller-po-form-grid" onSubmit={(event) => void saveSupplierMapping(event)}>
            <label>Fournisseur<select required value={supplierMapping.supplier_id} onChange={(event) => setSupplierMapping((current) => ({ ...current, supplier_id: event.target.value }))}><option value="">Choisir un fournisseur</option>{suppliers.map((supplier) => <option key={supplier.id} value={supplier.id}>{supplier.name}</option>)}</select></label>
            <label>Produit<select required value={supplierMapping.product_id} onChange={(event) => setSupplierMapping((current) => ({ ...current, product_id: event.target.value }))}><option value="">Choisir un produit</option>{products.map((product) => <option key={product.product_id} value={product.product_id}>{product.name} · {product.unit}</option>)}</select></label>
            <label>Référence chez le fournisseur<input value={supplierMapping.supplier_sku} onChange={(event) => setSupplierMapping((current) => ({ ...current, supplier_sku: event.target.value }))} maxLength={100} placeholder="Référence fournisseur" /></label>
            <label>Prix d'achat unitaire (€)<input type="number" min="0" step="0.0001" value={supplierMapping.unit_price} onChange={(event) => setSupplierMapping((current) => ({ ...current, unit_price: event.target.value }))} placeholder="Prix négocié" /></label>
            <label>Quantité minimale de commande<input type="number" min="0.001" step="0.001" required value={supplierMapping.minimum_order_quantity} onChange={(event) => setSupplierMapping((current) => ({ ...current, minimum_order_quantity: event.target.value }))} /></label>
            <label>Délai d'approvisionnement (jours)<input type="number" min="0" step="1" value={supplierMapping.lead_time_days} onChange={(event) => setSupplierMapping((current) => ({ ...current, lead_time_days: event.target.value }))} placeholder="Facultatif" /></label>
            <label className="seller-po-preferred"><input type="checkbox" checked={supplierMapping.is_preferred} onChange={(event) => setSupplierMapping((current) => ({ ...current, is_preferred: event.target.checked }))} /> Fournisseur préféré pour ce produit</label>
            <div className="seller-po-mapping-actions"><button type="submit" className="seller-primary" disabled={busy || !suppliers.length || !products.length}>{busy ? "Enregistrement…" : "Enregistrer la fiche fournisseur"}</button></div>
          </form>
        </section>
      </>}

      {!loading && tab === "orders" && <section className="seller-panel">
        <div className="seller-panel-heading"><div><h2>Bons de commande</h2><p>{orders.length} commande(s) récentes · livraison vers {marketLabel(marketId)}</p></div><button className="seller-primary" onClick={() => { setCreating(true); setTab("suggestions"); }}><Plus size={15} /> Nouveau bon</button></div>
        {orders.length ? <div className="seller-po-order-list">{orders.map((order) => {
          const canReceive = order.status === "ordered" || order.status === "partially_received";
          const canCancel = (order.status === "draft" || order.status === "ordered") && order.items.every((item) => Number(item.received_quantity) === 0);
          const receivedLines = order.items.reduce((sum, item) => sum + Number(item.received_quantity), 0);
          const orderedLines = order.items.reduce((sum, item) => sum + Number(item.ordered_quantity), 0);
          return <article key={order.id}>
            <div className="seller-po-order-head">
              <div><strong>{order.reference}</strong><span>{order.supplier?.name || "Fournisseur"} · {order.market?.name || "Dépôt central"}</span><small>{order.ordered_at ? "Commandée le "+order.ordered_at : "Brouillon"}{order.expected_delivery_at ? " · prévue le "+order.expected_delivery_at : ""}</small></div>
              <div className="seller-po-order-meta"><em className={"seller-po-status "+order.status}>{statusLabel(order.status)}</em><strong>{amount(order.subtotal)}</strong></div>
            </div>
            <div className="seller-po-progress"><span style={{ width: (orderedLines > 0 ? Math.min(100, receivedLines / orderedLines * 100) : 0) + "%" }} /></div>
            <div className="seller-po-order-lines">{order.items.map((item) => <div key={item.id}><span>{item.product?.name ?? item.product_name}</span><strong>{quantity(item.received_quantity)} / {quantity(item.ordered_quantity)} {item.unit}</strong><small>{amount(item.unit_price)} / {item.unit}</small></div>)}</div>
            <div className="seller-po-order-foot">
              <small>{order.receipts_count ?? 0} réception(s) · {order.items.length} ligne(s)</small>
              <div>
                {order.status === "draft" && <button className="seller-secondary" onClick={() => void runOrderAction(order, "order")} disabled={busy}>Marquer commandée</button>}
                {canReceive && <button className="seller-primary" onClick={() => openReceipt(order)} disabled={busy}><ArrowDownToLine size={14} /> Réceptionner</button>}
                {canCancel && <button className="seller-po-cancel" onClick={() => void runOrderAction(order, "cancel")} disabled={busy}>Annuler</button>}
              </div>
            </div>
          </article>;
        })}</div> : <div className="seller-po-empty"><ClipboardList size={25} /><strong>Aucun bon de commande</strong><p>Créez un bon à partir des propositions de réapprovisionnement.</p><button className="seller-primary" onClick={() => { setCreating(true); setTab("suggestions"); }}>Préparer une commande</button></div>}
      </section>}

      {!loading && tab === "prices" && <section className="seller-panel">
        <div className="seller-panel-heading"><div><h2>Historique des prix d'achat</h2><p>Prix unitaires réellement saisis à chaque réception partielle ou complète.</p></div></div>
        {prices.length ? <div className="seller-table-wrap"><table><thead><tr><th>DATE DE RÉCEPTION</th><th>PRODUIT</th><th>FOURNISSEUR</th><th>BON DE COMMANDE</th><th>QUANTITÉ</th><th>PRIX UNITAIRE</th></tr></thead><tbody>{prices.map((entry) => <tr key={entry.id}><td>{dateTime(entry.received_at)}</td><td><strong>{entry.product_name}</strong><small>{entry.unit}</small></td><td>{entry.supplier_name}</td><td className="seller-code">{entry.purchase_order_reference}</td><td>{quantity(entry.quantity)} {entry.unit}</td><td className="seller-amount">{amount(entry.unit_price)}</td></tr>)}</tbody></table></div> : <div className="seller-po-empty"><Clock3 size={25} /><strong>Aucun prix d'achat enregistré</strong><p>Les prix apparaîtront ici après la première réception fournisseur.</p></div>}
      </section>}

      {receivingOrder && <div className="seller-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) setReceivingOrder(null); }}>
        <form className="seller-modal seller-po-receipt-modal" onSubmit={(event) => void submitReceipt(event)}>
          <div className="seller-modal-heading"><div><span>RÉCEPTION FOURNISSEUR</span><h2>{receivingOrder.reference}</h2></div><button type="button" onClick={() => setReceivingOrder(null)} aria-label="Fermer"><X size={16} /></button></div>
          <p className="seller-po-help">Saisissez uniquement les quantités livrées aujourd'hui. Le reliquat restera ouvert pour une prochaine réception.</p>
          <div className="seller-table-wrap"><table><thead><tr><th>PRODUIT / RESTANT</th><th>REÇU MAINTENANT</th><th>PRIX RÉEL / UNITÉ</th></tr></thead><tbody>
            {receivingOrder.items.filter((item) => remaining(item) > 0).map((item) => <tr key={item.id}>
              <td><strong>{item.product?.name ?? item.product_name}</strong><small>Reste {quantity(remaining(item))} {item.unit}</small></td>
              <td><input className="seller-po-number" type="number" min="0" max={remaining(item)} step="0.001" value={receiptQuantities[item.id] ?? ""} onChange={(event) => setReceiptQuantities((current) => ({ ...current, [item.id]: event.target.value }))} /></td>
              <td><input className="seller-po-number" type="number" min="0" step="0.0001" value={receiptPrices[item.id] ?? String(item.unit_price)} onChange={(event) => setReceiptPrices((current) => ({ ...current, [item.id]: event.target.value }))} /> €</td>
            </tr>)}
          </tbody></table></div>
          <label className="seller-po-receipt-notes">Notes de réception<input value={receiptNotes} onChange={(event) => setReceiptNotes(event.target.value)} maxLength={2000} placeholder="Écart de livraison, référence du BL…" /></label>
          <div className="seller-modal-actions"><button type="button" className="seller-secondary" disabled={busy} onClick={() => setReceivingOrder(null)}>Annuler</button><button type="submit" className="seller-primary" disabled={busy}>{busy ? "Enregistrement…" : "Valider la réception"}</button></div>
        </form>
      </div>}
    </section>
  );
}
