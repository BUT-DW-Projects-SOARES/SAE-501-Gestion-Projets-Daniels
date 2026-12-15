# Accès, confidentialité et invitations

Version 1.0.0 | Mise à jour le 15 décembre 2026

## Comptes et autorisations

- Respecter [security.yaml](../config/packages/security.yaml). Le fournisseur utilise l'entité `Utilisateur` et son adresse e-mail. Garder le formulaire sur `/connexion`, la déconnexion sur `/deconnexion`, le rôle initial `ROLE_MEMBRE`, la connexion après inscription et le mécanisme signé « Se souvenir de moi ».
- Les routes `/home` acceptent `IS_AUTHENTICATED_REMEMBERED`, l'administration exige `ROLE_ADMIN`. L'API exige `IS_AUTHENTICATED_FULLY`, avec l'exception de connexion `/api/login`. Distinguer les rôles globaux du rôle de chef d'un projet.
- Vérifier les droits sur chaque projet et chaque ressource, y compris les exports, les pièces jointes et les actions AJAX. Tester les refus pour un autre membre ou un autre projet. Vérifier l'expiration et le destinataire des invitations sur `/invitation/{token}`.
- Garder les identifiants CSRF sans état `submit`, `authenticate` et `logout` de [csrf.yaml](../config/packages/csrf.yaml) pour les formulaires, la connexion et la déconnexion sous Turbo.

## Données et secrets

Appliquer la minimisation RGPD et les contrôles du Top 10 OWASP. La suppression d'un utilisateur passe par l'anonymisation applicative. Conserver les clés étrangères restreintes vers `utilisateur` et exclure `ON DELETE SET NULL` pour ces relations.

Garder les secrets de la base, SMTP et SSH dans la configuration locale ignorée ou les variables protégées de CI. Exclure les jetons d'invitation et de réinitialisation des journaux, captures, artefacts BMAD et rapports. Utiliser uniquement des données de test dédiées.
