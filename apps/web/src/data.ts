export type Product = {
  id: string;
  name: string;
  category: string;
  price: number;
  unit: string;
  stock: number;
  sold: number;
  status: "Disponible" | "Stock faible" | "Épuisé";
  emoji: string;
};

export const initialProducts: Product[] = [
  { id: "P-001", name: "Tomates anciennes", category: "Fruits & légumes", price: 4.5, unit: "kg", stock: 18, sold: 32, status: "Disponible", emoji: "🍅" },
  { id: "P-002", name: "Fraises de saison", category: "Fruits & légumes", price: 6.9, unit: "barquette", stock: 6, sold: 24, status: "Stock faible", emoji: "🍓" },
  { id: "P-003", name: "Carottes nouvelles", category: "Fruits & légumes", price: 2.4, unit: "botte", stock: 25, sold: 18, status: "Disponible", emoji: "🥕" },
  { id: "P-004", name: "Miel toutes fleurs", category: "Épicerie", price: 8.5, unit: "pot", stock: 0, sold: 12, status: "Épuisé", emoji: "🍯" },
  { id: "P-005", name: "Pommes Boskoop", category: "Fruits & légumes", price: 3.2, unit: "kg", stock: 14, sold: 21, status: "Disponible", emoji: "🍎" },
  { id: "P-006", name: "Œufs plein air", category: "Produits fermiers", price: 4.2, unit: "boîte de 6", stock: 9, sold: 16, status: "Stock faible", emoji: "🥚" },
];

export const initialSales = [
  { id: "V-1048", customer: "Client comptoir", product: "Panier de saison", amount: 18.5, payment: "Carte", time: "09:42", status: "Payée" },
  { id: "V-1047", customer: "Sophie M.", product: "Tomates anciennes", amount: 13.5, payment: "Espèces", time: "09:28", status: "Payée" },
  { id: "V-1046", customer: "Client comptoir", product: "Fraises de saison", amount: 6.9, payment: "Carte", time: "09:12", status: "Payée" },
  { id: "V-1045", customer: "Thomas R.", product: "Pommes Boskoop", amount: 9.6, payment: "Espèces", time: "08:56", status: "Payée" },
];

export const markets = [
  { id: "M-01", name: "Marché de Wazemmes", city: "Lille", day: "Aujourd'hui", hours: "7h — 14h", vendors: 86, distance: "2,4 km", emoji: "🥬" },
  { id: "M-02", name: "Place du Concert", city: "Lille", day: "Mercredi", hours: "7h — 13h", vendors: 34, distance: "3,1 km", emoji: "🥖" },
  { id: "M-03", name: "Marché de Ronchin", city: "Ronchin", day: "Jeudi", hours: "8h — 13h", vendors: 28, distance: "4,8 km", emoji: "🌻" },
];

export const sellers = [
  { name: "Les Jardins de la Lys", type: "Producteur local", rating: "4,9", products: "Fruits & légumes", emoji: "🥦", market: "Wazemmes" },
  { name: "La Ferme du Houblon", type: "Produits fermiers", rating: "4,8", products: "Œufs, miel, crémerie", emoji: "🐝", market: "Place du Concert" },
  { name: "Boulangerie du Marché", type: "Artisan boulanger", rating: "4,7", products: "Pains & pâtisseries", emoji: "🥐", market: "Wazemmes" },
];
