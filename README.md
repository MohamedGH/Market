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

### Prérequis

Sur Windows, installe uniquement Docker Desktop avec le moteur Linux démarré, Git, Node.js 22.12 ou supérieur et Corepack. PHP et Composer ne sont pas à installer sur Windows : l'image Docker de l'API fournit PHP 8.4, Composer 2 et les extensions nécessaires.

### 1. Télécharger le dépôt

~~~powershell
cd $HOME
git clone https://github.com/MohamedGH/Market.git
cd "$HOME\Market"
~~~

Si le dépôt existe déjà :

~~~powershell
cd "$HOME\Market"
git pull origin main
~~~

### 2. Activer pnpm

~~~powershell
corepack enable
corepack prepare pnpm@10.8.1 --activate
pnpm --version
~~~

La version attendue est 10.8.1. Si Corepack n'est pas disponible, installe pnpm avec npm install --global pnpm@10.8.1, puis ouvre un nouveau terminal.

### 3. Initialiser Docker et Laravel

Le script automatise les étapes suivantes : installation des dépendances web, création des fichiers .env s'ils n'existent pas, validation Compose, construction de PHP 8.4, démarrage et attente de PostgreSQL/Redis/Meilisearch, installation Composer, génération de la clé Laravel si nécessaire, démarrage de l'API et migrations.

Pour une première installation avec les produits de démonstration de Wazemmes :

~~~powershell
Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass
.\scripts\dev-setup.ps1 -SeedDemo
~~~

Pour une installation ou une mise à jour sans réinitialiser le catalogue de démonstration :

~~~powershell
.\scripts\dev-setup.ps1
~~~

L'option -SeedDemo est à utiliser uniquement lorsque tu souhaites insérer les données de démonstration. Ne la relance pas sur une base déjà utilisée : le seeder de démonstration remet les quantités initiales des produits.

Le script ne supprime jamais les volumes Docker ni les données PostgreSQL existantes.

### 4. Démarrer le frontend

Dans un deuxième terminal PowerShell, à la racine du dépôt :

~~~powershell
cd "$HOME\Market"
pnpm dev
~~~

Ouvre ensuite :
- Application : http://localhost:5173
- Boutique : http://localhost:5173/shop
- API : http://127.0.0.1:8000/api
- Santé de l'API : http://127.0.0.1:8000/up
- Meilisearch : http://127.0.0.1:7700

### Services et réseau local

| Service | Adresse depuis Windows | Adresse entre conteneurs |
|---|---|---|
| API Laravel | 127.0.0.1:8000 | api:8000 |
| PostgreSQL / PostGIS | 127.0.0.1:5432 | postgres:5432 |
| Redis | 127.0.0.1:6379 | redis:6379 |
| Meilisearch | 127.0.0.1:7700 | meilisearch:7700 |

Les ports publiés sont limités à 127.0.0.1 : les services de développement ne sont pas exposés aux autres machines du réseau local. Les conteneurs communiquent sur un réseau Docker privé.

Les paramètres PostgreSQL et la clé Meilisearch de développement sont centralisés dans le .env racine (MARKET_DB_DATABASE, MARKET_DB_USERNAME, MARKET_DB_PASSWORD, MEILI_MASTER_KEY). Compose injecte les mêmes identifiants dans PostgreSQL et Laravel, ce qui évite les écarts entre les deux fichiers .env. Ces valeurs sont prévues pour un usage local uniquement.

### Commandes Docker utiles

~~~powershell
# État et santé des services
docker compose ps
docker compose logs -f api
docker compose logs -f postgres

# PHP, Composer et Laravel dans le conteneur
docker compose exec api php -v
docker compose exec api composer -V
docker compose exec api php artisan about
docker compose exec api php artisan route:list

# Après une mise à jour du code
docker compose build api
docker compose up -d --wait
docker compose exec -T api composer install --no-interaction --prefer-dist
docker compose exec -T api php artisan migrate --force
docker compose exec -T api php artisan optimize:clear

# Arrêter sans supprimer les données
docker compose down
~~~

docker compose down conserve les volumes PostgreSQL, Redis et Meilisearch. Ne lance pas docker compose down -v sauf si tu souhaites effacer définitivement les données locales.

### Dépannage

- Si Docker signale une erreur de connexion au moteur, démarre Docker Desktop et vérifie docker info.
- Si un port est déjà utilisé, arrête l'application qui l'occupe ou modifie le port publié dans docker-compose.yml.
- Après modification d'un fichier .env, recharge la configuration Laravel avec docker compose exec api php artisan optimize:clear.
- Si les identifiants PostgreSQL changent après la création du volume, modifier les variables ne change pas automatiquement le mot de passe déjà enregistré dans la base. Il faut réaligner le compte PostgreSQL ou recréer volontairement le volume, ce qui efface les données.
- L'image utilise php artisan serve : elle est destinée au développement local, pas à la production. Une mise en production devra utiliser PHP-FPM derrière un serveur HTTP adapté, des secrets dédiés et une configuration sécurisée.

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

