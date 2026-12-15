import { expect, test as base, type Page, type TestInfo } from "@playwright/test";

type Product = {
  id: number;
  sku: string | null;
  name: string;
  category: string | null;
  description: string | null;
  price: number;
  cost_price: number;
  unit: string;
  is_published: boolean;
  stock_quantity: number;
  alert_threshold: number;
};

type Stock = {
  product_id: number;
  name: string;
  sku: string | null;
  unit: string;
  quantity: number;
  alert_threshold: number;
  is_low: boolean;
  market_id: number | null;
};

type Sale = {
  id: number;
  reference: string;
  total: number;
  payment_method: string;
  sold_at: string;
  items: Array<{ id: number; label: string; quantity: number; unit_price: number; line_total: number }>;
};

type Movement = {
  id: number;
  product_id: number;
  movement_type: string;
  quantity: number;
  reason: string | null;
  occurred_at: string;
  product?: { name: string; unit: string };
  supplier?: { id: number; name: string } | null;
};

type MockApiState = {
  products: Product[];
  stock: Stock[];
  movements: Movement[];
  sales: Sale[];
  createdProducts: Record<string, unknown>[];
  createdSales: Record<string, unknown>[];
  createdMovements: Record<string, unknown>[];
};

async function fulfill(route: Parameters<Parameters<Page["route"]>[1]>[0], status: number, payload: unknown) {
  await route.fulfill({
    status,
    contentType: "application/json",
    body: JSON.stringify(payload),
  });
}

