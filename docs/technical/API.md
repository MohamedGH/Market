# Contrat API — espace vendeur

Les routes sont préfixées par `/api`. Les réponses sont en JSON UTF-8 ; les dates sont renvoyées en ISO-8601.

## Authentification

| Méthode | Route | Usage |
|---|---|---|
| POST | /api/auth/register | Créer un compte et un profil vendeur |
| POST | /api/auth/login | Ouvrir une session API |
| GET | /api/auth/me | Lire l'utilisateur et ses profils vendeurs |
| POST | /api/auth/logout | Révoquer le jeton courant |
| GET | /api/health | Vérifier la disponibilité de l'API |

Les routes privées exigent `Authorization: Bearer {token}` et utilisent Laravel Sanctum. La création et la connexion sont limitées en débit.

## Routes vendeur protégées

| Méthode | Route | Usage |
|---|---|---|
| GET/POST | /api/vendor/{vendor}/products | Lister et créer des produits |
| PATCH/DELETE | /api/vendor/{vendor}/products/{product} | Modifier ou archiver un produit |
| GET | /api/vendor/{vendor}/stock | Quantités et seuils d'alerte |
| GET/POST | /api/vendor/{vendor}/stock/movements | Historique et mouvements de stock |
| GET/POST | /api/vendor/{vendor}/sales | Historique et saisie de ventes multi-produits |
| GET/POST | /api/vendor/{vendor}/losses | Historique et déclaration des pertes |
| GET/POST | /api/vendor/{vendor}/expenses | Historique et saisie des dépenses |
| GET | /api/vendor/{vendor}/dashboard | Chiffres du jour et résultat estimé |

## Idempotence et synchronisation différée

- Chaque vente exige une `idempotency_key` UUID. Une répétition de la même clé renvoie la vente déjà créée sans déduire le stock une seconde fois.
- Chaque perte exige une `idempotency_key` UUID. Une répétition renvoie la perte existante sans nouvelle sortie de stock.
- Les mouvements de stock acceptent une `idempotency_key` UUID pour rendre les reprises sûres.
- Les dépenses acceptent une `idempotency_key` UUID ; le portail vendeur l'envoie systématiquement pour la synchronisation hors connexion.
- Les ventes peuvent contenir plusieurs éléments : `items[]`, `discount_total`, `payment_method`, `sold_at`. Pour les opérations synchronisées depuis la caisse hors connexion, chaque élément transporte le prix et le coût d'achat mémorisés au moment de la saisie.
- Les pertes peuvent transmettre `occurred_at` afin de conserver l'heure réelle de déclaration plutôt que l'heure de synchronisation.

## Principes de sécurité et d'intégrité

- Le serveur vérifie que le profil vendeur appartient à l'utilisateur authentifié. Une ressource appartenant à un autre compte renvoie 404.
- Les ventes et pertes vérifient le stock dans une transaction SQL et créent les mouvements correspondants.
- Le serveur vérifie les quantités disponibles avant chaque déduction de stock.
- Chaque ligne de vente conserve un prix et un coût d'achat de référence afin de préserver les calculs historiques. Les appels métier doivent rester réservés à l'application de confiance et être protégés contre l'altération des prix par un client non autorisé avant une mise en production publique.
- Les saisies de moyen de paiement sont déclaratives. La confirmation d'un prestataire externe, les webhooks et les remboursements ne sont pas encore intégrés.
- Les routes consommateur, organisateur et administration restent à développer.

## Exemple de création de produit

~~~json
{
  "name": "Tomates anciennes",
  "sku": "TOM-001",
  "category": "Fruits et légumes",
  "price": 4.5,
  "cost_price": 1.2,
  "unit": "kg",
  "initial_stock": 10,
  "alert_threshold": 2,
  "is_published": true
}
~~~
