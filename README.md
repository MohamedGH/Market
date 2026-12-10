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
- Paiements par carte avec Stripe Connect Express et Stripe Terminal : onboarding vendeur, association du lecteur et suivi serveur de l'autorisation/capture.
- Boutique consommateur /shop : catalogue public, panier séparé par vendeur et redirection vers Stripe Checkout.
- Stripe Connect Express pour les vendeurs, paiements marketplace et commission Market configurable.
- Réservation temporaire des stocks, création de la vente après confirmation du paiement et remboursement automatique en cas de conflit de stock.
- Tableau de bord et résultat estimé à partir des données enregistrées.

La boutique consommateur /shop est connectée au catalogue, aux commandes et aux paiements Stripe Checkout. Les espaces organisateur et administration restent des aperçus de démonstration.


## Commandes fournisseurs et réapprovisionnement

Le portail vendeur propose un module d'approvisionnement rattaché à la gestion des stocks :

- Les propositions de réapprovisionnement utilisent le seuil défini par emplacement, un objectif de deux fois ce seuil et les quantités encore attendues sur les commandes ouvertes.
- Les fiches fournisseur peuvent associer des références fournisseur à des produits, avec prix indicatif, quantité minimale, délai d'approvisionnement et fournisseur préféré.
- Les bons de commande sont créés en brouillon, puis confirmés comme commandés après leur transmission. Ils sont liés à un dépôt central ou à un marché précis.
- Les livraisons peuvent être enregistrées en plusieurs réceptions. Chaque réception est atomique, contrôlée contre le reliquat de commande et protégée contre les doubles soumissions par une clé d'idempotence.
- Chaque réception met à jour le stock de l'emplacement prévu, le coût d'achat courant du produit et l'historique des prix réellement reçus par fournisseur.
- Une commande déjà réceptionnée ou partiellement réceptionnée ne peut pas être annulée via le parcours standard.

Les commandes sont accessibles depuis « Commandes fournisseurs » dans l'espace vendeur. Les données sont propres à chaque vendeur et les marchés de livraison doivent être associés à son compte.

## Stack

- Frontend : React 19, TypeScript, Vite 8.
- API : Laravel 13, PHP 8.4 (conteneur Docker) et Laravel Sanctum.
- Données : PostgreSQL (PostGIS prêt pour les données géographiques).
- Cache et files : Redis.
- Recherche : Meilisearch.
- Développement local : Docker Compose.

## Installation locale — Windows / PowerShell

Prérequis sur Windows : Docker Desktop (moteur Linux démarré), Git, Node.js 22.12+ et Corepack. **PHP et Composer ne sont pas à installer sur Windows** : PHP 8.4, Composer 2 et les extensions nécessaires sont fournis par l'image Docker de l'API.

### 1. Préparer le dépôt et les fichiers d'environnement

À la racine du dépôt :

~~~powershell
corepack enable
corepack prepare pnpm@10.8.1 --activate
pnpm install

if (!(Test-Path ".env")) {
    Copy-Item ".env.example" ".env"
}
if (!(Test-Path "apps/api/.env")) {
    Copy-Item "apps/api/.env.example" "apps/api/.env"
}
~~~

Le fichier `apps/api/.env` est configuré pour Docker Compose : Laravel contacte PostgreSQL sur `postgres:5432` et Redis sur `redis:6379`. Si tu réutilises un ancien fichier `apps/api/.env`, vérifie ces deux valeurs ; le service API force également ces noms d'hôtes dans son environnement Docker. Depuis Windows, le frontend utilise l'API publiée sur `http://127.0.0.1:8000/api`.

### 2. Construire l'image PHP 8.4 et démarrer les services de données

~~~powershell
docker compose build api
docker compose up -d postgres redis meilisearch
docker compose ps
~~~

Le premier build installe PHP 8.4, Composer 2 et les extensions PHP requises, notamment `pdo_pgsql`, `pdo_sqlite`, `redis`, `curl`, `intl`, `mbstring` et `zip`.

### 3. Installer Laravel dans le conteneur

~~~powershell
docker compose run --rm --no-deps api composer install --no-interaction --prefer-dist
docker compose run --rm --no-deps api php artisan key:generate
docker compose up -d api
docker compose exec api php artisan migrate --seed
~~~

Les commandes Composer et Artisan s'exécutent dans le conteneur PHP : aucun binaire PHP ou Composer local n'est utilisé.

### 4. Démarrer le frontend React

Dans un deuxième terminal PowerShell, à la racine du dépôt :