async function installMockApi(page: Page): Promise<MockApiState> {
  const product: Product = {
    id: 11,
    sku: "POM-001",
    name: "Pommes Boskoop",
    category: "Fruits",
    description: "Pommes locales",
    price: 3.2,
    cost_price: 1.45,
    unit: "kg",
    is_published: true,
    stock_quantity: 24,
    alert_threshold: 5,
  };
  const state: MockApiState = {
    products: [product],
    stock: [{
      product_id: product.id,
      name: product.name,
      sku: product.sku,
      unit: product.unit,
      quantity: 24,
      alert_threshold: 5,
      is_low: false,
      market_id: null,
    }],
    movements: [{
      id: 31,
      product_id: 11,
      movement_type: "receipt",
      quantity: 10,
      reason: "Réception initiale",
      occurred_at: "2026-12-10T08:30:00.000Z",
      product: { name: product.name, unit: product.unit },
      supplier: { id: 4, name: "Ferme du Nord" },
    }],
    sales: [{
      id: 90,
      reference: "V-2026-0090",
      total: 9.6,
      payment_method: "cash",
      sold_at: "2026-12-10T09:30:00.000Z",
      items: [{ id: 1, label: product.name, quantity: 3, unit_price: 3.2, line_total: 9.6 }],
    }],
    createdProducts: [],
    createdSales: [],
    createdMovements: [],
  };

  await page.route("**/api/**", async (route) => {
    const request = route.request();
    const method = request.method();
    const pathname = new URL(request.url()).pathname.replace(/^\/api/, "");

    if (pathname === "/auth/me" && method === "GET") {
      return fulfill(route, 200, {
        user: { id: 7, name: "Camille Martin", email: "camille@example.test" },
        vendors: [{
          id: 1,
          business_name: "Les Jardins du Marché",
          slug: "jardins-du-marche",
          business_type: "Producteur",
          city: "Lille",
          postal_code: "59000",
          status: "active",
        }],
      });
    }

    const endpoint = pathname.replace(/^\/vendor\/1/, "");

    if (endpoint === "/products" && method === "GET") return fulfill(route, 200, { data: state.products });
    if (endpoint === "/products" && method === "POST") {
      const body = request.postDataJSON() as Record<string, unknown>;
      state.createdProducts.push(body);
      const created: Product = {
        id: 12 + state.products.length,
        sku: String(body.sku || "") || null,
        name: String(body.name),
        category: String(body.category || "") || null,
        description: String(body.description || "") || null,
        price: Number(body.price),
        cost_price: Number(body.cost_price),
        unit: String(body.unit),
        is_published: Boolean(body.is_published),
        stock_quantity: Number(body.initial_stock || 0),
        alert_threshold: Number(body.alert_threshold || 0),
      };
      state.products.push(created);
      state.stock.push({
        product_id: created.id,
        name: created.name,
        sku: created.sku,
        unit: created.unit,
        quantity: created.stock_quantity,
        alert_threshold: created.alert_threshold,
        is_low: created.stock_quantity <= created.alert_threshold,
        market_id: null,
      });
      return fulfill(route, 201, { data: created });
    }

    if (endpoint === "/stock" && method === "GET") return fulfill(route, 200, { data: state.stock });
    if (endpoint === "/stock/movements" && method === "GET") {
      return fulfill(route, 200, { data: state.movements });
    }
    if (endpoint === "/stock/movements" && method === "POST") {
      const body = request.postDataJSON() as {
        product_id: number;
        movement_type: "receipt" | "issue" | "adjustment";
        quantity: number;
        reason: string | null;
        supplier_id: number | null;
      };
      state.createdMovements.push(body as Record<string, unknown>);
      const productRow = state.products.find((candidate) => candidate.id === body.product_id);
      const stockRow = state.stock.find((candidate) => candidate.product_id === body.product_id);
      const delta = body.movement_type === "issue" ? -body.quantity : body.quantity;
      if (stockRow) {
        stockRow.quantity += delta;
        stockRow.is_low = stockRow.quantity <= stockRow.alert_threshold;
      }
      if (productRow) productRow.stock_quantity += delta;
      const movement: Movement = {
        id: 32,
        product_id: body.product_id,
        movement_type: body.movement_type,
        quantity: body.movement_type === "issue" ? -body.quantity : body.quantity,
        reason: body.reason,
        occurred_at: new Date().toISOString(),
        product: productRow ? { name: productRow.name, unit: productRow.unit } : undefined,
        supplier: body.supplier_id === 4 ? { id: 4, name: "Ferme du Nord" } : null,
      };
      state.movements.unshift(movement);
      return fulfill(route, 201, { data: movement });
    }
    if (endpoint === "/stock/inventories" && method === "GET") return fulfill(route, 200, { data: [] });
    if (endpoint === "/suppliers" && method === "GET") {
      return fulfill(route, 200, {
        data: [{
          id: 4,
          name: "Ferme du Nord",
          contact_name: "Léa Martin",
          email: "contact@ferme.test",
          phone: "0320000000",
          address: "Lille",
          notes: null,
          is_active: true,
          stock_movements_count: 2,
        }],
      });
    }
    if (endpoint === "/markets" && method === "GET") {
      return fulfill(route, 200, { data: [{ id: 15, name: "Marché de Wazemmes", city: "Lille" }] });
    }
    if (endpoint === "/sales" && method === "GET") return fulfill(route, 200, { data: state.sales });
    if (endpoint === "/sales" && method === "POST") {
      const body = request.postDataJSON() as {
        items?: Array<{ product_id: number; quantity: number; unit_price: number }>;
        discount_total?: number;
        payment_method?: string;
      };
      state.createdSales.push(body as Record<string, unknown>);
      const items = (body.items ?? []).map((line, index) => {
        const selected = state.products.find((candidate) => candidate.id === line.product_id);
        return {
          id: index + 1,
          label: selected?.name ?? "Produit",
          quantity: line.quantity,
          unit_price: line.unit_price,
          line_total: Math.round(line.quantity * line.unit_price * 100) / 100,
        };
      });
      const total = Math.max(0, items.reduce((sum, line) => sum + line.line_total, 0) - Number(body.discount_total || 0));
      const created: Sale = {
        id: 100 + state.sales.length,
        reference: "V-E2E-001",
        total,
        payment_method: String(body.payment_method || "cash"),
        sold_at: new Date().toISOString(),
        items,
      };
      state.sales.unshift(created);
      for (const line of body.items ?? []) {
        const stockRow = state.stock.find((candidate) => candidate.product_id === line.product_id);
        const productRow = state.products.find((candidate) => candidate.id === line.product_id);
        if (stockRow) {
          stockRow.quantity -= line.quantity;
          stockRow.is_low = stockRow.quantity <= stockRow.alert_threshold;
        }
        if (productRow) productRow.stock_quantity -= line.quantity;
      }
      return fulfill(route, 201, { data: created });
    }

    if (endpoint === "/online-orders" && method === "GET") {
      return fulfill(route, 200, {
        data: [{
          id: 501,
          reference: "cmd-2026-000501",
          status: "pending",
          customer_name: "Sophie Martin",
          customer_email: "sophie@example.test",
          total: 18.5,
          currency: "eur",
          created_at: "2026-12-10T10:15:00.000Z",
          paid_at: null,
          items: [{ label: "Panier de saison", unit: "pièce", quantity: 1, unit_price: 18.5, line_total: 18.5 }],
        }, {
          id: 502,
          reference: "cmd-2026-000502",
          status: "paid",
          customer_name: "Thomas Bernard",
          customer_email: "thomas@example.test",
          total: 12,
          currency: "eur",
          created_at: "2026-12-10T09:45:00.000Z",
          paid_at: "2026-12-10T09:46:00.000Z",
          items: [{ label: "Confiture maison", unit: "pot", quantity: 2, unit_price: 6, line_total: 12 }],
        }],
      });
    }

    if (endpoint === "/losses" && method === "GET") return fulfill(route, 200, { data: [] });
    if (endpoint === "/expenses" && method === "GET") return fulfill(route, 200, { data: [] });
    if (endpoint === "/dashboard" && method === "GET") {
      return fulfill(route, 200, {
        date: "2026-12-10",
        revenue: 685.4,
        sales_count: state.sales.length,
        average_basket: 18.04,
        cost_of_goods: 312,
        losses_cost: 12.5,
        expenses: 9,
        estimated_result: 351.9,
        low_stock_count: state.stock.filter((item) => item.is_low).length,
        active_products_count: state.products.length,
      });
    }

    return fulfill(route, 200, { data: [] });
  });

  return state;
}

