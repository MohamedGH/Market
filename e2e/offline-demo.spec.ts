import { expect, test } from "@playwright/test";

test("mode fixtures : créer une vente hors réseau et la retrouver après rechargement", async ({ page, context }) => {
  await page.goto("/");
  await expect(page.getByRole("button", { name: "Ouvrir le mode hors ligne avec fixtures locales" })).toBeVisible();
  await page.getByRole("button", { name: "Ouvrir le mode hors ligne avec fixtures locales" }).click();
  await expect(page.getByRole("heading", { name: "Bonjour Mohamed" })).toBeVisible();

  await page.evaluate(async () => {
    if (!("serviceWorker" in navigator)) throw new Error("Service worker indisponible.");
    await navigator.serviceWorker.ready;
    if (!navigator.serviceWorker.controller) {
      await new Promise<void>((resolve, reject) => {
        const timeout = window.setTimeout(() => reject(new Error("Le service worker n'a pas pris le contrôle de la page.")), 5000);
        navigator.serviceWorker.addEventListener("controllerchange", () => {
          window.clearTimeout(timeout);
          resolve();
        }, { once: true });
      });
    }
    const cache = await caches.open("market-connect-shell-v3");
    if (!(await cache.match("/"))) throw new Error("La page d'accueil n'a pas été mise en cache.");
  });

  await context.setOffline(true);
  if ((page.viewportSize()?.width ?? 1200) <= 700) {
    await page.locator(".demo-mobile-nav").getByRole("button", { name: "Caisse" }).click();
  } else {
    await page.getByRole("button", { name: "Ventes & caisse", exact: true }).click();
  }

  await page.getByRole("button", { name: "Nouvelle vente", exact: true }).click();
  await page.getByLabel("Produit").selectOption("P-001");
  await page.getByLabel("Quantité").fill("2");
  await page.getByLabel("Paiement").selectOption({ label: "Espèces" });
  await page.getByRole("button", { name: "Enregistrer localement" }).click();

  if ((page.viewportSize()?.width ?? 1200) <= 700) {
    await page.locator(".demo-mobile-nav").getByRole("button", { name: "Stocks" }).click();
  } else {
    await page.getByRole("button", { name: "Gestion des stocks", exact: true }).click();
  }
  await expect(page.getByRole("row").filter({ hasText: "Tomates anciennes" }).getByText("16 kg")).toBeVisible();

  await page.reload();
  await expect(page.getByRole("heading", { name: "Bonjour Mohamed" })).toBeVisible();
  if ((page.viewportSize()?.width ?? 1200) <= 700) {
    await page.locator(".demo-mobile-nav").getByRole("button", { name: "Stocks" }).click();
  } else {
    await page.getByRole("button", { name: "Gestion des stocks", exact: true }).click();
  }
  await expect(page.getByRole("row").filter({ hasText: "Tomates anciennes" }).getByText("16 kg")).toBeVisible();
  await context.setOffline(false);
});
