# Feuille de route

## Socle et espace vendeur
- [x] Initialiser le monorepo et la documentation produit.
- [x] API Laravel 13, PostgreSQL, migrations et CI.
- [x] Authentification Sanctum : inscription, connexion, profil courant, révocation.
- [x] Isolation des ressources par propriétaire vendeur.
- [x] CRUD catalogue : prix public, coût d'achat, unité et publication.
- [x] Stocks, seuils, mouvements et historique.
- [x] Caisse multi-produits : lignes, quantités, remises et moyens de paiement déclarés.
- [x] Export CSV de l'historique des ventes.
- [x] Déclarations de pertes et d'invendus avec sortie de stock.
- [x] Saisie des frais professionnels.
- [x] Mode hors connexion : ventes, stocks, pertes et dépenses conservés localement puis synchronisés avec idempotence.
- [x] Conservation des horodatages et des coûts/prix de ligne lors des synchronisations différées.
- [x] Tableau de bord et résultat opérationnel estimé.
- [x] Tests API de ventes multi-produits, synchronisation idempotente, pertes et dépenses.
- [x] Stripe Connect Express : onboarding des vendeurs et statut des capacités de paiement.
- [x] Stripe Terminal server-driven : création d'emplacement, association de lecteur, autorisation/capture de paiement et webhook signé.
- [x] Caisse reliée au Terminal : statut du lecteur/paiement, contrôle stock avant capture et idempotence.
- [ ] Tickets de caisse imprimables, remboursements depuis l'interface et clôtures de caisse.
- [ ] Paramétrage multi-lecteurs et rapprochement des versements Stripe.
- [ ] Résolution avancée des conflits multi-appareils et synchronisation des modifications de catalogue.

## Marketplace consommateur
- [ ] Annuaire public des marchés et vendeurs.
- [ ] Recherche géographique et filtres.
- [ ] Profils vendeurs, favoris et calendrier de présence.
- [ ] Panier, commandes et retrait sur marché.
- [ ] Paiement via un prestataire compatible marketplace.

## Organisateurs et administration
- [ ] Candidatures, documents, stands et affectations.
- [ ] Présences, absences et communications.
- [ ] Gestion des comptes, modération et réclamations.
- [ ] Abonnements, facturation et commissions.

## Évolutions
- [ ] Application mobile Capacitor.
- [ ] Notifications push et email.
- [ ] Recherche Meilisearch et cartes MapLibre.
- [ ] Analytique avancée et prévisions assistées par IA.
- [ ] Audit sécurité, RGPD et validation des obligations applicables aux logiciels d'encaissement.