async function expectNoHorizontalOverflow(page: Page) {
  const dimensions = await page.evaluate(() => ({
    document: document.documentElement.scrollWidth,
    viewport: window.innerWidth,
  }));
  expect(dimensions.document, "La page ne doit pas déborder horizontalement du viewport").toBeLessThanOrEqual(dimensions.viewport);
}

async function capture(page: Page, testInfo: TestInfo, fileName: string) {
  await page.screenshot({
    path: testInfo.outputPath(fileName),
    fullPage: true,
    animations: "disabled",
  });
}

async function navigateVendorSection(page: Page, label: string) {
  const button = page.locator(".seller-nav button").filter({ hasText: label });
  await expect(button, `Le menu vendeur doit exposer la rubrique « ${label} »`).toHaveCount(1);
  if (!(await button.isVisible())) {
    await page.getByRole("button", { name: "Ouvrir le menu" }).click();
    await expect(button).toBeVisible();
  }
  await button.scrollIntoViewIfNeeded();
  await button.click();
}

const test = base.extend<{ apiState: MockApiState }>({
  apiState: async ({ page }, use) => {
    await page.addInitScript(() => window.sessionStorage.setItem("marche-connect-token", "e2e-test-token"));
    const state = await installMockApi(page);
    await page.goto("/");
    await expect(page.getByRole("heading", { name: "Bonjour Camille" })).toBeVisible();
    await use(state);
  },
});

