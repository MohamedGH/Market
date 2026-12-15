import { useEffect, useMemo, useState, type ReactNode } from "react";
import AuthScreen from "./auth/AuthScreen";
import SellerPortal from "./vendor/SellerPortal";
import { ApiError, apiRequest } from "./lib/api";
import type { AuthSession, AuthMeResponse } from "./auth/types";
import {
  Activity, ArrowUpRight, Bell, CalendarDays, Check, ChevronDown, CircleHelp,
  Clock3, CreditCard, Download, Ellipsis, Euro, Filter, Heart, LayoutDashboard,
  MapPin, Menu, Package, Plus, Search, Settings, ShoppingBag, ShoppingCart,
  Sparkles, Store, TrendingDown, TrendingUp, Users, Wallet, X, type LucideIcon,
} from "lucide-react";
import { initialProducts, initialSales, markets, sellers, type Product } from "./data";
import { OFFLINE_DEMO_FIXTURES } from "./fixtures/offline-demo";
import { applyOfflineDemoStockMovement, recordOfflineDemoSale, type DemoSale } from "./offline/demoModel";
import { loadOfflineDemoData, resetOfflineDemoData, saveOfflineDemoData } from "./offline/demoStore";

type Role = "vendor" | "consumer" | "organizer" | "admin";
type NavItem = { id: string; label: string; icon: LucideIcon; group?: string };

const navByRole: Record<Role, NavItem[]> = {
  vendor: [
    { id: "overview", label: "Vue d'ensemble", icon: LayoutDashboard, group: "ACTIVITÉ" },
    { id: "sales", label: "Ventes & caisse", icon: ShoppingCart },
    { id: "products", label: "Mes produits", icon: Package },
    { id: "stocks", label: "Gestion des stocks", icon: Store },
    { id: "markets", label: "Mes marchés", icon: MapPin, group: "MON COMMERCE" },
    { id: "customers", label: "Mes clients", icon: Users },
    { id: "reports", label: "Rentabilité", icon: Activity },
  ],
  consumer: [
    { id: "overview", label: "Découvrir", icon: LayoutDashboard, group: "EXPLORER" },
    { id: "markets", label: "Les marchés", icon: MapPin },
    { id: "vendors", label: "Les vendeurs", icon: Store },
    { id: "favorites", label: "Mes favoris", icon: Heart, group: "MON ESPACE" },
    { id: "orders", label: "Mes réservations", icon: ShoppingBag },
  ],
  organizer: [
    { id: "overview", label: "Vue d'ensemble", icon: LayoutDashboard, group: "GESTION" },
    { id: "markets", label: "Mes marchés", icon: MapPin },
    { id: "vendors", label: "Commerçants", icon: Users },
    { id: "stalls", label: "Emplacements", icon: Store },
    { id: "requests", label: "Candidatures", icon: CalendarDays },
    { id: "reports", label: "Statistiques", icon: Activity },
  ],
  admin: [
    { id: "overview", label: "Vue globale", icon: LayoutDashboard, group: "PLATEFORME" },
    { id: "users", label: "Utilisateurs", icon: Users },
    { id: "markets", label: "Marchés", icon: MapPin },
    { id: "subscriptions", label: "Abonnements", icon: CreditCard },
    { id: "settings", label: "Paramètres", icon: Settings },
  ],
};

const roleLabels: Record<Role, string> = {
  vendor: "Espace vendeur",
  consumer: "Espace consommateur",
  organizer: "Espace organisateur",
  admin: "Administration",
};
const money = (value: number) => new Intl.NumberFormat("fr-FR", { style: "currency", currency: "EUR" }).format(value);

function StatCard({ title, value, change, note, icon: Icon, tone = "green" }: {
  title: string; value: string; change?: string; note: string; icon: LucideIcon; tone?: "green" | "orange" | "blue" | "purple";
}) {
  return <article className="stat-card"><div className={`stat-icon ${tone}`}><Icon size={19} /></div><p className="stat-title">{title}</p><div className="stat-value">{value}</div><div className="stat-foot">{change && <span className="trend"><ArrowUpRight size={14} /> {change}</span>}<span>{note}</span></div></article>;
}

function SectionHeading({ title, subtitle, action }: { title: string; subtitle: string; action?: ReactNode }) {
  return <div className="section-heading"><div><h2>{title}</h2><p>{subtitle}</p></div>{action}</div>;
}

function Badge({ children, tone = "success" }: { children: ReactNode; tone?: "success" | "warning" | "muted" | "info" }) {
  return <span className={`badge ${tone}`}><span className="badge-dot" />{children}</span>;
}