~~~powershell
pnpm dev
~~~

Ouvrir http://localhost:5173, puis créer le compte vendeur depuis l'écran d'inscription. L'API est disponible sur http://127.0.0.1:8000/api et son endpoint de santé sur http://127.0.0.1:8000/up.

### Commandes Docker utiles

~~~powershell
# Voir l'état des conteneurs
docker compose ps

# Lire les journaux de l'API
docker compose logs -f api

# Exécuter une commande Artisan ou Composer
docker compose exec api php artisan about
docker compose exec api composer show

# Appliquer les migrations après une mise à jour
docker compose exec api php artisan migrate

# Arrêter les conteneurs sans supprimer les données persistantes
docker compose down
~~~

Les volumes Docker conservent les données PostgreSQL, Redis et Meilisearch après `docker compose down`. **Ne lance pas `docker compose down -v` sauf si tu souhaites supprimer définitivement ces données locales.**

Pour un autre hôte ou port API, modifier `VITE_API_URL` dans le fichier `.env` à la racine puis redémarrer Vite. Si tu choisis exceptionnellement d'exécuter PHP directement sur Windows, remplace alors `DB_HOST` et `REDIS_HOST` par `127.0.0.1` dans `apps/api/.env`.


## Paiements par carte — Stripe Connect + Terminal

Le portail vendeur intègre un parcours de paiement par carte avec Stripe :

- Chaque vendeur crée ou rattache son propre compte Stripe Express depuis « Paiements Stripe ».
- Le vendeur renseigne l'adresse de l'emplacement du lecteur et associe un lecteur Stripe Terminal compatible.
- La caisse crée une session serveur sur le compte connecté du vendeur, en euros, avec le type de paiement `card_present` et une capture manuelle.
- Le serveur vérifie de nouveau le stock avant la capture. La vente et les mouvements de stock ne sont créés qu'après confirmation de la capture par Stripe.
- Le statut du lecteur et du paiement est vérifié côté serveur et peut aussi être actualisé par webhook signé.
- Un refus peut être relancé avec le même PaymentIntent. En cas de conflit de stock avant capture, l'autorisation est annulée ; si Stripe a déjà confirmé le paiement, un remboursement est demandé.

### Préparer Stripe en mode test

1. Créez/activez un compte de plateforme Stripe et activez Connect ainsi que Terminal. Utilisez d'abord les clés de test.
2. Dans `apps/api/.env`, renseignez les valeurs suivantes. Ne mettez jamais la clé secrète dans le frontend ou dans un dépôt Git :

~~~dotenv
STRIPE_SECRET_KEY=sk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...
STRIPE_FRONTEND_URL=http://localhost:5173
~~~

3. Rechargez la configuration Laravel avec `docker compose exec api php artisan config:clear`.
4. Pour le développement local, installez Stripe CLI puis lancez dans un terminal :

~~~powershell
stripe listen --forward-to http://127.0.0.1:8000/api/webhooks/stripe
~~~

Copiez le secret de signature `whsec_...` affiché par Stripe CLI dans `STRIPE_WEBHOOK_SECRET`, puis redémarrez Laravel. En production, configurez le webhook Stripe vers `https://VOTRE_API/api/webhooks/stripe` et abonnez-le au minimum aux événements `account.updated`, `terminal.reader.action_succeeded`, `terminal.reader.action_failed`, `terminal.reader.action_updated` et `payment_intent.succeeded`.

5. Depuis un compte vendeur, ouvrez « Paiements Stripe », terminez l'onboarding Express, créez l'emplacement du terminal et associez le code d'enregistrement du lecteur.
6. Utilisez un lecteur intelligent compatible avec le mode server-driven, par exemple Stripe Reader S700, connecté à Internet. Vérifiez dans l'espace vendeur que son état est `online`, puis effectuez un paiement de test.

Le paiement par terminal nécessite une connexion Internet : il n'est pas ajouté à la file de caisse hors connexion. Les espèces, virements et autres moyens non connectés à un prestataire restent des déclarations vendeur. Le code Stripe est intégré, mais le compte de plateforme, les clés, le webhook, les vérifications d'identité du vendeur et le lecteur physique doivent être configurés pour pouvoir encaisser réellement.

## Paiements en ligne — Stripe Checkout + Connect

La boutique publique est accessible sur http://localhost:5173/shop. Les clients peuvent parcourir les produits publiés des vendeurs activés, composer un panier et payer via la page Checkout hébergée par Stripe.

