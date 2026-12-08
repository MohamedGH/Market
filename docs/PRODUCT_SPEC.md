# Spécification produit — Marché Connect

## Vision
Un outil commun aux commerçants ambulants, aux consommateurs et aux gestionnaires de marchés. Le produit relie l'activité au stand à une présence numérique durable.

## Utilisateurs
- **Vendeur** : gère un ou plusieurs points de vente, produits, stocks, ventes, pertes, frais et clients.
- **Consommateur** : découvre les marchés, suit ses vendeurs, consulte les produits et réserve.
- **Organisateur** : gère les marchés, candidatures, stands, affectations et présences.
- **Administrateur** : supervise la plateforme, comptes, offres, litiges et modération.

Un compte peut cumuler plusieurs rôles. Les permissions sont attachées aux ressources et à leur périmètre, pas uniquement à l'écran affiché.

## Parcours vendeur
1. Créer un profil professionnel et renseigner les catégories d'activité.
2. Ajouter ses marchés habituels et ses jours de présence.
3. Construire son catalogue avec unités, prix, variantes et photos.
4. Initialiser les stocks et enregistrer les achats.
5. Ouvrir une session de caisse associée à un marché et à une date.
6. Enregistrer les ventes, remises, frais et pertes.
7. Clôturer la journée et consulter chiffre d'affaires, marge estimée et invendus.
8. Préparer les quantités du prochain marché à partir de l'historique.

## Parcours consommateur
1. Rechercher un marché par ville, date, catégorie ou proximité.
2. Consulter les vendeurs présents et leurs produits.
3. Ajouter un vendeur aux favoris.
4. Réserver des produits avec un créneau de retrait.
5. Recevoir la confirmation et retirer au stand.
6. Donner un avis après une expérience réelle d'achat.

## Parcours organisateur
1. Créer le marché, ses dates, règles et catégories autorisées.
2. Définir les zones et stands.
3. Recevoir et traiter les candidatures.
4. Affecter les vendeurs et enregistrer les présences.
5. Diffuser des informations pratiques aux commerçants.
6. Suivre occupation, absences et activité agrégée autorisée.

## Domaines fonctionnels
### Activité vendeur
- Profil, catalogue, variantes et tarifs.
- Stocks par lieu, mouvements et inventaires.
- Caisse, ventes, tickets et clôtures.
- Dépenses, pertes, casse et invendus.
- Clients, fidélité, promotions.
- Planning des marchés et préparation.

### Marketplace
- Référentiel de marchés, vendeurs et produits.
- Recherche textuelle et géographique.
- Favoris et abonnements aux vendeurs.
- Panier multi-vendeurs avec sous-commandes indépendantes.
- Réservation, retrait, annulation et remboursement.
- Paiements opérés par un prestataire spécialisé.

### Organisation et administration
- Marchés, sessions et plans d'emplacements.
- Candidatures, documents et décisions.
- Affectations, présences et absences.
- Comptes, rôles, vérification, modération et abonnements.

## Règles métier
- Le stock disponible est calculé à partir du stock initial, des entrées, sorties, ventes, pertes et réservations confirmées.
- Toute variation de stock crée un mouvement historisé ; une correction se fait par un mouvement compensatoire.
- Une vente enregistrée hors ligne reçoit un UUID généré sur l'appareil ; le serveur n'applique l'opération qu'une fois.
- Une réservation réduit le stock réservable selon une durée configurable ; l'expiration restitue la quantité.
- Un panier multi-vendeurs devient une commande parent et une sous-commande par vendeur.
- Les paiements externes ne sont finalisés qu'après vérification serveur du webhook.
- Le résultat estimé distingue chiffre d'affaires, coût des marchandises vendues, frais, pertes et autres charges. Il ne se substitue pas à une comptabilité.
- Les avis sont réservés aux achats vérifiés et soumis à modération.

## MVP recommandé
Profils vendeur et marchés, catalogue, stocks, caisse, ventes, frais, pertes, tableau de bord par jour et par marché, annuaire public, favoris consommateurs et back-office de vérification. Paiements marketplace, fidélité avancée, multi-panier, prévisions IA et intégrations comptables viennent ensuite.