function VendorOverview({ products, sales, onNewSale }: { products: Product[]; sales: typeof initialSales; onNewSale: () => void }) {
  const lowStock = products.filter((p) => p.stock <= 9);
  return <>
    <div className="welcome-row"><div><div className="eyebrow">MARDI 8 DÉCEMBRE 2026 <span className="live-dot" /> EN DIRECT</div><h1>Bonjour Mohamed <span>👋</span></h1><p>Voici ce qu'il se passe sur votre stand aujourd'hui.</p></div><button className="button primary" onClick={onNewSale}><Plus size={17} /> Nouvelle vente</button></div>
    <div className="stats-grid">
      <StatCard title="Chiffre d'affaires" value={money(685.4)} change="+12,8 %" note="vs. mardi dernier" icon={Euro} />
      <StatCard title="Ventes réalisées" value="38" change="+8,2 %" note="transactions aujourd'hui" icon={ShoppingCart} tone="blue" />
      <StatCard title="Panier moyen" value={money(18.04)} change="+3,4 %" note="vs. semaine dernière" icon={Wallet} tone="purple" />
      <StatCard title="Pertes estimées" value={money(12.5)} note="1,8 % du CA du jour" icon={TrendingDown} tone="orange" />
    </div>
    <div className="dashboard-grid">
      <section className="panel"><div className="panel-head"><div><h3>Activité commerciale</h3><p>Évolution de votre chiffre d'affaires</p></div><button className="select-button">Cette semaine <ChevronDown size={14} /></button></div><div className="chart-summary"><strong>2 438,60 €</strong><span className="positive"><TrendingUp size={14} /> +8,4 %</span><small>sur les 7 derniers jours</small></div><div className="bar-chart" aria-label="Graphique des ventes de la semaine">{[42,64,51,82,57,94,72].map((height,index)=><div className="bar-column" key={index}><div className="bar-track"><div className={index===5?"bar active":"bar"} style={{height:`${height}%`}} /></div><span>{["Mer","Jeu","Ven","Sam","Dim","Lun","Mar"][index]}</span></div>)}</div></section>
      <section className="panel market-panel"><div className="panel-head"><div><h3>Votre marché du jour</h3><p>Emplacement confirmé</p></div><span className="today-tag">Aujourd'hui</span></div><div className="market-visual"><div className="market-pin"><MapPin size={20} /></div><span className="market-stamp">LILLE · 59</span></div><h4>Marché de Wazemmes</h4><p className="muted-line"><MapPin size={14} /> Place de la Nouvelle Aventure, Lille</p><div className="market-meta"><span><Clock3 size={14} /> 7h00 — 14h00</span><span><Store size={14} /> Stand B-24</span></div><button className="text-button">Voir les détails <ArrowUpRight size={14} /></button></section>
    </div>
    <div className="lower-grid">
      <section className="panel"><div className="panel-head"><div><h3>Dernières ventes</h3><p>Les transactions les plus récentes</p></div><button className="text-button">Tout voir <ArrowUpRight size={14} /></button></div><div className="table-wrap"><table><thead><tr><th>TRANSACTION</th><th>CLIENT</th><th>MONTANT</th><th>PAIEMENT</th><th>STATUT</th></tr></thead><tbody>{sales.slice(0,4).map(s=><tr key={s.id}><td className="mono">{s.id}<small>{s.time}</small></td><td>{s.customer}<small>{s.product}</small></td><td className="amount">{money(s.amount)}</td><td>{s.payment}</td><td><Badge>{s.status}</Badge></td></tr>)}</tbody></table></div></section>
      <section className="panel stock-panel"><div className="panel-head"><div><h3>À surveiller</h3><p>Produits bientôt épuisés</p></div><span className="count-pill">{lowStock.length}</span></div>{lowStock.map(p=><div className="stock-alert" key={p.id}><span className="product-emoji">{p.emoji}</span><div className="stock-alert-info"><strong>{p.name}</strong><small>{p.stock} {p.unit} restants</small><div className="mini-progress"><span style={{width:`${Math.min(p.stock*8,100)}%`}} /></div></div><Badge tone="warning">{p.stock===0?"Épuisé":"Faible"}</Badge></div>)}<button className="text-button full-button">Gérer les stocks <ArrowUpRight size={14} /></button></section>
    </div>
    <div className="insight-banner"><div className="insight-icon"><Sparkles size={19} /></div><div><strong>Votre conseil du jour</strong><p>Les fraises partent 24 % plus vite le mardi matin. Pensez à ajuster votre stock pour le prochain marché.</p></div><span className="insight-label">BÊTA</span></div>
  </>;
}

function SalesPage({ sales, onNewSale, query }: { sales: typeof initialSales; onNewSale: () => void; query: string }) {
  const filtered = sales.filter(s => `${s.id} ${s.customer} ${s.product}`.toLowerCase().includes(query.toLowerCase()));
  return <><SectionHeading title="Ventes & caisse" subtitle="Suivez les transactions et gérez votre activité au quotidien." action={<button className="button primary" onClick={onNewSale}><Plus size={17} /> Nouvelle vente</button>} /><div className="stats-grid compact"><StatCard title="Total aujourd'hui" value={money(sales.reduce((sum,s)=>sum+s.amount,0)+620.4)} note="toutes transactions" icon={Euro} /><StatCard title="Transactions" value="38" note="aujourd'hui" icon={ShoppingCart} tone="blue" /><StatCard title="Espèces" value={money(214.2)} note="31 % des ventes" icon={Wallet} tone="orange" /></div><section className="panel"><div className="panel-toolbar"><div><h3>Historique des ventes</h3><p>{filtered.length} transactions affichées</p></div><button className="select-button"><Filter size={14} /> Filtrer</button></div><div className="table-wrap"><table><thead><tr><th>RÉFÉRENCE</th><th>CLIENT</th><th>PRODUIT</th><th>HEURE</th><th>PAIEMENT</th><th>MONTANT</th><th>STATUT</th></tr></thead><tbody>{filtered.map(s=><tr key={s.id}><td className="mono">{s.id}</td><td>{s.customer}</td><td>{s.product}</td><td>{s.time}</td><td>{s.payment}</td><td className="amount">{money(s.amount)}</td><td><Badge>{s.status}</Badge></td></tr>)}</tbody></table></div></section></>;
}

