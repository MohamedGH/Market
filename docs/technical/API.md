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
| GET | /api/vendor/{vendor}/payments/stripe/status | Statut du compte Connect et du lecteur Terminal |
| POST | /api/vendor/{vendor}/payments/stripe/onboarding | Créer/reprendre l'onboarding Express |
| POST | /api/vendor/{vendor}/payments/terminal/location | Créer l'emplacement Stripe Terminal |
| POST | /api/vendor/{vendor}/payments/terminal/readers | Associer un lecteur par son code d'enregistrement |
| POST | /api/vendor/{vendor}/payments/terminal/sessions | Démarrer un paiement carte |
| GET | /api/vendor/{vendor}/payments/terminal/sessions/{session} | Actualiser le statut et finaliser si Stripe a capturé |
| POST | /api/vendor/{vendor}/payments/terminal/sessions/{session}/retry | Relancer le même PaymentIntent après un refus |
| POST | /api/webhooks/stripe | Recevoir les événements Stripe (signature Stripe-Signature requise) |

## Stripe Connect et Terminal

Le modèle de paiement utilisé est un paiement direct dans le compte Stripe Express du vendeur. Les requêtes API Stripe côté serveur utilisent l'en-tête `Stripe-Account` du compte connecté. Aucune clé secrète Stripe n'est exposée au navigateur.

Le paiement Terminal est server-driven et utilise un PaymentIntent EUR avec `card_present` et `capture_method=manual`. Le serveur conserve un instantané des lignes, prix, coûts et quantités au début de la session. Après le retour du lecteur, le serveur re-vérifie les stocks sous verrou SQL ; il capture ensuite le PaymentIntent, puis crée la vente et les mouvements de stock. Une session non confirmée n'est pas comptabilisée comme vente encaissée.

L'endpoint webhook vérifie la signature HMAC Stripe à partir du corps HTTP brut, du timestamp et de `STRIPE_WEBHOOK_SECRET`. Les événements gérés mettent à jour le statut Connect ou déclenchent la réconciliation d'une action de lecteur / d'un PaymentIntent.

**Prérequis de mise en service :** activer Connect et Terminal sur le compte de plateforme, configurer `STRIPE_SECRET_KEY` et `STRIPE_WEBHOOK_SECRET` dans le fichier d'environnement Laravel, terminer les vérifications Stripe pour chaque vendeur, configurer son emplacement et associer un lecteur compatible. En France, l'intégration server-driven doit utiliser un lecteur compatible tel que Stripe Reader S700. Le lecteur et le compte doivent être dans la même région prise en charge. La caisse par terminal nécessite Internet ; les paiements carte ne sont pas ajoutés à la file hors connexion.

## Marketplace et paiements en ligne

| Méthode | Route | Accès | Usage |
|---|---|---|---|
| GET | /api/marketplace/products | Public | Catalogue des produits publiés des vendeurs ayant activé Stripe |
| POST | /api/marketplace/vendors/{vendor}/checkout | Public, limité en débit | Créer ou reprendre une commande et une session Checkout pour un seul vendeur |
| GET | /api/marketplace/checkout/{session_id} | Public | Synchroniser le résultat de la session avec Stripe et retourner le reçu de commande |
| GET | /api/vendor/{vendor}/online-orders | Sanctum + propriétaire vendeur | Lister les commandes en ligne et les informations fournies par les clients |

La création de commande exige customer_name, customer_email, items[] (product_id, quantity) et idempotency_key UUID. Le prix et le coût sont relus dans le catalogue et enregistrés en instantané. Le navigateur ne peut pas imposer de prix. Les quantités décimales sont possibles pour les produits vendus au poids/volume ; les montants Stripe sont calculés en centimes.

Checkout utilise un modèle Connect destination charge : transfer_data[destination] pointe vers le compte Express du vendeur et application_fee_amount applique, facultativement, la commission configurée. Chaque session concerne un vendeur ; un panier multi-vendeurs requiert donc une session par vendeur.

Les commandes en attente réservent temporairement les quantités jusqu'à expiration de la session (45 minutes). La vente et la déduction de stock sont déclenchées uniquement après confirmation du paiement par un webhook Stripe dont la signature est validée, ou par une synchronisation serveur depuis la page de retour. Si le stock disponible est devenu insuffisant, le serveur initie un remboursement Stripe avec annulation du transfert vendeur et restitution de la commission plateforme.

Événements Checkout gérés : checkout.session.completed, checkout.session.expired, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed et refund.updated. La configuration webhook comprend aussi account.updated ainsi que les événements Terminal listés dans la section précédente.

## Idempotence et synchronisation différée

- Chaque vente exige une `idempotency_key` UUID. Une répétition de la même clé renvoie la vente déjà créée sans déduire le stock une seconde fois.
- Chaque session de paiement Terminal exige une `idempotency_key` UUID. Les appels PaymentIntent, traitement sur lecteur, capture, annulation et remboursement utilisent des clés d'idempotence serveur.
- Chaque perte exige une `idempotency_key` UUID. Une répétition renvoie la perte existante sans nouvelle sortie de stock.
- Les mouvements de stock acceptent une `idempotency_key` UUID pour rendre les reprises sûres.
- Les dépenses acceptent une `idempotency_key` UUID ; le portail vendeur l'envoie systématiquement pour la synchronisation hors connexion.
- Les ventes peuvent contenir plusieurs éléments : `items[]`, `discount_total`, `payment_method`, `sold_at`. Pour les opérations synchronisées depuis la caisse hors connexion, chaque élément transporte le prix et le coût d'achat mémorisés au moment de la saisie.
- Les pertes peuvent transmettre `occurred_at` afin de conserver l'heure réelle de déclaration plutôt que l'heure de synchronisation.

## Principes de sécurité et d'intégrité

- Le serveur vérifie que le profil vendeur appartient à l'utilisateur authentifié. Une ressource appartenant à un autre compte renvoie 404.
- Les ventes et pertes vérifient le stock dans une transaction SQL et créent les mouvements correspondants.
- Le serveur vérifie les quantités disponibles avant chaque déduction de stock.
- Les paiements carte ne sont considérés comme payés qu'après confirmation Stripe ; les autorisations restent en capture manuelle jusqu'à la vérification du stock.
- Les remboursements de conflit extrême sont déclenchés côté serveur. Un écran d'administration des remboursements et du rapprochement des versements reste à développer.
- Les choix espèces, virement et autre dans la caisse restent des déclarations vendeur. Ils ne constituent pas une confirmation bancaire.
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
