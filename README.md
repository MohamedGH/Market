# Marché Connect

Plateforme SaaS et marketplace dédiée aux marchés et commerçants ambulants.

Marché Connect réunit quatre espaces dans un même produit :
- **Vendeur** : catalogue, stocks, caisse, ventes, pertes, rentabilité et fidélisation.
- **Consommateur** : découverte des marchés et vendeurs, favoris et commandes.
- **Organisateur** : marchés, commerçants, emplacements et présences.
- **Administration** : supervision, comptes, offres, modération et indicateurs.

## Stack cible

- Frontend : React 19 + TypeScript + Vite 8.
- Mobile : Capacitor (prévu dans le workspace).
- API : Laravel 13 / PHP 8.3+.
- Données : PostgreSQL + PostGIS.
- Cache et files : Redis.
- Recherche : Meilisearch.
- Cartographie : OpenStreetMap + MapLibre.
- Conteneurs : Docker Compose.

## Démarrage rapide — interface web

Prérequis : Node.js 22+ et pnpm 10+.

```bash
corepack enable
pnpm install
pnpm --filter @marche-connect/web dev
```

L'interface de démonstration utilise des données locales et fonctionne sans backend.

## Démarrage de l'API

Prérequis : PHP 8.3+, Composer et PostgreSQL.

```bash
cd apps/api
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

L'API est exposée sur `http://127.0.0.1:8000/api`.

## Services locaux

```bash
docker compose up -d postgres redis meilisearch
```

## Structure

```text
apps/
  web/                 Application React vendeur / consommateur / organisateur
  api/                 API Laravel
packages/
  shared/              Types et contrats partagés
database/
  schema/              Schéma relationnel de référence
docs/
  product/             Vision, parcours et règles métier
  technical/           Architecture, sécurité et API
.github/workflows/     CI
```

## Principes de conception

1. **Offline-first pour le vendeur** : les opérations de caisse sont mises en file localement et synchronisées avec des identifiants idempotents.
2. **Isolation des données** : un vendeur ne peut accéder qu'à ses propres données ; les organisateurs sont limités à leurs marchés.
3. **Traçabilité** : mouvements de stock, ventes, remboursements et pertes sont historisés.
4. **Paiements confirmés côté serveur** : une vente réglée via un prestataire n'est considérée payée qu'après confirmation vérifiée.
5. **Monolithe modulaire** : séparation des domaines métier sans complexité prématurée des microservices.

## État du projet

Le dépôt démarre avec le socle de démonstration, l'architecture et les contrats de base. Les intégrations de paiement, la synchronisation multi-appareils, la conformité caisse et les fonctions IA nécessitent des phases d'implémentation et de validation dédiées.

Voir [ROADMAP.md](ROADMAP.md), [docs/PRODUCT_SPEC.md](docs/PRODUCT_SPEC.md) et [CONTRIBUTING.md](CONTRIBUTING.md).

## Licence

À définir avant toute distribution commerciale.
