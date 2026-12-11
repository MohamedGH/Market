import { useCallback, useEffect, useMemo, useState, type FormEvent } from "react";
import { Archive, ArrowDownToLine, ArrowLeftRight, ClipboardCheck, Download, History, Package, Plus, RefreshCw, Save, Search, Truck, Warehouse } from "lucide-react";
import { apiRequest } from "../lib/api";
import "./stock-management.css";

type Props = {
  token: string;
  vendorId: number;
  marketId: number | null;
  onMarketChange: (marketId: number | null) => void;
};

type MarketOption = { id: number; name: string; city: string };
type StockRow = {
  product_id: number; name: string; sku: string | null; unit: string;
  quantity: number; alert_threshold: number; is_low: boolean; market_id: number | null;
};
type Supplier = {
  id: number; name: string; contact_name: string | null; email: string | null;
  phone: string | null; address: string | null; notes: string | null;
  is_active: boolean; stock_movements_count?: number;
};
type Movement = {
  id: number; product_id: number; movement_type: string; quantity: number;
  reason: string | null; occurred_at: string; transfer_reference?: string | null;
  product?: { name: string; unit: string };
  supplier?: { id: number; name: string } | null;
  market?: { id: number; name: string } | null;
};
type InventoryItem = {
  id: number; product_id: number; expected_quantity: number; counted_quantity: number | null;
  difference: number; product: { id: number; name: string; sku: string | null; unit: string };
};
type Inventory = {
  id: number; reference: string; status: "draft" | "posted"; notes: string | null;
  started_at: string; posted_at: string | null; market_id: number | null;
  market?: { id: number; name: string } | null; items_count?: number; items?: InventoryItem[];
};

type Tab = "overview" | "movements" | "inventories" | "suppliers";
const number = (value: number | string) => new Intl.NumberFormat("fr-FR", { maximumFractionDigits: 3 }).format(Number(value) || 0);
const dateTime = (value: string) => new Intl.DateTimeFormat("fr-FR", { dateStyle: "short", timeStyle: "short" }).format(new Date(value));

