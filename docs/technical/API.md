# Contrat API — première version

Préfixe métier prévu : `/api/v1`. Le endpoint de disponibilité `/api/health` est déjà fourni.

## Principes
- JSON UTF-8 ; dates ISO-8601 en UTC côté serveur.
- Pagination par curseur ou page pour les collections.
- Erreurs homogènes : `message`, `code`, `errors`, `request_id`.
- Authentification par session sécurisée ou jetons à durée limitée selon le client.
- Autorisations vérifiées côté serveur.
- Clé `Idempotency-Key` obligatoire sur ventes, commandes et paiements.
- Versionnement du contrat et limites de débit par utilisateur.

## Ressources prévues

| Méthode | Route | Usage |
|---|---|---|
| GET | /api/v1/markets | Liste publique des marchés publiés |
| GET | /api/v1/markets/{market} | Détail public d'un marché |
| GET | /api/v1/vendors | Recherche de vendeurs vérifiés |
| GET/POST | /api/v1/vendor/products | Catalogue du vendeur connecté |
| GET/POST | /api/v1/vendor/stock-movements | Historique et mouvements de stock |
| GET/POST | /api/v1/vendor/sales | Ventes et clôtures de caisse |
| GET/POST | /api/v1/vendor/losses | Pertes et invendus |
| GET | /api/v1/vendor/analytics | Indicateurs de rentabilité |
| GET/POST | /api/v1/orders | Commandes du consommateur |
| POST | /api/v1/orders/{order}/cancel | Annulation selon les règles |
| GET/POST | /api/v1/organizer/markets | Gestion des marchés |
| GET/POST | /api/v1/organizer/stalls | Gestion des emplacements |
| GET | /api/v1/admin/overview | Indicateurs administrateur |

Les routes métier protégées ne sont exposées qu'après mise en place de l'authentification et des Policies. Ne pas ajouter de routes d'écriture publiques pour accélérer une démonstration.