function ProductsPage({ products, onAddProduct }: { products: Product[]; onAddProduct: () => void }) {
  return <><SectionHeading title="Mes produits" subtitle="Votre catalogue local, disponible sans connexion." action={<button className="button primary" onClick={onAddProduct}><Plus size={17} /> Ajouter un produit</button>} /><div className="product-grid">{products.map(p=><article className="product-card" key={p.id}><div className="product-card-art"><span>{p.emoji}</span><button aria-label={`Produit ${p.name}`}><Ellipsis size={18} /></button></div><div className="product-card-body"><span className="product-category">{p.category}</span><h3>{p.name}</h3><div className="product-price">{money(p.price)} <small>/ {p.unit}</small></div><div className="product-card-foot"><span>{p.stock} en stock</span><Badge tone={p.stock===0||p.stock<10?"warning":"success"}>{p.status}</Badge></div></div></article>)}</div></>;
}

function StockPage({ products, onStockMovement }: { products: Product[]; onStockMovement: () => void }) {
  return <><SectionHeading title="Gestion des stocks" subtitle="Les entrées et sorties sont enregistrées immédiatement sur cet appareil." action={<button className="button primary" onClick={onStockMovement}><Plus size={17} /> Mouvement de stock</button>} /><div className="stats-grid compact"><StatCard title="Références actives" value={String(products.length)} note="dans votre catalogue" icon={Package} /><StatCard title="Valeur du stock" value={money(products.reduce((sum,p)=>sum+p.price*p.stock,0))} note="estimation au prix public" icon={Euro} tone="blue" /><StatCard title="Alertes" value={String(products.filter(p=>p.stock<10).length)} note="à réapprovisionner" icon={TrendingDown} tone="orange" /></div><section className="panel"><div className="panel-head"><div><h3>Niveau des stocks</h3><p>Quantités disponibles par produit</p></div></div><div className="table-wrap"><table><thead><tr><th>PRODUIT</th><th>CATÉGORIE</th><th>DISPONIBLE</th><th>VENDU AUJOURD'HUI</th><th>ÉTAT</th></tr></thead><tbody>{products.map(p=><tr key={p.id}><td><span className="inline-product">{p.emoji} {p.name}</span></td><td>{p.category}</td><td className="amount">{p.stock} {p.unit}</td><td>{p.sold}</td><td><Badge tone={p.stock<10?"warning":"success"}>{p.status}</Badge></td></tr>)}</tbody></table></div></section></>;
}

function MarketsPage() {
  return <><SectionHeading title="Les marchés" subtitle="Retrouvez les marchés, leurs horaires et les commerçants présents." action={<button className="button primary"><Plus size={17} /> Ajouter un marché</button>} /><div className="market-list">{markets.map(m=><article className="market-list-card" key={m.id}><div className="market-list-art"><span>{m.emoji}</span></div><div className="market-list-info"><div className="eyebrow">{m.day.toUpperCase()}</div><h3>{m.name}</h3><p><MapPin size={14} /> {m.city} · {m.distance}</p><div className="market-list-meta"><span><Clock3 size={14} /> {m.hours}</span><span><Users size={14} /> {m.vendors} commerçants</span></div></div><button className="button secondary">Voir le marché <ArrowUpRight size={15} /></button></article>)}</div></>;
}

function CustomersPage() {
  return <><SectionHeading title="Mes clients" subtitle="Fidélisez votre clientèle et retrouvez vos habitués." action={<button className="button secondary"><Download size={16} /> Exporter</button>} /><div className="stats-grid compact"><StatCard title="Clients connus" value="248" note="dans votre fichier" icon={Users} /><StatCard title="Clients fidèles" value="64" note="3 achats ou plus" icon={Heart} tone="purple" /><StatCard title="Nouveaux ce mois" value="18" change="+12 %" note="vs. mois précédent" icon={TrendingUp} /></div><section className="panel empty-friendly"><div className="empty-icon"><Users size={24} /></div><h3>Votre clientèle, au même endroit</h3><p>La gestion des fiches clients, des préférences et du programme de fidélité sera raccordée aux services API dans une prochaine itération.</p></section></>;
}

function ReportsPage() {
  const rows=[{name:"Wazemmes — Mardi",value:92,amount:"685 €"},{name:"Place du Concert — Mercredi",value:74,amount:"548 €"},{name:"Ronchin — Jeudi",value:58,amount:"426 €"}];
  return <><SectionHeading title="Rentabilité" subtitle="Comprenez ce que chaque marché vous rapporte réellement." action={<button className="button secondary"><Download size={16} /> Exporter le rapport</button>} /><div className="stats-grid compact"><StatCard title="Chiffre d'affaires" value="8 420 €" change="+9,2 %" note="ce mois" icon={Euro} /><StatCard title="Marge estimée" value="3 180 €" note="avant charges fixes" icon={TrendingUp} tone="blue" /><StatCard title="Pertes déclarées" value="142 €" note="1,7 % du CA" icon={TrendingDown} tone="orange" /></div><section className="panel"><div className="panel-head"><div><h3>Performance par marché</h3><p>Comparaison des résultats déclarés</p></div></div><div className="performance-list">{rows.map(item=><div className="performance-row" key={item.name}><div><strong>{item.name}</strong><span>{item.amount}</span></div><div className="performance-track"><span style={{width:`${item.value}%`}} /></div></div>)}</div></section></>;
}