test("Produits — créer une référence et vérifier la mise à jour du catalogue", async ({ page, apiState }, testInfo) => {
  await navigateVendorSection(page, "Produits");
  await expect(page.getByRole("heading", { name: "Catalogue produits" })).toBeVisible();
  if (testInfo.project.name === "mobile-chromium") {
    const cards = page.locator(".seller-product-card-list");
    await expect(cards).toBeVisible();
    await expect(cards.getByText("Pommes Boskoop")).toBeVisible();
    await expect(page.locator(".seller-desktop-table").first()).toBeHidden();
  } else {
    await expect(page.locator(".seller-desktop-table").first()).toBeVisible();
    await expect(page.locator(".seller-product-card-list")).toBeHidden();
  }
  await capture(page, testInfo, "produits-catalogue.png");

  await page.getByRole("button", { name: "Ajouter un produit", exact: true }).click();
  await expect(page.getByRole("heading", { name: "Ajouter un produit" })).toBeVisible();
  await page.getByLabel("Nom du produit").fill("Poires Conférence");
  await page.getByLabel("Référence / SKU").fill("POI-002");
  await page.getByLabel("Catégorie").fill("Fruits");
  await page.getByLabel("Unité").selectOption("kg");
  await page.getByLabel("Prix de vente (€)").fill("4.9");
  await page.getByLabel("Coût d'achat unitaire (€)").fill("2.1");
  await page.getByLabel("Stock initial").fill("18");
  await page.getByLabel("Seuil d'alerte").fill("3");
  await page.getByLabel("Publier ce produit dans la vitrine consommateur").check();
  await page.getByRole("button", { name: "Enregistrer", exact: true }).click();

  if (testInfo.project.name === "mobile-chromium") {
    await expect(page.locator(".seller-product-card-list").getByText("Poires Conférence")).toBeVisible();
  } else {
    await expect(page.locator(".seller-desktop-table").getByText("Poires Conférence")).toBeVisible();
  }
  expect(apiState.createdProducts).toHaveLength(1);
  expect(apiState.createdProducts[0]).toMatchObject({ name: "Poires Conférence", initial_stock: 18, is_published: true });
  await capture(page, testInfo, "produits-apres-creation.png");
  await expectNoHorizontalOverflow(page);
});

test("Demandes clients — consulter les commandes et leurs statuts", async ({ page, apiState }, testInfo) => {
  void apiState;
  await navigateVendorSection(page, "Commandes en ligne");
  await expect(page.getByRole("heading", { name: "Suivi des commandes" })).toBeVisible();
  const orderView = page.locator(testInfo.project.name === "mobile-chromium" ? ".seller-order-card-list" : ".seller-desktop-table");
  await expect(orderView).toBeVisible();
  await expect(orderView.getByText("Sophie Martin")).toBeVisible();
  await expect(orderView.getByText("sophie@example.test")).toBeVisible();
  await expect(orderView.getByText("En attente de paiement")).toBeVisible();
  await expect(orderView.getByText("Thomas Bernard")).toBeVisible();
  await expect(orderView.getByText("Payée")).toBeVisible();
  await expect(orderView.getByText("#000501")).toBeVisible();
  await expect(orderView.getByText("#000502")).toBeVisible();
  if (testInfo.project.name === "mobile-chromium") await expect(page.locator(".seller-desktop-table")).toBeHidden();
  await capture(page, testInfo, "commandes-clients.png");
  await expectNoHorizontalOverflow(page);
});