Chaque paiement est rattaché à un seul vendeur. Le client valide donc une commande et un Checkout par vendeur. Stripe Checkout prend en charge la saisie des informations de carte ; Market ne manipule ni ne conserve les numéros de carte.

Le modèle Connect est celui des destination charges : le paiement est créé par la plateforme, transféré au compte Express du vendeur et peut inclure une commission Market. Le taux de commission est désactivé par défaut (0 %) et configurable dans l'API avec STRIPE_PLATFORM_FEE_PERCENT. Les frais Stripe restent soumis au contrat du compte de plateforme.

### Configuration et mise en service

1. Activez Stripe Checkout et Stripe Connect sur le compte de plateforme Market.
2. Dans apps/api/.env, configurez les clés de test :

~~~dotenv
STRIPE_SECRET_KEY=sk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...
STRIPE_FRONTEND_URL=http://localhost:5173
STRIPE_PLATFORM_FEE_PERCENT=0
~~~

3. Depuis apps/api, appliquez la migration et rechargez la configuration :

~~~powershell
docker compose exec api php artisan migrate
docker compose exec api php artisan config:clear
~~~

4. Pour recevoir les événements Stripe en local, installez Stripe CLI puis exécutez :

~~~powershell
stripe listen --forward-to http://127.0.0.1:8000/api/webhooks/stripe
~~~

Copiez le whsec_... affiché par la CLI dans STRIPE_WEBHOOK_SECRET, puis redémarrez Laravel. En production, configurez le webhook vers https://VOTRE_API/api/webhooks/stripe.

Abonnez le webhook aux événements suivants : account.updated, checkout.session.completed, checkout.session.expired, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed et refund.updated. Conservez également les événements terminal.reader.action_succeeded, terminal.reader.action_failed, terminal.reader.action_updated et payment_intent.succeeded utilisés par Stripe Terminal.

5. Le vendeur ouvre « Paiements Stripe » et termine l'onboarding Connect Express. Il doit avoir charges_enabled et payouts_enabled activés pour recevoir des commandes.
6. Il publie ses produits dans son catalogue. Ils deviennent visibles dans /shop lorsque son compte Connect peut encaisser.

### Parcours de commande

- L'API recalcule chaque prix depuis le catalogue : les prix envoyés par le navigateur ne sont jamais utilisés.
- Les commandes en attente réservent temporairement le stock jusqu'à la fin de la session Checkout (45 minutes).
- La vente et les sorties de stock ne sont créées qu'après vérification du paiement confirmé par Stripe, par webhook signé ou synchronisation serveur au retour du client.
- Si le stock a été vendu au comptoir pendant que le client payait, Market demande un remboursement avec annulation du transfert au vendeur et restitution de la commission de plateforme.
- Le vendeur suit les commandes et les coordonnées fournies par les clients dans « Commandes en ligne ».

Pour les articles vendus au poids (kg ou litre), les quantités décimales sont enregistrées ; Stripe reçoit le montant total arrondi au centime, avec la quantité et l'unité indiquées dans le détail de ligne. Les produits à l'unité/lot restent commandés en quantités entières.

Les remboursements manuels depuis un écran vendeur, les frais de livraison, le choix du lieu et du créneau de retrait, les notifications de préparation et le rapprochement comptable ne sont pas encore inclus.

Sécurité : les clés Stripe sont uniquement côté Laravel ; ne publiez jamais sk_test_..., sk_live_... ou whsec_... dans GitHub ou dans le frontend. Testez intégralement avec les clés de test avant d'activer les paiements réels.

## Gestion avancée des stocks

Le module « Stocks » de l'espace vendeur gère le dépôt central du commerçant et un emplacement distinct pour chaque marché auquel il est associé.

### Fonctionnalités

- **Entrées, sorties et ajustements** : quantités décimales, motif de mouvement, fournisseur associé aux réceptions et blocage des sorties qui rendraient le stock négatif.
- **Alertes de seuil** : seuil configurable par produit et par emplacement, liste des références à réapprovisionner et quantité suggérée.
- **Inventaires physiques** : création d'un inventaire à partir du stock théorique, saisie des quantités comptées, comparaison des écarts et clôture avec régularisation historisée.
- **Fournisseurs** : coordonnées, contact, notes, compteur de réceptions ; l'archivage conserve les liens historiques.
- **Multi-marchés** : dépôt central vendeur, stocks distincts par marché et transferts atomiques du dépôt vers un marché, d'un marché vers un autre ou retour au dépôt.
- **Historique** : reçus, sorties, ventes, pertes, inventaires et transferts sont horodatés et filtrables par emplacement.
- **Cohérence des ventes** : les ventes comptoir, les pertes et les paiements Terminal associés à un marché débitent son stock propre. Les opérations du dépôt central continuent à débiter le dépôt central.
- **Concurrence et doublons** : transactions SQL, verrouillage des lignes stock et clés d'idempotence pour empêcher les doubles écritures lors d'une nouvelle tentative.