function ConsumerHome() {
  return <><div className="consumer-hero"><div><span className="eyebrow light">LE COMMERCE LOCAL À PORTÉE DE MAIN</span><h1>Les bons produits.<br />Les bons commerçants.</h1><p>Découvrez les marchés près de chez vous et retrouvez vos vendeurs préférés.</p><a className="button light-button" href="/shop">Explorer les marchés et commander <ArrowUpRight size={16} /></a></div><div className="hero-basket">🧺</div></div><SectionHeading title="Les marchés près de vous" subtitle="Une sélection de marchés et de commerçants à découvrir." /><div className="consumer-market-grid">{markets.map(m=><article className="consumer-market-card" key={m.id}><div className="consumer-market-emoji">{m.emoji}</div><div className="eyebrow">{m.day.toUpperCase()}</div><h3>{m.name}</h3><p><MapPin size={14} /> {m.city} · {m.distance}</p><span className="market-vendors">{m.vendors} commerçants</span></article>)}</div><SectionHeading title="Vos commerçants à découvrir" subtitle="Des passionnés et des produits de saison." /><div className="seller-grid">{sellers.map(s=><article className="seller-card" key={s.name}><div className="seller-avatar">{s.emoji}</div><div className="seller-rating">★ {s.rating}</div><h3>{s.name}</h3><p>{s.type}</p><span>{s.products}</span><div className="seller-footer"><MapPin size={13} /> {s.market}</div></article>)}</div></>;
}

function OrganizerHome() {
  return <><div className="welcome-row"><div><div className="eyebrow">ESPACE ORGANISATEUR</div><h1>Bonjour Mohamed 👋</h1><p>Voici le suivi de vos marchés et de vos commerçants.</p></div><button className="button primary"><Plus size={17} /> Créer un marché</button></div><div className="stats-grid"><StatCard title="Marchés actifs" value="5" note="dans votre réseau" icon={MapPin} /><StatCard title="Commerçants" value="148" change="+6 ce mois" note="inscrits" icon={Users} tone="blue" /><StatCard title="Emplacements" value="176" note="82 % d'occupation" icon={Store} tone="purple" /><StatCard title="Candidatures" value="12" note="à examiner" icon={CalendarDays} tone="orange" /></div><section className="panel"><div className="panel-head"><div><h3>Prochains marchés</h3><p>Planning et état des affectations</p></div></div><div className="table-wrap"><table><thead><tr><th>MARCHÉ</th><th>DATE</th><th>COMMERÇANTS</th><th>OCCUPATION</th><th>ÉTAT</th></tr></thead><tbody>{markets.map(m=><tr key={m.id}><td><strong>{m.name}</strong><small>{m.city}</small></td><td>{m.day}</td><td>{m.vendors}</td><td><div className="occupancy"><span style={{width:`${Math.min(m.vendors,100)}%`}} /></div></td><td><Badge>Planifié</Badge></td></tr>)}</tbody></table></div></section></>;
}

function AdminHome() {
  return <><div className="welcome-row"><div><div className="eyebrow">PILOTAGE DE LA PLATEFORME</div><h1>Vue globale 👋</h1><p>Surveillez la croissance et l'activité de Marché Connect.</p></div><button className="button secondary"><Download size={16} /> Exporter</button></div><div className="stats-grid"><StatCard title="Utilisateurs" value="1 284" change="+14,2 %" note="ce mois" icon={Users} /><StatCard title="Vendeurs actifs" value="386" note="sur la plateforme" icon={Store} tone="blue" /><StatCard title="Marchés référencés" value="72" note="dans 18 communes" icon={MapPin} tone="purple" /><StatCard title="Abonnements actifs" value="214" note="toutes offres" icon={CreditCard} tone="orange" /></div><section className="panel empty-friendly"><div className="empty-icon"><Activity size={24} /></div><h3>Centre de supervision</h3><p>Les outils de modération, d'abonnements et de suivi des paiements seront raccordés aux services API sécurisés.</p></section></>;
}

function SimplePage({ title, description, icon: Icon }: { title: string; description: string; icon: LucideIcon }) {
  return <><SectionHeading title={title} subtitle={description} /><section className="panel empty-friendly"><div className="empty-icon"><Icon size={25} /></div><h3>Votre espace prend forme</h3><p>Cette section est prévue dans le produit. Son branchement aux données réelles sera réalisé dans les prochaines itérations.</p></section></>;
}