export default function StockManagement({ token, vendorId, marketId, onMarketChange }: Props) {
  const base = "/vendor/" + vendorId;
  const scopeQuery = marketId === null ? "" : "?market_id=" + marketId;
  const [tab, setTab] = useState<Tab>("overview");
  const [markets, setMarkets] = useState<MarketOption[]>([]);
  const [stock, setStock] = useState<StockRow[]>([]);
  const [movements, setMovements] = useState<Movement[]>([]);
  const [suppliers, setSuppliers] = useState<Supplier[]>([]);
  const [inventories, setInventories] = useState<Inventory[]>([]);
  const [selectedInventory, setSelectedInventory] = useState<Inventory | null>(null);
  const [countValues, setCountValues] = useState<Record<number, string>>({});
  const [thresholdValues, setThresholdValues] = useState<Record<number, string>>({});
  const [supplierEditingId, setSupplierEditingId] = useState<number | null>(null);
  const [supplierForm, setSupplierForm] = useState({ name: "", contact_name: "", email: "", phone: "", address: "", notes: "" });
  const [movementOpen, setMovementOpen] = useState(false);
  const [transferOpen, setTransferOpen] = useState(false);
  const [movementType, setMovementType] = useState<"receipt" | "issue" | "adjustment">("receipt");
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [stockSearch, setStockSearch] = useState("");

  const refresh = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [marketResult, stockResult, movementResult, supplierResult, inventoryResult] = await Promise.all([
        apiRequest<{ data: MarketOption[] }>(base + "/markets", token),
        apiRequest<{ data: StockRow[] }>(base + "/stock" + scopeQuery, token),
        apiRequest<{ data: Movement[] }>(base + "/stock/movements" + scopeQuery, token),
        apiRequest<{ data: Supplier[] }>(base + "/suppliers", token),
        apiRequest<{ data: Inventory[] }>(base + "/stock/inventories" + scopeQuery, token),
      ]);
      setMarkets(marketResult.data);
      setStock(stockResult.data);
      setMovements(movementResult.data);
      setSuppliers(supplierResult.data);
      setInventories(inventoryResult.data);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Le chargement des stocks a échoué.");
    } finally {
      setLoading(false);
    }
  }, [base, scopeQuery, token]);

  useEffect(() => { void refresh(); }, [refresh]);
  useEffect(() => { setSelectedInventory(null); setCountValues({}); setThresholdValues({}); }, [marketId]);

  const lowStock = useMemo(() => stock.filter((item) => item.is_low), [stock]);
  const visibleStock = useMemo(() => {
    const query = stockSearch.trim().toLocaleLowerCase("fr-FR");
    if (!query) return stock;
    return stock.filter((item) => item.name.toLocaleLowerCase("fr-FR").includes(query) || (item.sku ?? "").toLocaleLowerCase("fr-FR").includes(query));
  }, [stock, stockSearch]);

  function exportStockCsv() {
    const escapeCell = (value: string | number) => '"' + String(value).replace(/"/g, '""') + '"';
    const rows = [
      ["Produit", "Référence", "Emplacement", "Quantité", "Unité", "Seuil d'alerte", "État"],
      ...visibleStock.map((item) => [item.name, item.sku ?? "", marketLabel(marketId), number(item.quantity), item.unit, number(item.alert_threshold), item.is_low ? "À réapprovisionner" : "Disponible"]),
    ];
    const csv = "\uFEFF" + rows.map((row) => row.map(escapeCell).join(";")).join("\r\n");
    const url = URL.createObjectURL(new Blob([csv], { type: "text/csv;charset=utf-8" }));
    const link = document.createElement("a");
    link.href = url;
    link.download = "market-stock-" + (marketId ?? "depot") + "-" + new Date().toISOString().slice(0, 10) + ".csv";
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
  }
  function marketLabel(id: number | null): string {
    return id === null ? "Dépôt central vendeur" : markets.find((market) => market.id === id)?.name ?? "Marché";
  }

  async function submitMovement(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const productId = Number(form.get("product_id"));
    const quantity = Number(form.get("quantity"));
    const supplierId = String(form.get("supplier_id") ?? "");
    const reason = String(form.get("reason") ?? "").trim();
    if (!Number.isFinite(quantity) || quantity === 0 || (movementType !== "adjustment" && quantity <= 0)) {
      setError("Saisissez une quantité valide. Les entrées et sorties doivent être positives ; un ajustement peut être signé.");
      return;
    }
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await apiRequest(base + "/stock/movements", token, {
        method: "POST",
        body: JSON.stringify({
          product_id: productId,
          movement_type: movementType,
          quantity,
          market_id: marketId,
          supplier_id: supplierId ? Number(supplierId) : null,
          reason: reason || null,
          idempotency_key: crypto.randomUUID(),
        }),
      });
      setMovementOpen(false);
      setNotice(movementType === "receipt" ? "Entrée de stock enregistrée." : movementType === "issue" ? "Sortie de stock enregistrée." : "Ajustement enregistré.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Le mouvement n'a pas pu être enregistré.");
    } finally {
      setBusy(false);
    }
  }

  async function submitTransfer(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const source = String(form.get("source_market_id") ?? "");
    const destination = String(form.get("destination_market_id") ?? "");
    const quantity = Number(form.get("quantity"));
    if (source === destination || !Number.isFinite(quantity) || quantity <= 0) {
      setError("Choisissez deux emplacements différents et une quantité positive.");
      return;
    }
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await apiRequest(base + "/stock/transfers", token, {
        method: "POST",
        body: JSON.stringify({
          product_id: Number(form.get("product_id")),
          quantity,
          source_market_id: source ? Number(source) : null,
          destination_market_id: destination ? Number(destination) : null,
          reason: String(form.get("reason") ?? "").trim() || null,
          idempotency_key: crypto.randomUUID(),
        }),
      });
      setTransferOpen(false);
      setNotice("Transfert enregistré : les deux emplacements ont été mis à jour.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Le transfert n'a pas pu être enregistré.");
    } finally {
      setBusy(false);
    }
  }

  async function saveThreshold(productId: number) {
    const value = Number(thresholdValues[productId]);
    if (!Number.isFinite(value) || value < 0) {
      setError("Le seuil d'alerte doit être positif ou nul.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      await apiRequest(base + "/stock/" + productId + "/threshold", token, {
        method: "PATCH",
        body: JSON.stringify({ market_id: marketId, alert_threshold: value }),
      });
      setNotice("Seuil d'alerte mis à jour.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Le seuil n'a pas pu être modifié.");
    } finally {
      setBusy(false);
    }
  }

  async function createInventory() {
    setBusy(true);
    setError("");
    try {
      const result = await apiRequest<{ data: Inventory }>(base + "/stock/inventories", token, {
        method: "POST",
        body: JSON.stringify({ market_id: marketId, notes: "Inventaire " + marketLabel(marketId) }),
      });
      setSelectedInventory(result.data);
      setCountValues({});
      setTab("inventories");
      setNotice("Inventaire créé. Saisissez le comptage physique de chaque produit.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "L'inventaire n'a pas pu être créé.");
    } finally {
      setBusy(false);
    }
  }

  async function openInventory(inventory: Inventory) {
    setBusy(true);
    setError("");
    try {
      const result = await apiRequest<{ data: Inventory }>(base + "/stock/inventories/" + inventory.id, token);
      setSelectedInventory(result.data);
      setCountValues(Object.fromEntries((result.data.items ?? []).map((item) => [
        item.product_id,
        item.counted_quantity === null ? "" : String(item.counted_quantity),
      ])));
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "L'inventaire n'a pas pu être chargé.");
    } finally {
      setBusy(false);
    }
  }

  async function saveCounts() {
    if (!selectedInventory) return;
    const items = Object.entries(countValues)
      .filter(([, value]) => value.trim() !== "")
      .map(([productId, value]) => ({ product_id: Number(productId), counted_quantity: Number(value) }));
    if (items.some((item) => !Number.isFinite(item.counted_quantity) || item.counted_quantity < 0)) {
      setError("Chaque quantité comptée doit être supérieure ou égale à zéro.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      const result = await apiRequest<{ data: Inventory }>(base + "/stock/inventories/" + selectedInventory.id + "/counts", token, {
        method: "PATCH",
        body: JSON.stringify({ items }),
      });
      setSelectedInventory(result.data);
      setNotice("Comptage enregistré. Vous pouvez compléter les lignes restantes.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Le comptage n'a pas pu être enregistré.");
    } finally {
      setBusy(false);
    }
  }

  async function finalizeInventory() {
    if (!selectedInventory) return;
    setBusy(true);
    setError("");
    try {
      const result = await apiRequest<{ data: Inventory; already_posted: boolean }>(
        base + "/stock/inventories/" + selectedInventory.id + "/finalize",
        token,
        { method: "POST" },
      );
      setSelectedInventory(result.data);
      setNotice(result.already_posted ? "Cet inventaire était déjà clôturé." : "Inventaire clôturé. Les écarts ont été appliqués au stock et historisés.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "L'inventaire ne peut pas être clôturé.");
    } finally {
      setBusy(false);
    }
  }

  async function submitSupplier(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    setError("");
    try {
      const path = supplierEditingId ? base + "/suppliers/" + supplierEditingId : base + "/suppliers";
      await apiRequest(path, token, {
        method: supplierEditingId ? "PATCH" : "POST",
        body: JSON.stringify(supplierForm),
      });
      setSupplierForm({ name: "", contact_name: "", email: "", phone: "", address: "", notes: "" });
      setSupplierEditingId(null);
      setNotice(supplierEditingId ? "Fournisseur mis à jour." : "Fournisseur ajouté.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Le fournisseur n'a pas pu être enregistré.");
    } finally {
      setBusy(false);
    }
  }

  function editSupplier(supplier: Supplier) {
    setSupplierEditingId(supplier.id);
    setSupplierForm({
      name: supplier.name,
      contact_name: supplier.contact_name ?? "",
      email: supplier.email ?? "",
      phone: supplier.phone ?? "",
      address: supplier.address ?? "",
      notes: supplier.notes ?? "",
    });
  }

  async function archiveSupplier(supplier: Supplier) {
    setBusy(true);
    setError("");
    try {
      await apiRequest(base + "/suppliers/" + supplier.id, token, { method: "DELETE" });
      setNotice("Fournisseur archivé. Son historique est conservé.");
      await refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Le fournisseur n'a pas pu être archivé.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="seller-stock-manager">
      <div className="seller-stock-toolbar">
        <div>
          <span className="seller-stock-eyebrow">INVENTAIRE ET APPROVISIONNEMENT</span>
          <h2>Gestion des stocks</h2>
          <p>Suivez les quantités, les mouvements, les inventaires et les fournisseurs par emplacement.</p>
        </div>
        <label className="seller-stock-location">
          <Warehouse size={16} />
          <span>Emplacement</span>
          <select value={marketId ?? ""} onChange={(event) => onMarketChange(event.target.value ? Number(event.target.value) : null)}>
            <option value="">Dépôt central vendeur</option>
            {markets.map((market) => <option key={market.id} value={market.id}>{market.name} · {market.city}</option>)}
          </select>
        </label>
      </div>

      {error && <div className="seller-stock-message error">{error}</div>}
      {notice && <div className="seller-stock-message success"><span>{notice}</span><button onClick={() => setNotice("")}>Fermer</button></div>}
      {loading && <div className="seller-loading"><span className="seller-spinner" /> Chargement du stock…</div>}

      <div className="seller-stock-tabs" role="tablist" aria-label="Sections de gestion du stock" onKeyDown={(event) => {
        const tabs: Tab[] = ["overview", "movements", "inventories", "suppliers"];
        const current = tabs.indexOf(tab);
        const next = event.key === "ArrowRight" ? (current + 1) % tabs.length : event.key === "ArrowLeft" ? (current - 1 + tabs.length) % tabs.length : current;
        if (next !== current) {
          event.preventDefault();
          setTab(tabs[next]);
          requestAnimationFrame(() => document.getElementById("stock-tab-" + tabs[next])?.focus());
        }
      }}>
        <button id="stock-tab-overview" type="button" role="tab" aria-selected={tab === "overview"} aria-controls="stock-tab-panel" tabIndex={tab === "overview" ? 0 : -1} className={tab === "overview" ? "active" : ""} onClick={() => setTab("overview")}><Package size={15} /> Stock et alertes</button>
        <button id="stock-tab-movements" type="button" role="tab" aria-selected={tab === "movements"} aria-controls="stock-tab-panel" tabIndex={tab === "movements" ? 0 : -1} className={tab === "movements" ? "active" : ""} onClick={() => setTab("movements")}><History size={15} /> Historique</button>
        <button id="stock-tab-inventories" type="button" role="tab" aria-selected={tab === "inventories"} aria-controls="stock-tab-panel" tabIndex={tab === "inventories" ? 0 : -1} className={tab === "inventories" ? "active" : ""} onClick={() => setTab("inventories")}><ClipboardCheck size={15} /> Inventaires</button>
        <button id="stock-tab-suppliers" type="button" role="tab" aria-selected={tab === "suppliers"} aria-controls="stock-tab-panel" tabIndex={tab === "suppliers" ? 0 : -1} className={tab === "suppliers" ? "active" : ""} onClick={() => setTab("suppliers")}><Truck size={15} /> Fournisseurs</button>
      </div>
      <div id="stock-tab-panel" role="tabpanel" aria-labelledby={"stock-tab-" + tab} tabIndex={0}>

      {!loading && tab === "overview" && <>
        <div className="seller-stock-metrics">
          <article><span>Produits suivis</span><strong>{stock.length}</strong><small>dans cet emplacement</small></article>
          <article><span>Alertes de seuil</span><strong className={lowStock.length ? "warning" : ""}>{lowStock.length}</strong><small>références à réapprovisionner</small></article>
          <article><span>Fournisseurs actifs</span><strong>{suppliers.length}</strong><small>disponibles pour les entrées</small></article>
          <article><span>Mouvements récents</span><strong>{movements.length}</strong><small>jusqu'aux 250 dernières opérations</small></article>
        </div>
        <div className="seller-stock-actions">
          <button className="seller-primary" onClick={() => { setMovementType("receipt"); setMovementOpen(true); }}><ArrowDownToLine size={15} /> Entrée / sortie</button>
          <button className="seller-secondary" onClick={() => setTransferOpen(true)}><ArrowLeftRight size={15} /> Transférer du stock</button>
          <button className="seller-secondary" onClick={() => void createInventory()} disabled={busy}><ClipboardCheck size={15} /> Nouvel inventaire</button>
          <button className="seller-secondary" onClick={() => void refresh()} disabled={busy}><RefreshCw size={15} /> Actualiser</button>
        </div>
        {lowStock.length > 0 && <section className="seller-stock-alerts"><h3>Alertes de réapprovisionnement</h3><div className="seller-stock-alert-grid">{lowStock.map((item) => <article key={item.product_id}><div><strong>{item.name}</strong><small>{number(item.quantity)} {item.unit} disponibles · seuil {number(item.alert_threshold)} {item.unit}</small></div><span>Stock faible</span></article>)}</div></section>}
        <section className="seller-panel">
          <div className="seller-panel-heading"><div><h2>Niveaux de stock · {marketLabel(marketId)}</h2><p>Le seuil est configurable indépendamment pour chaque emplacement.</p></div><button className="seller-secondary" onClick={exportStockCsv} disabled={!visibleStock.length}><Download size={14} /> Exporter CSV</button></div>
          <div className="seller-stock-search"><Search size={16} /><input type="search" aria-label="Rechercher un produit" placeholder="Rechercher par nom ou référence…" value={stockSearch} onChange={(event) => setStockSearch(event.target.value)} /><span>{visibleStock.length} / {stock.length}</span></div>
          {stock.length ? visibleStock.length ? <>
            <div className="seller-table-wrap seller-desktop-table"><table><thead><tr><th>PRODUIT</th><th>DISPONIBLE</th><th>SEUIL D'ALERTE</th><th>ÉTAT</th><th>ACTION</th></tr></thead><tbody>
              {visibleStock.map((item) => <tr key={item.product_id}>
                <td><strong>{item.name}</strong><small>{item.sku || "Sans référence"}</small></td>
                <td className="seller-amount">{number(item.quantity)} {item.unit}</td>
                <td><label className="seller-stock-threshold-field"><input aria-label={"Seuil d'alerte pour " + item.name} className="seller-stock-threshold" type="number" min="0" step="0.001" value={thresholdValues[item.product_id] ?? String(item.alert_threshold)} onChange={(event) => setThresholdValues((current) => ({ ...current, [item.product_id]: event.target.value }))} /><span>{item.unit}</span></label></td>
                <td><span className={item.is_low ? "seller-stock-badge low" : "seller-stock-badge"}>{item.is_low ? "À réapprovisionner" : "Disponible"}</span></td>
                <td><button className="seller-stock-save" onClick={() => void saveThreshold(item.product_id)} disabled={busy || (thresholdValues[item.product_id] ?? String(item.alert_threshold)) === String(item.alert_threshold)}><Save size={14} /> Enregistrer</button></td>
              </tr>)}
            </tbody></table></div>
            <div className="seller-mobile-cards seller-stock-mobile-list">{visibleStock.map((item) => {
              const threshold = thresholdValues[item.product_id] ?? String(item.alert_threshold);
              const changed = threshold !== String(item.alert_threshold);
              return <article className="seller-mobile-card seller-stock-mobile-card" key={item.product_id}>
                <div className="seller-mobile-card-heading"><div><strong>{item.name}</strong><small>{item.sku || "Sans référence"}</small></div><span className={item.is_low ? "seller-stock-badge low" : "seller-stock-badge"}>{item.is_low ? "À réapprovisionner" : "Disponible"}</span></div>
                <dl className="seller-mobile-card-grid">
                  <div><dt>Quantité disponible</dt><dd className="seller-amount">{number(item.quantity)} {item.unit}</dd></div>
                  <div><dt>Seuil d'alerte</dt><dd><label className="seller-stock-threshold-field"><input aria-label={"Seuil d'alerte pour " + item.name + " (mobile)"} className="seller-stock-threshold" type="number" min="0" step="0.001" value={threshold} onChange={(event) => setThresholdValues((current) => ({ ...current, [item.product_id]: event.target.value }))} /><span>{item.unit}</span></label></dd></div>
                </dl>
                <button className="seller-stock-save seller-stock-mobile-save" onClick={() => void saveThreshold(item.product_id)} disabled={busy || !changed}><Save size={14} /> {busy ? "Enregistrement…" : changed ? "Enregistrer le seuil" : "Seuil enregistré"}</button>
              </article>;
            })}</div>
          </> : <div className="seller-stock-empty">Aucun produit ne correspond à cette recherche.</div> : <div className="seller-stock-empty">Aucun produit actif dans votre catalogue.</div>}
        </section>
      </>}

      {!loading && tab === "movements" && <section className="seller-panel">
        <div className="seller-panel-heading"><div><h2>Historique des mouvements</h2><p>Entrées, sorties, ventes, pertes, inventaires et transferts pour {marketLabel(marketId)}.</p></div><button className="seller-secondary" onClick={() => setMovementOpen(true)}><Plus size={14} /> Nouveau mouvement</button></div>
        {movements.length ? <>
          <div className="seller-table-wrap seller-desktop-table"><table><thead><tr><th>DATE</th><th>PRODUIT</th><th>TYPE</th><th>QUANTITÉ</th><th>FOURNISSEUR</th><th>MOTIF / RÉFÉRENCE</th></tr></thead><tbody>
            {movements.map((movement) => <tr key={movement.id}>
              <td>{dateTime(movement.occurred_at)}</td>
              <td><strong>{movement.product?.name ?? "Produit"}</strong></td>
              <td>{({ receipt: "Entrée", issue: "Sortie", adjustment: "Ajustement", sale: "Vente", loss: "Perte", inventory: "Inventaire", transfer_in: "Transfert entrant", transfer_out: "Transfert sortant" } as Record<string, string>)[movement.movement_type] ?? movement.movement_type}</td>
              <td className={Number(movement.quantity) < 0 ? "seller-negative" : "seller-amount"}>{Number(movement.quantity) > 0 ? "+" : ""}{number(movement.quantity)} {movement.product?.unit ?? ""}</td>
              <td>{movement.supplier?.name ?? "—"}</td>
              <td>{movement.reason ?? movement.transfer_reference ?? "—"}</td>
            </tr>)}
          </tbody></table></div>
          <div className="seller-mobile-cards seller-stock-mobile-list">{movements.map((movement) => {
            const type = ({ receipt: "Entrée", issue: "Sortie", adjustment: "Ajustement", sale: "Vente", loss: "Perte", inventory: "Inventaire", transfer_in: "Transfert entrant", transfer_out: "Transfert sortant" } as Record<string, string>)[movement.movement_type] ?? movement.movement_type;
            return <article className="seller-mobile-card seller-stock-mobile-card" key={movement.id}>
              <div className="seller-mobile-card-heading"><div><strong>{movement.product?.name ?? "Produit"}</strong><small>{dateTime(movement.occurred_at)}</small></div><span className="seller-mobile-card-tag">{type}</span></div>
              <dl className="seller-mobile-card-grid">
                <div><dt>Quantité</dt><dd className={Number(movement.quantity) < 0 ? "seller-negative" : "seller-amount"}>{Number(movement.quantity) > 0 ? "+" : ""}{number(movement.quantity)} {movement.product?.unit ?? ""}</dd></div>
                <div><dt>Fournisseur</dt><dd>{movement.supplier?.name ?? "—"}</dd></div>
              </dl>
              <p className="seller-mobile-card-description">{movement.reason ?? movement.transfer_reference ?? "Aucun motif renseigné"}</p>
            </article>;
          })}</div>
        </> : <div className="seller-stock-empty">Aucun mouvement enregistré pour cet emplacement.</div>}
      </section>}

      {!loading && tab === "inventories" && <div className="seller-stock-inventory-layout">
        <section className="seller-panel">
          <div className="seller-panel-heading"><div><h2>Inventaires</h2><p>Comptages physiques et régularisation des écarts.</p></div><button className="seller-primary" onClick={() => void createInventory()} disabled={busy}><Plus size={14} /> Créer</button></div>
          {inventories.length ? <div className="seller-stock-inventory-list">{inventories.map((inventory) => <button key={inventory.id} className={selectedInventory?.id === inventory.id ? "selected" : ""} onClick={() => void openInventory(inventory)}><span><strong>{inventory.reference}</strong><small>{dateTime(inventory.started_at)} · {inventory.items_count ?? inventory.items?.length ?? 0} ligne(s)</small></span><em className={inventory.status === "posted" ? "posted" : "draft"}>{inventory.status === "posted" ? "Clôturé" : "Brouillon"}</em></button>)}</div> : <div className="seller-stock-empty">Aucun inventaire pour cet emplacement.</div>}
        </section>
        <section className="seller-panel">
          <div className="seller-panel-heading"><div><h2>{selectedInventory?.reference ?? "Détail de l'inventaire"}</h2><p>{selectedInventory ? selectedInventory.status === "posted" ? "Inventaire clôturé · écarts conservés dans l'historique." : "Saisissez les quantités réellement comptées." : "Sélectionnez un inventaire ou créez-en un."}</p></div></div>
          {selectedInventory?.items?.length ? <>
            <div className="seller-table-wrap seller-desktop-table"><table><thead><tr><th>PRODUIT</th><th>THÉORIQUE AU DÉPART</th><th>COMPTÉ PHYSIQUEMENT</th><th>ÉCART</th></tr></thead><tbody>
              {selectedInventory.items.map((item) => <tr key={item.product_id}>
                <td><strong>{item.product.name}</strong><small>{item.product.sku ?? item.product.unit}</small></td>
                <td>{number(item.expected_quantity)} {item.product.unit}</td>
                <td>{selectedInventory.status === "draft" ? <input aria-label={"Quantité comptée pour " + item.product.name} className="seller-stock-count" type="number" min="0" step="0.001" placeholder="Saisir le comptage" value={countValues[item.product_id] ?? ""} onChange={(event) => setCountValues((current) => ({ ...current, [item.product_id]: event.target.value }))} /> : number(item.counted_quantity ?? 0) + " " + item.product.unit}</td>
                <td className={Number(item.difference) < 0 ? "seller-negative" : "seller-amount"}>{item.counted_quantity === null ? "—" : (Number(item.difference) > 0 ? "+" : "") + number(item.difference) + " " + item.product.unit}</td>
              </tr>)}
            </tbody></table></div>
            <div className="seller-mobile-cards seller-stock-mobile-list">{selectedInventory.items.map((item) => <article className="seller-mobile-card seller-stock-mobile-card" key={item.product_id}>
              <div className="seller-mobile-card-heading"><div><strong>{item.product.name}</strong><small>{item.product.sku ?? item.product.unit}</small></div><span className={Number(item.difference) < 0 ? "seller-stock-badge low" : "seller-stock-badge"}>{item.counted_quantity === null ? "À compter" : "Comptage saisi"}</span></div>
              <dl className="seller-mobile-card-grid">
                <div><dt>Quantité théorique</dt><dd>{number(item.expected_quantity)} {item.product.unit}</dd></div>
                <div><dt>Écart</dt><dd className={Number(item.difference) < 0 ? "seller-negative" : "seller-amount"}>{item.counted_quantity === null ? "—" : (Number(item.difference) > 0 ? "+" : "") + number(item.difference) + " " + item.product.unit}</dd></div>
              </dl>
              <label className="seller-stock-mobile-count-label">Comptage physique
                {selectedInventory.status === "draft" ? <input aria-label={"Quantité comptée pour " + item.product.name} className="seller-stock-count" type="number" min="0" step="0.001" placeholder="Quantité réellement comptée" value={countValues[item.product_id] ?? ""} onChange={(event) => setCountValues((current) => ({ ...current, [item.product_id]: event.target.value }))} /> : <strong>{number(item.counted_quantity ?? 0)} {item.product.unit}</strong>}
              </label>
            </article>)}</div>
            {selectedInventory.status === "draft" && <div className="seller-stock-actions"><button className="seller-secondary" onClick={() => void saveCounts()} disabled={busy}><Save size={14} /> Enregistrer le comptage</button><button className="seller-primary" onClick={() => void finalizeInventory()} disabled={busy}><ClipboardCheck size={14} /> Clôturer et appliquer les écarts</button></div>}
          </> : selectedInventory ? <div className="seller-stock-empty">Aucun produit à compter dans cet inventaire.</div> : <div className="seller-stock-empty">Choisissez une ligne dans la liste des inventaires.</div>}
        </section>
      </div>}

      {!loading && tab === "suppliers" && <div className="seller-stock-supplier-layout">
        <section className="seller-panel">
          <div className="seller-panel-heading"><div><h2>{supplierEditingId ? "Modifier un fournisseur" : "Ajouter un fournisseur"}</h2><p>Coordonnées conservées avec l'historique des réceptions.</p></div></div>
          <form className="seller-stock-supplier-form" onSubmit={(event) => void submitSupplier(event)}>
            <label>Nom du fournisseur<input required maxLength={160} value={supplierForm.name} onChange={(event) => setSupplierForm((current) => ({ ...current, name: event.target.value }))} /></label>
            <label>Contact<input maxLength={120} value={supplierForm.contact_name} onChange={(event) => setSupplierForm((current) => ({ ...current, contact_name: event.target.value }))} /></label>
            <label>E-mail<input type="email" maxLength={190} value={supplierForm.email} onChange={(event) => setSupplierForm((current) => ({ ...current, email: event.target.value }))} /></label>
            <label>Téléphone<input maxLength={40} value={supplierForm.phone} onChange={(event) => setSupplierForm((current) => ({ ...current, phone: event.target.value }))} /></label>
            <label className="wide">Adresse<input maxLength={500} value={supplierForm.address} onChange={(event) => setSupplierForm((current) => ({ ...current, address: event.target.value }))} /></label>
            <label className="wide">Notes<textarea rows={3} value={supplierForm.notes} onChange={(event) => setSupplierForm((current) => ({ ...current, notes: event.target.value }))} /></label>
            <div className="wide seller-stock-actions"><button className="seller-primary" disabled={busy} type="submit">{supplierEditingId ? "Enregistrer les modifications" : "Ajouter le fournisseur"}</button>{supplierEditingId && <button type="button" className="seller-secondary" onClick={() => { setSupplierEditingId(null); setSupplierForm({ name: "", contact_name: "", email: "", phone: "", address: "", notes: "" }); }}>Annuler</button>}</div>
          </form>
        </section>
        <section className="seller-panel">
          <div className="seller-panel-heading"><div><h2>Mes fournisseurs</h2><p>{suppliers.length} fournisseur(s) actif(s)</p></div></div>
          {suppliers.length ? <div className="seller-stock-supplier-list">{suppliers.map((supplier) => <article key={supplier.id}><div><strong>{supplier.name}</strong><small>{supplier.contact_name || "Contact non renseigné"} · {supplier.phone || supplier.email || "Coordonnées à compléter"}</small><small>{supplier.stock_movements_count ?? 0} réception(s) liée(s)</small></div><div><button onClick={() => editSupplier(supplier)}>Modifier</button><button className="archive" onClick={() => void archiveSupplier(supplier)} disabled={busy}><Archive size={13} /> Archiver</button></div></article>)}</div> : <div className="seller-stock-empty">Ajoutez vos fournisseurs pour rattacher les prochaines entrées de stock.</div>}
        </section>
      </div>}

      </div>
      {movementOpen && <div className="seller-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) setMovementOpen(false); }}>
        <form className="seller-modal seller-stock-modal" onSubmit={(event) => void submitMovement(event)}>
          <div className="seller-modal-heading"><div><span>APPROVISIONNEMENT</span><h2>Mouvement de stock</h2></div><button type="button" onClick={() => setMovementOpen(false)}>×</button></div>
          <div className="seller-form-grid">
            <label className="span-two">Produit<select name="product_id" required defaultValue=""><option value="" disabled>Choisir un produit</option>{stock.map((item) => <option key={item.product_id} value={item.product_id}>{item.name} · {number(item.quantity)} {item.unit}</option>)}</select></label>
            <label>Opération<select value={movementType} onChange={(event) => setMovementType(event.target.value as typeof movementType)}><option value="receipt">Entrée</option><option value="issue">Sortie</option><option value="adjustment">Ajustement (+ / −)</option></select></label>
            <label>Quantité<input name="quantity" type="number" step="0.001" required placeholder={movementType === "adjustment" ? "Ex. -2 ou 5" : "Ex. 10"} /></label>
            {movementType === "receipt" && <label className="span-two">Fournisseur<select name="supplier_id" defaultValue=""><option value="">Non renseigné</option>{suppliers.map((supplier) => <option key={supplier.id} value={supplier.id}>{supplier.name}</option>)}</select></label>}
            <label className="span-two">Motif<input name="reason" maxLength={120} placeholder="Livraison, casse, correction…" /></label>
            <p className="seller-modal-note span-two">Emplacement concerné : {marketLabel(marketId)}. Une sortie ou un ajustement négatif ne peut pas créer un stock négatif.</p>
          </div>
          <div className="seller-modal-actions"><button type="button" className="seller-secondary" disabled={busy} onClick={() => setMovementOpen(false)}>Annuler</button><button type="submit" className="seller-primary" disabled={busy}>{busy ? "Enregistrement…" : "Enregistrer"}</button></div>
        </form>
      </div>}

      {transferOpen && <div className="seller-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) setTransferOpen(false); }}>
        <form className="seller-modal seller-stock-modal" onSubmit={(event) => void submitTransfer(event)}>
          <div className="seller-modal-heading"><div><span>LOGISTIQUE MULTI-MARCHÉS</span><h2>Transférer du stock</h2></div><button type="button" onClick={() => setTransferOpen(false)}>×</button></div>
          <div className="seller-form-grid">
            <label className="span-two">Produit<select name="product_id" required defaultValue=""><option value="" disabled>Choisir un produit</option>{stock.map((item) => <option key={item.product_id} value={item.product_id}>{item.name} · {number(item.quantity)} {item.unit}</option>)}</select></label>
            <label>De<select name="source_market_id" defaultValue={marketId === null ? "" : String(marketId)}><option value="">Dépôt central vendeur</option>{markets.map((market) => <option key={market.id} value={market.id}>{market.name}</option>)}</select></label>
            <label>Vers<select name="destination_market_id" defaultValue={marketId === null ? (markets[0]?.id ?? "") : ""}><option value="">Dépôt central vendeur</option>{markets.map((market) => <option key={market.id} value={market.id}>{market.name}</option>)}</select></label>
            <label>Quantité<input name="quantity" type="number" min="0.001" step="0.001" required /></label>
            <label>Motif<input name="reason" maxLength={120} placeholder="Réassort du stand…" /></label>
            <p className="seller-modal-note span-two">Le transfert est atomique : le stock source est diminué et le stock destination augmenté dans la même transaction.</p>
          </div>
          <div className="seller-modal-actions"><button type="button" className="seller-secondary" disabled={busy} onClick={() => setTransferOpen(false)}>Annuler</button><button type="submit" className="seller-primary" disabled={busy}>{busy ? "Transfert…" : "Confirmer le transfert"}</button></div>
        </form>
      </div>}
    </section>
  );
}
