export type OfflineSalePayload = {
  market_id?: number;
  items: Array<{ product_id: number; quantity: number; unit_price: number; cost_price: number }>;
  discount_total?: number;
  payment_method: "cash" | "card" | "transfer" | "other";
  sold_at: string;
  idempotency_key: string;
};

export type OfflineStockPayload = {
  product_id: number;
  movement_type: "receipt" | "adjustment";
  quantity: number;
  reason: string | null;
  idempotency_key: string;
};

export type OfflineLossPayload = {
  market_id?: number;
  product_id: number;
  loss_type: "unsold" | "spoiled" | "damaged" | "other";
  quantity: number;
  unit_cost: number;
  notes: string | null;
  occurred_at: string;
  idempotency_key: string;
};

export type OfflineExpensePayload = {
  category: string;
  label: string;
  amount: number;
  spent_on: string;
  idempotency_key: string;
};

export type OfflineOperation = {
  id: string;
  vendorId: number;
  kind: "sale" | "stock" | "loss" | "expense";
  payload: OfflineSalePayload | OfflineStockPayload | OfflineLossPayload | OfflineExpensePayload;
  createdAt: string;
  status: "pending" | "failed";
  error?: string;
};

export type VendorSnapshot = {
  key: string;
  updatedAt: string;
  products: unknown[];
  stock: unknown[];
  movements: unknown[];
  sales: unknown[];
  losses: unknown[];
  expenses: unknown[];
  dashboard: unknown;
};

const DATABASE_NAME = "marche-connect-offline";
const DATABASE_VERSION = 1;
const OPERATIONS_STORE = "operations";
const SNAPSHOTS_STORE = "snapshots";

function openDatabase(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    if (!("indexedDB" in window)) {
      reject(new Error("Le stockage hors connexion n'est pas disponible dans ce navigateur."));
      return;
    }

    const request = window.indexedDB.open(DATABASE_NAME, DATABASE_VERSION);
    request.onupgradeneeded = () => {
      const database = request.result;
      if (!database.objectStoreNames.contains(OPERATIONS_STORE)) {
        database.createObjectStore(OPERATIONS_STORE, { keyPath: "id" });
      }
      if (!database.objectStoreNames.contains(SNAPSHOTS_STORE)) {
        database.createObjectStore(SNAPSHOTS_STORE, { keyPath: "key" });
      }
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error ?? new Error("Ouverture du stockage local impossible."));
    request.onblocked = () => reject(new Error("Le stockage local est bloqué par un autre onglet."));
  });
}

function transactionDone(transaction: IDBTransaction): Promise<void> {
  return new Promise((resolve, reject) => {
    transaction.oncomplete = () => resolve();
    transaction.onerror = () => reject(transaction.error ?? new Error("Échec du stockage local."));
    transaction.onabort = () => reject(transaction.error ?? new Error("Transaction locale annulée."));
  });
}

export async function enqueueOfflineOperation(operation: OfflineOperation): Promise<void> {
  const database = await openDatabase();
  try {
    const transaction = database.transaction(OPERATIONS_STORE, "readwrite");
    transaction.objectStore(OPERATIONS_STORE).put(operation);
    await transactionDone(transaction);
  } finally {
    database.close();
  }
}

export async function listOfflineOperations(vendorId: number): Promise<OfflineOperation[]> {
  const database = await openDatabase();
  try {
    const transaction = database.transaction(OPERATIONS_STORE, "readonly");
    const request = transaction.objectStore(OPERATIONS_STORE).getAll() as IDBRequest<OfflineOperation[]>;
    const [operations] = await Promise.all([
      new Promise<OfflineOperation[]>((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error ?? new Error("Lecture de la file hors connexion impossible."));
      }),
      transactionDone(transaction),
    ]);
    return operations
      .filter((operation) => operation.vendorId === vendorId)
      .sort((left, right) => left.createdAt.localeCompare(right.createdAt));
  } finally {
    database.close();
  }
}

export async function removeOfflineOperation(id: string): Promise<void> {
  const database = await openDatabase();
  try {
    const transaction = database.transaction(OPERATIONS_STORE, "readwrite");
    transaction.objectStore(OPERATIONS_STORE).delete(id);
    await transactionDone(transaction);
  } finally {
    database.close();
  }
}

export async function failOfflineOperation(id: string, error: string): Promise<void> {
  const database = await openDatabase();
  try {
    const transaction = database.transaction(OPERATIONS_STORE, "readwrite");
    const store = transaction.objectStore(OPERATIONS_STORE);
    const request = store.get(id) as IDBRequest<OfflineOperation | undefined>;
    request.onsuccess = () => {
      if (request.result) {
        store.put({ ...request.result, status: "failed", error });
      }
    };
    await transactionDone(transaction);
  } finally {
    database.close();
  }
}

export async function retryOfflineOperations(vendorId: number): Promise<void> {
  const operations = await listOfflineOperations(vendorId);
  const database = await openDatabase();
  try {
    const transaction = database.transaction(OPERATIONS_STORE, "readwrite");
    const store = transaction.objectStore(OPERATIONS_STORE);
    for (const operation of operations) {
      if (operation.status === "failed") {
        store.put({ ...operation, status: "pending", error: undefined });
      }
    }
    await transactionDone(transaction);
  } finally {
    database.close();
  }
}

export async function saveVendorSnapshot(snapshot: VendorSnapshot): Promise<void> {
  const database = await openDatabase();
  try {
    const transaction = database.transaction(SNAPSHOTS_STORE, "readwrite");
    transaction.objectStore(SNAPSHOTS_STORE).put(snapshot);
    await transactionDone(transaction);
  } finally {
    database.close();
  }
}

export async function loadVendorSnapshot(key: string): Promise<VendorSnapshot | null> {
  const database = await openDatabase();
  try {
    const transaction = database.transaction(SNAPSHOTS_STORE, "readonly");
    const request = transaction.objectStore(SNAPSHOTS_STORE).get(key) as IDBRequest<VendorSnapshot | undefined>;
    const [snapshot] = await Promise.all([
      new Promise<VendorSnapshot | null>((resolve, reject) => {
        request.onsuccess = () => resolve(request.result ?? null);
        request.onerror = () => reject(request.error ?? new Error("Lecture du cache vendeur impossible."));
      }),
      transactionDone(transaction),
    ]);
    return snapshot;
  } finally {
    database.close();
  }
}
