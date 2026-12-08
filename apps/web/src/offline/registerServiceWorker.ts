export async function registerOfflineAppShell(): Promise<void> {
  if (!("serviceWorker" in navigator)) return;

  try {
    const registration = await navigator.serviceWorker.register("/sw.js", { scope: "/" });
    const cacheLoadedAssets = () => {
      const urls = performance.getEntriesByType("resource")
        .map((entry) => entry.name)
        .filter((value) => {
          try {
            const url = new URL(value);
            return url.origin === window.location.origin &&
              !url.pathname.startsWith("/api/") &&
              /\.(js|css|woff2?|svg|png|webp)(\?|$)/i.test(url.pathname + url.search);
          } catch {
            return false;
          }
        });
      (registration.active ?? registration.waiting ?? registration.installing)
        ?.postMessage({ type: "CACHE_URLS", urls });
    };

    if (navigator.serviceWorker.controller) cacheLoadedAssets();
    navigator.serviceWorker.addEventListener("controllerchange", cacheLoadedAssets, { once: true });
    window.addEventListener("load", cacheLoadedAssets, { once: true });
  } catch {
    // Offline sales remain protected by IndexedDB even if service workers are unavailable.
  }
}
