import type { Product } from "../data";
import type { DemoSale } from "./demoModel";

export type OfflineDemoData = {
  products: Product[];
  sales: DemoSale[];
};

export type OfflineDemoStorage = "indexeddb" | "localStorage";

type StoredSnapshot = OfflineDemoData & {
  key: "seller-demo";
  schemaVersion: 1;
  updatedAt: string;
};

const DATABASE_NAME = "marche-connect-device";
const DATABASE_VERSION = 1;
const STORE_NAME = "snapshots";
const SNAPSHOT_KEY = "seller-demo";
const LOCAL_STORAGE_KEY = "marche-connect-offline-demo-v1";

function cloneData(data: OfflineDemoData): OfflineDemoData {
  return {
    products: data.products.map((product) => ({ ...product })),
    sales: data.sales.map((sale) => ({ ...sale })),
  };
}

function openDatabase(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    if (typeof indexedDB === "undefined") {
      reject(new Error("IndexedDB n'est pas disponible."));
      return;
    }
    const request = indexedDB.open(DATABASE_NAME, DATABASE_VERSION);
    request.onupgradeneeded = () => {
      if (!request.result.objectStoreNames.contains(STORE_NAME)) {
        request.result.createObjectStore(STORE_NAME, { keyPath: "key" });
      }
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error ?? new Error("Ouverture du stockage local impossible."));
    request.onblocked = () => reject(new Error("Fermez les autres onglets de Marché Connect puis réessayez."));
  });
}

function waitForTransaction(transaction: IDBTransaction): Promise<void> {
  return new Promise((resolve, reject) => {
    transaction.oncomplete = () => resolve();
    transaction.onerror = () => reject(transaction.error ?? new Error("Écriture locale impossible."));
    transaction.onabort = () => reject(transaction.error ?? new Error("Écriture locale annulée."));
  });
}

async function readIndexedSnapshot(database: IDBDatabase): Promise<StoredSnapshot | null> {
  const transaction = database.transaction(STORE_NAME, "readonly");
  const request = transaction.objectStore(STORE_NAME).get(SNAPSHOT_KEY) as IDBRequest<StoredSnapshot | undefined>;
  const [snapshot] = await Promise.all([
    new Promise<StoredSnapshot | null>((resolve, reject) => {
      request.onsuccess = () => resolve(request.result ?? null);
      request.onerror = () => reject(request.error ?? new Error("Lecture des données locales impossible."));
    }),
    waitForTransaction(transaction),
  ]);
  return snapshot?.schemaVersion === 1 ? snapshot : null;
}

async function writeIndexedSnapshot(database: IDBDatabase, data: OfflineDemoData): Promise<void> {
  const transaction = database.transaction(STORE_NAME, "readwrite");
  const snapshot: StoredSnapshot = {
    key: SNAPSHOT_KEY,
    schemaVersion: 1,
    updatedAt: new Date().toISOString(),
    ...cloneData(data),
  };
  transaction.objectStore(STORE_NAME).put(snapshot);
  await waitForTransaction(transaction);
}

function readLocalSnapshot(): OfflineDemoData | null {
  try {
    const raw = localStorage.getItem(LOCAL_STORAGE_KEY);
    if (!raw) return null;
    const value = JSON.parse(raw) as StoredSnapshot;
    if (value.schemaVersion !== 1 || !Array.isArray(value.products) || !Array.isArray(value.sales)) return null;
    return cloneData(value);
  } catch {
    return null;
  }
}

function writeLocalSnapshot(data: OfflineDemoData): void {
  const snapshot: StoredSnapshot = {
    key: SNAPSHOT_KEY,
    schemaVersion: 1,
    updatedAt: new Date().toISOString(),
    ...cloneData(data),
  };
  localStorage.setItem(LOCAL_STORAGE_KEY, JSON.stringify(snapshot));
}

export async function loadOfflineDemoData(fixtures: OfflineDemoData): Promise<{
  data: OfflineDemoData;
  storage: OfflineDemoStorage;
}> {
  try {
    const database = await openDatabase();
    try {
      const existing = await readIndexedSnapshot(database);
      if (existing) return { data: cloneData(existing), storage: "indexeddb" };
      await writeIndexedSnapshot(database, fixtures);
      return { data: cloneData(fixtures), storage: "indexeddb" };
    } finally {
      database.close();
    }
  } catch {
    const existing = readLocalSnapshot();
    if (existing) return { data: existing, storage: "localStorage" };
    writeLocalSnapshot(fixtures);
    return { data: cloneData(fixtures), storage: "localStorage" };
  }
}

export async function saveOfflineDemoData(data: OfflineDemoData): Promise<OfflineDemoStorage> {
  try {
    const database = await openDatabase();
    try {
      await writeIndexedSnapshot(database, data);
      return "indexeddb";
    } finally {
      database.close();
    }
  } catch (indexedDbError) {
    try {
      writeLocalSnapshot(data);
      return "localStorage";
    } catch {
      throw indexedDbError instanceof Error
        ? indexedDbError
        : new Error("Impossible de conserver les données sur cet appareil.");
    }
  }
}

export async function resetOfflineDemoData(fixtures: OfflineDemoData): Promise<OfflineDemoStorage> {
  return saveOfflineDemoData(fixtures);
}