function DemoApp({ onExitDemo }: { onExitDemo: () => void }) {
  const [role,setRole]=useState<Role>("vendor");
  const [activePage,setActivePage]=useState("overview");
  const [query,setQuery]=useState("");
  const [products,setProducts]=useState<Product[]>(initialProducts);
  const [sales,setSales]=useState<DemoSale[]>(initialSales);
  const [saleOpen,setSaleOpen]=useState(false);
  const [stockOpen,setStockOpen]=useState(false);
  const [productOpen,setProductOpen]=useState(false);
  const [saleProductId,setSaleProductId]=useState(initialProducts[0]?.id ?? "");
  const [saleQuantity,setSaleQuantity]=useState("1");
  const [salePayment,setSalePayment]=useState("Espèces");
  const [stockProductId,setStockProductId]=useState(initialProducts[0]?.id ?? "");
  const [stockQuantity,setStockQuantity]=useState("1");
  const [stockMovement,setStockMovement]=useState<"receipt"|"issue">("receipt");
  const [newProductName,setNewProductName]=useState("");
  const [newProductPrice,setNewProductPrice]=useState("2.50");
  const [newProductStock,setNewProductStock]=useState("10");
  const [noticeOpen,setNoticeOpen]=useState(false);
  const [mobileNavOpen,setMobileNavOpen]=useState(false);
  const [demoReady,setDemoReady]=useState(false);
  const [demoOnline,setDemoOnline]=useState(navigator.onLine);
  const [storageMode,setStorageMode]=useState<"indexeddb"|"localStorage">("indexeddb");
  const [demoError,setDemoError]=useState("");
  const [installPrompt,setInstallPrompt]=useState<(Event & { prompt: () => Promise<void>; userChoice: Promise<{ outcome: string }> }) | null>(null);
  const [installHelpOpen,setInstallHelpOpen]=useState(false);

  useEffect(() => {
    let active = true;
    void loadOfflineDemoData(OFFLINE_DEMO_FIXTURES).then((result) => {
      if (!active) return;
      setProducts(result.data.products);
      setSales(result.data.sales);
      setStorageMode(result.storage);
      setDemoReady(true);
    }).catch((reason) => {
      if (active) {
        setDemoError(reason instanceof Error ? reason.message : "Le stockage local est indisponible.");
        setDemoReady(true);
      }
    });
    const online = () => setDemoOnline(navigator.onLine);
    window.addEventListener("online", online);
    window.addEventListener("offline", online);
    const installable = (event: Event) => {
      event.preventDefault();
      setInstallPrompt(event as Event & { prompt: () => Promise<void>; userChoice: Promise<{ outcome: string }> });
    };
    window.addEventListener("beforeinstallprompt", installable);
    return () => {
      active = false;
      window.removeEventListener("online", online);
      window.removeEventListener("offline", online);
      window.removeEventListener("beforeinstallprompt", installable);
    };
  }, []);

  useEffect(() => {
    if (!demoReady) return;
    void saveOfflineDemoData({ products, sales })
      .then(setStorageMode)
      .catch((reason) => setDemoError(reason instanceof Error ? reason.message : "L'enregistrement local a échoué."));
  }, [demoReady, products, sales]);
  const nav=navByRole[role];
  const title=nav.find(item=>item.id===activePage)?.label??"Vue d'ensemble";
  const visibleProducts=useMemo(()=>products.filter(p=>`${p.name} ${p.category}`.toLowerCase().includes(query.toLowerCase())),[products,query]);

  const changeRole=(value:Role)=>{setRole(value);setActivePage("overview");setMobileNavOpen(false);};
  const addSale = () => {
    try {
      const result = recordOfflineDemoSale(products, sales, {
        productId: saleProductId,
        quantity: Number(saleQuantity),
        payment: salePayment,
      });
      setProducts(result.products);
      setSales(result.sales);
      setSaleOpen(false);
      setSaleQuantity("1");
      setDemoError("");
    } catch (reason) {
      setDemoError(reason instanceof Error ? reason.message : "La vente n'a pas pu être enregistrée.");
    }
  };

  const addStockMovement = () => {
    try {
      setProducts(current => applyOfflineDemoStockMovement(current, stockProductId, stockMovement, Number(stockQuantity)));
      setStockOpen(false);
      setStockQuantity("1");
      setDemoError("");
    } catch (reason) {
      setDemoError(reason instanceof Error ? reason.message : "Le mouvement de stock est invalide.");
    }
  };

  const addProduct = () => {
    const name = newProductName.trim();
    const price = Number(newProductPrice);
    const stock = Number(newProductStock);
    if (!name || !Number.isFinite(price) || price <= 0 || !Number.isFinite(stock) || stock < 0) {
      setDemoError("Renseignez un nom, un prix positif et un stock valide.");
      return;
    }
    const product: Product = {
      id: `P-LOCAL-${Date.now()}`,
      name,
      category: "Divers",
      price,
      unit: "unité",
      stock,
      sold: 0,
      status: stock === 0 ? "Épuisé" : stock <= 9 ? "Stock faible" : "Disponible",
      emoji: "🧺",
    };
    setProducts(current => [...current, product]);
    setNewProductName("");
    setNewProductPrice("2.50");
    setNewProductStock("10");
    setProductOpen(false);
    setDemoError("");
  };

  const resetFixtures = async () => {
    if (!window.confirm("Réinitialiser les ventes et les stocks aux fixtures de démonstration ?")) return;
    setProducts(OFFLINE_DEMO_FIXTURES.products.map(product => ({ ...product })));
    setSales(OFFLINE_DEMO_FIXTURES.sales.map(sale => ({ ...sale })));
    setDemoError("");
    try {
      const storage = await resetOfflineDemoData(OFFLINE_DEMO_FIXTURES);
      setStorageMode(storage);
    } catch (reason) {
      setDemoError(reason instanceof Error ? reason.message : "La réinitialisation locale a échoué.");
    }
  };

  const installApp = async () => {
    if (!installPrompt) {
      setInstallHelpOpen(true);
      return;
    }
    await installPrompt.prompt();
    await installPrompt.userChoice;
    setInstallPrompt(null);
  };

  const renderPage=()=>{
    if(role==="vendor"){
      switch(activePage){
        case "overview":return <VendorOverview products={products} sales={sales} onNewSale={()=>setSaleOpen(true)} />;
        case "sales":return <SalesPage sales={sales} onNewSale={()=>setSaleOpen(true)} query={query} />;
        case "products":return <ProductsPage products={visibleProducts} onAddProduct={()=>setProductOpen(true)} />;
        case "stocks":return <StockPage products={products} onStockMovement={()=>setStockOpen(true)} />;
        case "markets":return <MarketsPage />;
        case "customers":return <CustomersPage />;
        case "reports":return <ReportsPage />;
        default:return <VendorOverview products={products} sales={sales} onNewSale={()=>setSaleOpen(true)} />;
      }
    }
    if(role==="consumer"){
      if(activePage==="overview"||activePage==="markets"||activePage==="vendors")return <ConsumerHome />;
      return <SimplePage title={title} description="Retrouvez vos achats et vos commerçants préférés." icon={activePage==="favorites"?Heart:ShoppingBag} />;
    }
    if(role==="organizer"){
      if(activePage==="overview")return <OrganizerHome />;
      if(activePage==="markets")return <MarketsPage />;
      return <SimplePage title={title} description="Organisez vos marchés et coordonnez vos commerçants." icon={nav.find(n=>n.id===activePage)?.icon??Store} />;
    }
    if(activePage==="overview")return <AdminHome />;
    return <SimplePage title={title} description="Administration et supervision de la plateforme." icon={nav.find(n=>n.id===activePage)?.icon??Settings} />;
  };

  if (!demoReady) return <main className="auth-loading"><span className="seller-spinner" /> Chargement des fixtures locales…</main>;

  return <div className="app-shell">
    {mobileNavOpen&&<button className="mobile-scrim" aria-label="Fermer le menu" onClick={()=>setMobileNavOpen(false)} />}
    <aside className={`sidebar ${mobileNavOpen?"open":""}`}>
      <div className="brand"><div className="brand-mark"><span className="basket-logo">▱</span></div><div><strong>marché<span>connect</span></strong><small>LE COMMERCE EN MOUVEMENT</small></div><button className="mobile-close" onClick={()=>setMobileNavOpen(false)} aria-label="Fermer"><X size={18} /></button></div>
      <div className="workspace-label">ESPACE DE TRAVAIL</div>
      <button className="workspace-switch" onClick={()=>changeRole(role==="vendor"?"consumer":"vendor")}><div className="workspace-avatar">{role==="vendor"?"MG":role==="consumer"?"CL":role==="organizer"?"OR":"AD"}</div><span><strong>{roleLabels[role]}</strong><small>Marché Connect</small></span><ChevronDown size={16} /></button>
      <nav className="sidebar-nav" aria-label="Navigation principale">{nav.map((item,index)=><div key={item.id}>{(index===0||item.group)&&<div className="nav-group">{item.group??"MENU"}</div>}<button className={`nav-item ${activePage===item.id?"active":""}`} onClick={()=>{setActivePage(item.id);setMobileNavOpen(false);}}><item.icon size={18} strokeWidth={1.8} /><span>{item.label}</span>{item.id==="requests"&&<span className="nav-counter">12</span>}</button></div>)}</nav>
      <div className="sidebar-bottom"><div className="help-card"><div className="help-icon"><CircleHelp size={17} /></div><strong>Besoin d'aide ?</strong><p>Retrouvez nos conseils pour démarrer.</p><button>Centre d'aide <ArrowUpRight size={13} /></button></div><div className="profile-row"><div className="profile-avatar">MG</div><div><strong>Mohamed G.</strong><small>Compte démonstration</small></div><button aria-label="Options du compte"><Ellipsis size={19} /></button></div></div>
    </aside>
    <main className="main-area">
      <header className="topbar"><div className="topbar-left"><button className="mobile-menu" onClick={()=>setMobileNavOpen(true)} aria-label="Ouvrir le menu"><Menu size={20} /></button><div className="breadcrumb">Marché Connect <span>/</span> <strong>{title}</strong></div></div><div className="topbar-actions"><span className={`offline-connection ${demoOnline?"network-online":"network-offline"}`} title="Les données de démonstration restent sur cet appareil"><i />{demoOnline?"Données locales":"Hors ligne"}</span><label className="search-box"><Search size={16} /><input value={query} onChange={event=>setQuery(event.target.value)} placeholder="Rechercher..." aria-label="Rechercher" /><kbd>⌘ K</kbd></label><div className="notice-wrap"><button className={`icon-button ${noticeOpen?"selected":""}`} onClick={()=>setNoticeOpen(!noticeOpen)} aria-label="Notifications"><Bell size={18} /><i /></button>{noticeOpen&&<div className="notice-popover"><strong>Notifications</strong><p><span className="notice-dot" /> 2 produits sont bientôt en rupture.</p><p><span className="notice-dot blue-dot" /> Votre prochain marché est demain.</p></div>}</div><div className="role-select-wrap"><select value={role} onChange={event=>changeRole(event.target.value as Role)} aria-label="Changer d'espace"><option value="vendor">Vendeur</option><option value="consumer">Consommateur</option><option value="organizer">Organisateur</option><option value="admin">Administration</option></select><ChevronDown size={14} /></div></div></header>
      <div className="content-area">
        <div className="offline-demo-banner"><div><strong><span className="footer-status" /> Mode autonome · aucune API requise</strong><p>Fixtures locales modifiables, ventes et stocks conservés sur cet appareil.</p></div><div className="offline-demo-actions"><span>{storageMode==="indexeddb"?"Stockage IndexedDB":"Stockage local de secours"}</span><button className="button secondary" onClick={installApp}><Download size={15} /> Installer</button><button className="button secondary" onClick={()=>void resetFixtures()}>Réinitialiser</button><button className="button secondary" onClick={onExitDemo}>Mode compte</button></div></div>
        {demoError&&<div className="offline-demo-error" role="alert">{demoError}<button onClick={()=>setDemoError("")} aria-label="Fermer le message"><X size={14}/></button></div>}
        {renderPage()}
      </div>
      <footer className="app-footer"><span>© 2026 Marché Connect</span><span><span className="footer-status" /> Données conservées localement</span><span>Mode hors ligne · v0.2.0</span></footer>
    </main>
    {saleOpen&&<div className="modal-backdrop" role="presentation" onMouseDown={event=>{if(event.target===event.currentTarget)setSaleOpen(false);}}><section className="sale-modal" role="dialog" aria-modal="true" aria-labelledby="sale-title"><div className="modal-head"><div><span className="eyebrow">CAISSE HORS LIGNE</span><h2 id="sale-title">Enregistrer une vente</h2></div><button className="icon-button" onClick={()=>setSaleOpen(false)} aria-label="Fermer"><X size={18} /></button></div><label className="field-label">Produit<select value={saleProductId} onChange={event=>setSaleProductId(event.target.value)}>{products.map(product=><option key={product.id} value={product.id}>{product.name} · {money(product.price)} · {product.stock} {product.unit}</option>)}</select></label><div className="demo-form-grid"><label className="field-label">Quantité<input autoFocus type="number" min="0.001" step="0.001" value={saleQuantity} onChange={event=>setSaleQuantity(event.target.value)} /></label><label className="field-label">Paiement<select value={salePayment} onChange={event=>setSalePayment(event.target.value)}><option>Espèces</option><option>Virement</option><option>Autre</option></select></label></div><div className="modal-note"><Check size={16} /> Total : {money((products.find(product=>product.id===saleProductId)?.price??0)*Number(saleQuantity||0))} · le stock sera débité immédiatement et sauvegardé.</div><div className="modal-actions"><button className="button secondary" onClick={()=>setSaleOpen(false)}>Annuler</button><button className="button primary" onClick={addSale}>Enregistrer localement <ArrowUpRight size={15} /></button></div></section></div>}
    {stockOpen&&<div className="modal-backdrop" role="presentation" onMouseDown={event=>{if(event.target===event.currentTarget)setStockOpen(false);}}><section className="sale-modal" role="dialog" aria-modal="true" aria-labelledby="stock-title"><div className="modal-head"><div><span className="eyebrow">INVENTAIRE LOCAL</span><h2 id="stock-title">Mouvement de stock</h2></div><button className="icon-button" onClick={()=>setStockOpen(false)} aria-label="Fermer"><X size={18}/></button></div><label className="field-label">Produit<select value={stockProductId} onChange={event=>setStockProductId(event.target.value)}>{products.map(product=><option key={product.id} value={product.id}>{product.name} · {product.stock} {product.unit}</option>)}</select></label><div className="demo-form-grid"><label className="field-label">Opération<select value={stockMovement} onChange={event=>setStockMovement(event.target.value as "receipt"|"issue")}><option value="receipt">Entrée</option><option value="issue">Sortie</option></select></label><label className="field-label">Quantité<input type="number" min="0.001" step="0.001" value={stockQuantity} onChange={event=>setStockQuantity(event.target.value)}/></label></div><div className="modal-actions"><button className="button secondary" onClick={()=>setStockOpen(false)}>Annuler</button><button className="button primary" onClick={addStockMovement}>Enregistrer le mouvement</button></div></section></div>}
    {productOpen&&<div className="modal-backdrop" role="presentation" onMouseDown={event=>{if(event.target===event.currentTarget)setProductOpen(false);}}><section className="sale-modal" role="dialog" aria-modal="true" aria-labelledby="product-title"><div className="modal-head"><div><span className="eyebrow">CATALOGUE LOCAL</span><h2 id="product-title">Ajouter un produit</h2></div><button className="icon-button" onClick={()=>setProductOpen(false)} aria-label="Fermer"><X size={18}/></button></div><label className="field-label">Nom du produit<input autoFocus value={newProductName} onChange={event=>setNewProductName(event.target.value)} maxLength={100}/></label><div className="demo-form-grid"><label className="field-label">Prix (€)<input type="number" min="0.01" step="0.01" value={newProductPrice} onChange={event=>setNewProductPrice(event.target.value)}/></label><label className="field-label">Stock initial<input type="number" min="0" step="0.001" value={newProductStock} onChange={event=>setNewProductStock(event.target.value)}/></label></div><div className="modal-actions"><button className="button secondary" onClick={()=>setProductOpen(false)}>Annuler</button><button className="button primary" onClick={addProduct}>Ajouter au catalogue local</button></div></section></div>}
    {installHelpOpen&&<div className="modal-backdrop" role="presentation" onMouseDown={event=>{if(event.target===event.currentTarget)setInstallHelpOpen(false);}}><section className="sale-modal" role="dialog" aria-modal="true" aria-labelledby="install-title"><div className="modal-head"><div><span className="eyebrow">APPLICATION MOBILE</span><h2 id="install-title">Installer Marché Connect</h2></div><button className="icon-button" onClick={()=>setInstallHelpOpen(false)} aria-label="Fermer"><X size={18}/></button></div><p className="install-instructions"><strong>Android (Chrome)</strong><br/>Ouvrez le menu ⋮ puis « Installer l'application » ou « Ajouter à l'écran d'accueil ».</p><p className="install-instructions"><strong>iPhone / iPad (Safari)</strong><br/>Touchez Partager, puis « Sur l'écran d'accueil ».</p><p className="modal-note"><Check size={16}/>Après une première ouverture connectée et l'installation, les fixtures et actions locales restent disponibles sans réseau.</p><div className="modal-actions"><button className="button primary" onClick={()=>setInstallHelpOpen(false)}>Compris</button></div></section></div>}
    <nav className="demo-mobile-nav" aria-label="Navigation rapide"><button className={activePage==="overview"?"active":""} onClick={()=>setActivePage("overview")}><LayoutDashboard size={18}/><span>Accueil</span></button><button className={activePage==="sales"?"active":""} onClick={()=>setActivePage("sales")}><ShoppingCart size={18}/><span>Caisse</span></button><button className={activePage==="products"?"active":""} onClick={()=>setActivePage("products")}><Package size={18}/><span>Produits</span></button><button className={activePage==="stocks"?"active":""} onClick={()=>setActivePage("stocks")}><Store size={18}/><span>Stocks</span></button></nav>
  </div>;
}


