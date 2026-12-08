# Contribuer

## Pré-requis
- Node.js 22.12+
- pnpm 10+
- PHP 8.3+
- Composer 2
- Docker Engine / Docker Desktop

## Installation
```bash
corepack enable
pnpm install
pnpm dev
```

Démarrer les services de données :
```bash
docker compose up -d postgres redis meilisearch
```

Démarrer l'API :
```bash
cd apps/api
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

## Vérifications avant commit
```bash
pnpm typecheck
pnpm test
pnpm build
cd apps/api && composer validate --strict --no-check-publish
```

## Conventions
- TypeScript strict côté frontend.
- Contrôleurs HTTP fins ; règles métier dans des services dédiés.
- Toute variation de stock produit un mouvement historisé.
- Les opérations de caisse possèdent un UUID pour éviter les doublons en cas de reconnexion.
- Ne jamais committer de secret, fichier `.env`, donnée client réelle ou clé de prestataire.
- Ajouter ou mettre à jour les tests pour toute règle métier modifiée.
