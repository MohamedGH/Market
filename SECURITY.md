# Politique de sécurité

Ne publiez jamais de vulnérabilité exploitable dans une issue publique. Contactez le mainteneur du dépôt via les coordonnées de sécurité configurées sur GitHub.

## Attentes minimales
- Aucun secret dans Git ou dans le frontend.
- Validation côté serveur de toutes les entrées.
- Autorisation systématique sur chaque ressource appartenant à un vendeur ou à un organisateur.
- Vérification de signature des webhooks de paiement.
- Idempotence des requêtes de vente, commande et paiement.
- Journaux d'audit sans données bancaires ni secrets.
- Dépendances et images Docker maintenues à jour.
