# Marché Connect

Plateforme SaaS et marketplace dédiée aux marchés et commerçants ambulants.

Le dépôt contient désormais un premier **espace vendeur connecté** à l'API Laravel :
- Authentification et création du profil professionnel.
- Catalogue de produits avec prix de vente, coût d'achat et publication.
- Stocks, seuils d'alerte et historique des mouvements.
- Caisse multi-produits : plusieurs articles, quantités, remises et moyens de paiement déclarés.
- Export CSV de l'historique des ventes, y compris les opérations locales en attente.
- Déclaration des pertes et invendus avec contrôle de stock.
- Saisie des dépenses professionnelles.
- Mode hors connexion complet pour ventes, mouvements de stock, pertes et dépenses, avec synchronisation différée idempotente.
- Tableau de bord et résultat estimé à partir des données enregistrées.

Les espaces consommateur, organisateur et administration sont encore des aperçus de démonstration ; leurs API métier ne sont pas encore implémentées.

## Stack

- Frontend : React 19, TypeScript, Vite 8.
- API : Laravel 13, PHP 8.3+ et Laravel Sanctum.
- Données : PostgreSQL (PostGIS prêt pour les données géographiques).
- Cache et files : Redis.
- Recherche : Meilisearch.
- Développement local : Docker Compose.

## Installation locale — Windows / PowerShell

Prérequis : Git, Node.js 22+, pnpm 10+, PHP 8.3+, Composer 2 et Docker Desktop.

À la racine du dépôt :

~~~powershell
corepack enable
pnpm install
Copy-Item .env.example .env
docker compose up -d postgres redis meilisearch
~~~

Configurer ensuite l'API :

~~~powershell
cd apps/api
Copy-Item .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed
php artisan serve
~~~

Dans un deuxième terminal, à la racine :

~~~powershell
pnpm dev
~~~

Ouvrir http://localhost:5173, puis créer le compte vendeur depuis l'écran d'inscription. L'API est disponible sur http://127.0.0.1:8000/api.

Pour un autre hôte ou port API, modifier VITE_API_URL dans le fichier .env à la racine puis redémarrer Vite.

## Principales routes API

- POST /api/auth/register — créer un compte et un profil vendeur.
- POST /api/auth/login — connexion.
- GET /api/auth/me — compte courant.
- POST /api/auth/logout — révoquer le jeton courant.
- /api/vendor/{vendor}/products — catalogue vendeur.
- /api/vendor/{vendor}/stock et /stock/movements — stocks et historique.
- /api/vendor/{vendor}/sales — ventes et caisse.
- /api/vendor/{vendor}/losses — pertes et invendus.
- /api/vendor/{vendor}/expenses — frais professionnels.
- /api/vendor/{vendor}/dashboard — indicateurs du jour.

Les routes privées nécessitent un jeton Sanctum dans l'en-tête Authorization: Bearer. Les droits sont vérifiés sur le propriétaire du profil vendeur.

## Mode hors connexion vendeur

Après une première ouverture avec connexion, le navigateur conserve une copie locale du catalogue et des stocks. Les ventes multi-produits, mouvements de stock, pertes et dépenses sont d'abord enregistrés dans IndexedDB sur l'appareil, puis envoyés à l'API dès le retour du réseau (événement `online`, retour dans l'onglet ou action manuelle). Le service worker met en cache l'application web pour permettre son rechargement hors connexion.

Les opérations sont synchronisées dans leur ordre de saisie. Chaque opération garde sa clé UUID d'idempotence ; une nouvelle tentative ne doit donc pas créer une deuxième vente, un deuxième mouvement, une deuxième perte ou une deuxième dépense. Les ventes hors ligne conservent leurs prix de ligne, coûts d'achat, remise et heure de vente ; les pertes conservent également leur heure de déclaration.

En cas de conflit métier (par exemple stock devenu insuffisant sur le serveur), la file s'arrête à cette opération et la signale comme « à vérifier ». Les opérations suivantes restent en attente jusqu'à résolution puis nouvelle tentative. La création et la modification des produits nécessitent encore une connexion. Le cache local est propre au navigateur et à l'appareil ; il ne remplace pas une sauvegarde serveur ni une caisse certifiée.

## Règles importantes

1. Chaque modification de stock crée un mouvement historisé.
2. Les ventes et pertes diminuent le stock dans une transaction SQL.
3. Les ventes utilisent une clé d'idempotence pour empêcher les doubles écritures lors d'une nouvelle tentative avec la même clé.
4. Le coût d'achat est copié dans chaque ligne de vente : les changements de prix d'achat futurs ne réécrivent pas la rentabilité historique.
5. Le moyen de paiement indiqué dans la caisse est une saisie déclarative. Aucun terminal ni prestataire bancaire n'est connecté à ce stade.
6. Le résultat affiché est une estimation opérationnelle, pas une comptabilité ou un calcul de bénéfice fiscal.

## Tests

~~~powershell
pnpm typecheck
pnpm test
pnpm build
cd apps/api
composer validate --strict --no-check-publish
composer install
composer test
~~~

GitHub Actions exécute les contrôles frontend et backend à chaque push sur main.

## Structure

~~~text
apps/
  web/                 Portail React vendeur + aperçus des autres espaces
  api/                 API Laravel et domaines métier
packages/
  shared/              Types partagés
docs/
  product/             Spécification produit
  technical/           Architecture et contrat API
.github/workflows/     CI
~~~

## Étapes à venir

- Sessions de caisse, tickets, remboursements et clôtures de caisse.
- Sessions de caisse, tickets, remboursements et clôtures de caisse.
- Commandes et paiements marketplace.
- Espace consommateur, organisateur et administration connectés.
- Fidélité, notifications, cartes et fonctions IA.

Voir ROADMAP.md, docs/PRODUCT_SPEC.md, docs/technical/API.md et CONTRIBUTING.md.

## Licence

À définir avant toute distribution commerciale.
