# Architecture technique

## Découpage
Monolithe modulaire Laravel exposant une API REST. React et les futures applications Capacitor consomment le même contrat. Domaines : Identity, Vendors, Catalog, Inventory, Sales, Markets, Marketplace, Orders, Loyalty, Billing et Administration.

## Frontend
- React + TypeScript strict + Vite.
- Application responsive avec navigation par rôle.
- Client API centralisé et contrats partagés dans `packages/shared`.
- IndexedDB pour le cache web ; SQLite via Capacitor pour les opérations mobiles critiques.
- Service worker à ajouter pour le shell offline et les ressources statiques.
- Les données locales ne constituent jamais une preuve de paiement.

## Backend
- Laravel 13, PHP 8.3+.
- Contrôleurs fins, Form Requests, Policies, Resources et services applicatifs.
- PostgreSQL comme source de vérité.
- PostGIS pour les recherches de proximité et les géométries de marchés.
- Redis pour cache, limitation de débit et files.
- Meilisearch pour la recherche, alimentée de façon asynchrone.
- Stockage compatible S3 pour photos et justificatifs.

## Isolation et autorisations
Chaque ressource privée porte son propriétaire ou son périmètre organisationnel. Les Policies vérifient le vendeur ou l'organisateur courant. Les identifiants transmis par le client ne remplacent jamais le contrôle d'accès serveur. Les listes sont filtrées côté serveur.

## Synchronisation offline-first
1. Une mutation locale possède un UUID, un type, une charge utile, une date et un état.
2. Le client pousse les mutations par lots avec une clé d'idempotence.
3. Le serveur stocke l'identifiant traité et renvoie le résultat canonique.
4. Les conflits de stock sont signalés ; aucune écriture ne doit écraser silencieusement un mouvement.
5. Paiements et actions externes nécessitent un état de confirmation serveur.

## Observabilité
Logs structurés avec identifiant de corrélation, mesures API et files, suivi des erreurs de synchronisation et webhooks, sauvegardes PostgreSQL chiffrées et tests réguliers de restauration.