export default function App() {
  const [session, setSession] = useState<AuthSession | null>(null);
  const [checking, setChecking] = useState(true);
  const [demo, setDemo] = useState(() => window.localStorage.getItem("marche-connect-mode") === "offline-demo");

  useEffect(() => {
    const token = window.localStorage.getItem("marche-connect-token")
      ?? window.sessionStorage.getItem("marche-connect-token");
    if (!token) {
      setChecking(false);
      return;
    }
    // Migrate sessions created by the previous tab-only storage to durable device storage.
    window.localStorage.setItem("marche-connect-token", token);

    apiRequest<AuthMeResponse>("/auth/me", token)
      .then((result) => {
        const cached = { user: result.user, vendors: result.vendors };
        window.localStorage.setItem("marche-connect-session", JSON.stringify(cached));
        setSession({ token, ...cached });
      })
      .catch((reason) => {
        if (reason instanceof ApiError && reason.status === 0) {
          const cachedValue = window.localStorage.getItem("marche-connect-session")
            ?? window.sessionStorage.getItem("marche-connect-session");
          if (cachedValue) {
            try {
              const cached = JSON.parse(cachedValue) as Pick<AuthSession, "user" | "vendors">;
              window.localStorage.setItem("marche-connect-session", JSON.stringify(cached));
              setSession({ token, ...cached });
            } catch {
              window.localStorage.removeItem("marche-connect-session");
              window.sessionStorage.removeItem("marche-connect-session");
            }
          }
        } else {
          window.sessionStorage.removeItem("marche-connect-token");
          window.sessionStorage.removeItem("marche-connect-session");
        }
      })
      .finally(() => setChecking(false));
  }, []);

  async function logout() {
    const token = session?.token;
    window.localStorage.removeItem("marche-connect-token");
    window.localStorage.removeItem("marche-connect-session");
    window.sessionStorage.removeItem("marche-connect-token");
    window.sessionStorage.removeItem("marche-connect-session");
    setSession(null);
    if (token) {
      try {
        await apiRequest("/auth/logout", token, { method: "POST" });
      } catch {
        // The local session is cleared even when the network is unavailable.
      }
    }
  }

  if (demo) return <DemoApp onExitDemo={() => { window.localStorage.removeItem("marche-connect-mode"); setDemo(false); }} />;
  if (checking) return <main className="auth-loading"><span className="seller-spinner" /> Vérification de votre session…</main>;
  if (!session) return <AuthScreen onAuthenticated={setSession} onDemo={() => { window.localStorage.setItem("marche-connect-mode", "offline-demo"); setDemo(true); }} />;
  if (session.vendors.length === 0) return <main className="auth-loading">Aucun espace vendeur n'est associé à ce compte. Contactez l'administration.</main>;

  return <SellerPortal token={session.token} user={session.user} vendor={session.vendors[0]} onLogout={() => void logout()} />;
}
