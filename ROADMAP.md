# Feuille de route

## Socle et espace vendeur — première tranche livrée
- [x] Initialiser le monorepo et la documentation produit.
- [x] API Laravel 13, PostgreSQL, migrations et CI.
- [x] Authentification Sanctum : inscription, connexion, profil courant, révocation.
- [x] Isolation des ressources par propriétaire vendeur.
- [x] CRUD catalogue : prix public, coût d'achat, unité et publication.
- [x] Stocks, seuils, mouvements et historique.
- [x] Caisse : ventes, prix du catalogue, remise, moyen de paiement déclaré.
- [x] Déclarations de pertes et d'invendus avec sortie de stock.
- [x] Saisie des frais professionnels.
- [x] Indicateurs du jour et résultat opérationnel estimé.
- [x] Tests API d'inscription, autorisations, opérations de vente et idempotence.
- [ ] Mode hors connexion avec file locale idempotente et reprise de synchronisation.
- [ ] Tickets, annulations, remboursements et clôtures de caisse.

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