### Utilisation

Dans l'espace vendeur, ouvrir « Stocks », puis choisir « Dépôt central vendeur » ou un marché associé. Les seuils sont indépendants pour chaque emplacement. Pour approvisionner un marché, enregistrer une entrée dans son stock ou transférer les quantités depuis le dépôt central.

L'onglet « Inventaires » crée un brouillon avec le stock théorique à la date de démarrage. Il faut renseigner le comptage de chaque produit, enregistrer les quantités, puis clôturer l'inventaire. La clôture applique les écarts au stock et crée un mouvement de régularisation ; un inventaire clôturé ne peut plus être modifié.

Les fournisseurs sont propres au compte vendeur. Une réception peut être liée à l'un d'eux ; l'archivage d'un fournisseur ne supprime pas les anciennes réceptions.

### Routes API privées

- GET /api/vendor/{vendor}/markets — marchés associés au vendeur.
- GET /api/vendor/{vendor}/stock?market_id={id} — stock du dépôt central (sans paramètre) ou d'un marché associé.
- GET /api/vendor/{vendor}/stock/alerts?market_id={id} — alertes de seuil de l'emplacement.
- PATCH /api/vendor/{vendor}/stock/{product}/threshold — modifier le seuil d'un produit et d'un emplacement.
- GET et POST /api/vendor/{vendor}/stock/movements — historique, entrées, sorties et ajustements.
- POST /api/vendor/{vendor}/stock/transfers — transfert entre le dépôt et les marchés associés.
- GET et POST /api/vendor/{vendor}/stock/inventories — lister/créer les inventaires.
- GET /api/vendor/{vendor}/stock/inventories/{inventory} — détail et comptage.
- PATCH /api/vendor/{vendor}/stock/inventories/{inventory}/counts — enregistrer les quantités physiques.
- POST /api/vendor/{vendor}/stock/inventories/{inventory}/finalize — clôturer et appliquer les écarts.
- GET et POST /api/vendor/{vendor}/suppliers, PATCH et DELETE /api/vendor/{vendor}/suppliers/{supplier} — fournisseurs.

market_id doit désigner un marché associé au vendeur. Les routes stock n'exposent jamais le stock d'un autre vendeur ; les transferts et ventes valident également l'appartenance du marché.

### Mise à niveau locale

Après avoir récupéré les changements, exécuter ces commandes depuis le dossier racine du dépôt :

~~~powershell
docker compose exec api php artisan migrate
docker compose exec api php artisan optimize:clear
~~~

Cette migration ajoute les tables et colonnes nécessaires sans effacer les stocks existants. Les stocks du dépôt central restent dans les emplacements vendor déjà utilisés ; les emplacements market sont alimentés par transfert ou entrée de stock.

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
- GET /api/marketplace/products — catalogue public éligible au Checkout.
- POST /api/marketplace/vendors/{vendor}/checkout — créer ou reprendre un Checkout pour un vendeur.
- GET /api/marketplace/checkout/{session_id} — vérifier le résultat de la session Stripe.
- GET /api/vendor/{vendor}/online-orders — consulter les commandes marketplace (authentification vendeur obligatoire).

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
5. Les paiements par carte Terminal ne sont marqués comme encaissés qu'après confirmation de capture de Stripe. Les choix espèces, virement et autre restent des déclarations.
6. Les clés Stripe et le secret webhook sont des secrets serveur ; ils ne doivent jamais être publiés.
7. Le résultat affiché est une estimation opérationnelle, pas une comptabilité ou un calcul de bénéfice fiscal.

## Tests

~~~powershell
pnpm typecheck
pnpm test
pnpm build
docker compose exec api composer validate --strict --no-check-publish
docker compose exec api composer install --no-interaction --prefer-dist
docker compose exec api composer test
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
- Expédition, retraits, créneaux, notifications et gestion des remboursements depuis l'interface.
- Espace consommateur, organisateur et administration connectés.
- Fidélité, notifications, cartes et fonctions IA.

Voir ROADMAP.md, docs/PRODUCT_SPEC.md, docs/technical/API.md et CONTRIBUTING.md.

## Licence

À définir avant toute distribution commerciale.