## Application mobile hors ligne et données fixtures

Marché Connect propose un **mode autonome de démonstration** qui ne contacte pas l'API Laravel :

- Le catalogue, les ventes initiales, les marchés et les stocks sont alimentés par les fixtures versionnées dans `apps/web/src/data.ts` et `apps/web/src/fixtures/offline-demo.ts`.
- Les ventes locales mettent à jour le stock immédiatement ; une vente supérieure au stock disponible est refusée.
- Les entrées et sorties de stock, les produits ajoutés et les ventes sont conservés dans IndexedDB sur l'appareil. Un fallback localStorage est prévu pour les navigateurs qui bloquent IndexedDB.
- Le bouton « Réinitialiser » restaure le jeu de fixtures sans supprimer les autres données du navigateur.
- Les quatre raccourcis mobiles donnent accès à l'accueil, à la caisse, au catalogue et aux stocks.
- Les commandes, paiements Stripe et notifications serveur ne sont pas simulés comme des opérations réelles dans ce mode local.

### Lancer et installer

Depuis la racine du dépôt sous Windows / PowerShell :

~~~powershell
corepack enable
corepack prepare pnpm@10.8.1 --activate
pnpm install --no-frozen-lockfile
pnpm dev -- --host 0.0.0.0
~~~

Sur le téléphone connecté au même réseau Wi-Fi, ouvrir l'adresse LAN affichée par Vite, puis choisir « Ouvrir le mode hors ligne avec fixtures locales ». Pour permettre l'installation PWA et l'utilisation hors ligne, l'origine doit être sécurisée : HTTPS est requis sur un téléphone, sauf localhost. Pour un premier essai sans HTTPS, utiliser le navigateur sur le PC via localhost ; pour une installation mobile autonome, servir initialement l'app depuis une origine HTTPS puis l'ajouter à l'écran d'accueil.

Après le premier chargement réussi, laisser l'application charger complètement une fois afin que le service worker mette en cache l'écran d'accueil et les fichiers statiques. L'application peut ensuite être rouverte sans réseau ; les ventes et mouvements seront relus depuis le stockage local du téléphone.

**Important :** le mode fixtures est un environnement de démonstration local. Les données restent sur cet appareil et ne sont pas synchronisées avec un compte vendeur ni sauvegardées dans un serveur. Il ne faut pas l'utiliser comme source comptable ou comme caisse de production. Pour une exploitation multi-appareils, il faudra réactiver une API et un mécanisme de synchronisation avec gestion des conflits.

### Application Android autonome (APK)

Pour utiliser Market sur Android **sans héberger le frontend et sans serveur au démarrage**, le dépôt fournit aussi une application Capacitor. Le build embarque les fichiers React compilés, les fixtures et le stockage local directement dans l'APK. Une fois l'APK installé, le mode « hors ligne avec fixtures locales » fonctionne sans réseau, sans Firebase et sans API Laravel.

Un workflow GitHub Actions construit automatiquement un APK de débogage à chaque push sur `main` :
- Ouvrir [les exécutions Android](https://github.com/MohamedGH/Market/actions/workflows/android-apk.yml).
- Ouvrir la dernière exécution réussie.
- Télécharger l'artefact `marche-connect-android-debug`.
- Transférer `app-debug.apk` sur le téléphone Android et l'installer (autoriser l'installation depuis cette source si Android le demande).

L'APK de débogage sert à l'installation et aux essais sur appareil ; il n'est pas signé avec une clé de publication Play Store. Aucune URL publique ne doit être configurée pour ce mode autonome.

Pour produire l'APK localement sous Windows, avec Node 24, Android Studio et le SDK Android installés :

~~~powershell
pnpm install --no-frozen-lockfile
pnpm build
pnpm exec cap add android
pnpm exec cap sync android
cd android
.\\gradlew.bat assembleDebug
~~~

Le fichier généré se trouve dans `android/app/build/outputs/apk/debug/app-debug.apk`. `cap add android` ne s'exécute qu'à la première création du projet natif ; pour les builds suivants, exécuter `pnpm build`, `pnpm exec cap sync android` puis Gradle.

Le projet mobile utilise Capacitor 9 : le build Android nécessite Node.js 24 et cible Android 8 (API 26) ou ultérieur. Les instructions officielles sont disponibles dans [Installation Capacitor](https://capacitorjs.com/docs/getting-started), [environnement](https://capacitorjs.com/docs/getting-started/environment-setup) et [support Android](https://capacitorjs.com/docs/android).

Sur iPhone/iPad, conserver la version PWA : son installation initiale nécessite une origine HTTPS et le premier chargement complet ; ensuite les données fixtures sont locales à l'appareil.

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