test("Stocks — parcourir les onglets au clavier et ouvrir un mouvement", async ({ page, apiState }, testInfo) => {
  await navigateVendorSection(page, "Stocks");
  const tabs = page.getByRole("tablist", { name: "Sections de gestion du stock" });
  await expect(tabs).toBeVisible();

  const overviewTab = page.getByRole("tab", { name: "Stock et alertes" });
  await overviewTab.focus();
  await page.keyboard.press("ArrowRight");
  await expect(page.getByRole("tab", { name: "Historique" })).toHaveAttribute("aria-selected", "true");
  if (testInfo.project.name === "mobile-chromium") {
    await expect(page.locator(".seller-stock-mobile-list")).toBeVisible();
    await expect(page.locator(".seller-stock-manager .seller-desktop-table")).toBeHidden();
  }
  await capture(page, testInfo, "stocks-historique.png");

  await page.getByRole("tab", { name: "Inventaires" }).click();
  await expect(page.getByRole("tab", { name: "Inventaires" })).toHaveAttribute("aria-selected", "true");
  await capture(page, testInfo, "stocks-inventaires.png");

  await page.getByRole("tab", { name: "Fournisseurs" }).click();
  await expect(page.getByText("Ferme du Nord")).toBeVisible();
  await capture(page, testInfo, "stocks-fournisseurs.png");

  await page.getByRole("tab", { name: "Stock et alertes" }).click();
  await page.getByRole("button", { name: "Entrée / sortie" }).click();
  await expect(page.getByRole("heading", { name: "Mouvement de stock" })).toBeVisible();
  await page.locator(".seller-stock-modal select[name=\"product_id\"]").selectOption("11");
  await page.getByLabel("Opération").selectOption("receipt");
  await page.getByLabel("Quantité").fill("5");
  await page.getByLabel("Fournisseur").selectOption("4");
  await page.getByLabel("Motif").fill("Réception de recette navigateur");
  await capture(page, testInfo, "stocks-mouvement-ouvert.png");
  await page.locator(".seller-stock-modal").getByRole("button", { name: "Enregistrer", exact: true }).click();

  await expect(page.getByText("Entrée de stock enregistrée.")).toBeVisible();
  expect(apiState.createdMovements).toHaveLength(1);
  expect(apiState.createdMovements[0]).toMatchObject({
    product_id: 11,
    movement_type: "receipt",
    quantity: 5,
    supplier_id: 4,
  });
  expect(apiState.stock[0].quantity).toBe(29);

  await page.getByRole("tab", { name: "Historique" }).click();
  if (testInfo.project.name === "mobile-chromium") {
    await expect(page.locator(".seller-stock-mobile-list").getByText("Réception de recette navigateur")).toBeVisible();
  } else {
    await expect(page.locator(".seller-desktop-table").getByText("Réception de recette navigateur")).toBeVisible();
  }
  await capture(page, testInfo, "stocks-apres-mouvement.png");
  await expectNoHorizontalOverflow(page);
});

test("Ventes — composer un panier et enregistrer une vente en espèces", async ({ page, apiState }, testInfo) => {
  await navigateVendorSection(page, "Ventes & caisse");
  await expect(page.getByRole("heading", { name: "Historique des ventes" })).toBeVisible();
  const saleView = page.locator(testInfo.project.name === "mobile-chromium" ? ".seller-sale-card-list" : ".seller-desktop-table");
  await expect(saleView).toBeVisible();
  if (testInfo.project.name === "mobile-chromium") await expect(page.locator(".seller-desktop-table")).toBeHidden();
  await capture(page, testInfo, "ventes-historique.png");

  await page.getByRole("button", { name: "Nouvelle vente", exact: true }).first().click();
  await expect(page.getByRole("heading", { name: "Enregistrer une vente" })).toBeVisible();
  await page.getByLabel("Quantité").fill("2");
  await page.getByLabel("Moyen de paiement").selectOption("cash");
  await expect(page.locator(".seller-cart-grand-total strong")).toHaveText("6,40 €");
  await page.getByRole("button", { name: "Enregistrer", exact: true }).click();

  await expect.poll(() => apiState.createdSales.length).toBe(1);
  if (testInfo.project.name === "mobile-chromium") {
    await expect(page.locator(".seller-sale-card-list").getByText("V-E2E-001")).toBeVisible();
  } else {
    await expect(page.locator(".seller-desktop-table").getByText("V-E2E-001")).toBeVisible();
  }
  expect(apiState.createdSales[0]).toMatchObject({ payment_method: "cash" });
  expect(apiState.stock[0].quantity).toBe(22);
  await capture(page, testInfo, "ventes-apres-enregistrement.png");
  await expectNoHorizontalOverflow(page);
});
