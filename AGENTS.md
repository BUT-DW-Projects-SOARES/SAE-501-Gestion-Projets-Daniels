# Gestion de projets collaboratifs - SAE 501

Version 1.0.0 | Mise à jour le 15 décembre 2026

## Démarrage obligatoire

1. Lire intégralement ce fichier, tous les fichiers `rules/*.md` et les consignes des dossiers concernés avant toute tâche. Respecter également les instructions parentes applicables.
2. Identifier la demande, le périmètre et les contraintes critiques. Répondre dans la langue de l'utilisateur. Suivre le parcours adapté dans WORKFLOW.
3. Vérifier la branche, les modifications locales et la branche distante du dépôt de travail avant de changer des fichiers. Préserver le travail en cours.

| Règle | Contenu |
| --- | --- |
| [WORKFLOW](rules/WORKFLOW.md) | Démarrage, plan, réalisation, revue et livraison |
| [BMAD](rules/BMAD.md) | Installation partagée, configuration et artefacts |
| [BMAD-TOOLS](rules/BMAD-TOOLS.md) | Découverte des compétences selon l'outil |
| [CODE](rules/CODE.md) | Symfony, Doctrine, interface et métier |
| [SECURITY](rules/SECURITY.md) | Accès aux projets, RGPD, invitations et secrets |
| [BUILD](rules/BUILD.md) | Installation, contrôles, GitLab et déploiement |
| [RECOVERY](rules/RECOVERY.md) | Échecs, reprise et restauration |

## Contrat et références

Consulter les [liens utiles du README](README.md#liens-utiles) pour le sujet, le modèle dbdiagram, les maquettes et le backlog. Dans le workspace partagé, le contrat CAP-4 se trouve sous `_bmad-output/gestion-projet/specs/spec-gestion-projets-collaboratifs/SPEC.md` depuis la racine SAE 501. Consulter selon la tâche les fichiers voisins `user-flows.md`, `permissions.md`, `personas.md` et `stretch-features.md`. Signaler une référence indisponible. Vérifier le comportement actuel dans le code et les tests.

## Décisions et limites

- Préserver les règles de collaboration, les rôles par projet, les autorisations API et l'anonymisation. Vérifier la charte dans `assets/styles/coquille.css`.
- Valider le plan avant toute fonctionnalité ou correction. Demander un accord avant une dépendance ou un changement de schéma qui dépasse la demande. Respecter les décisions déjà prises.
- Réserver les insertions de test et les contrôles du schéma à la base dédiée. Garder les secrets hors du dépôt.
- Synchroniser la branche de travail avant modification. Après contrôle, committer et pousser sur le `main` autorisé selon [BUILD](rules/BUILD.md). Ne jamais forcer le push ni écraser un changement local.

## Travail partagé et outils

Lire les consignes parentes applicables. [OpenCode](opencode.json) charge ce guide et les règles locales. Retrouver la racine BMAD selon [BMAD](rules/BMAD.md). Conserver les préférences personnelles et les documents générés hors du dépôt.

Si des sous-agents interviennent, leur transmettre le périmètre, les décisions et les contrôles requis. Séparer les fichiers et les bases de test. L'agent principal vérifie le résultat et garde la responsabilité des validations. Suivre [WORKFLOW](rules/WORKFLOW.md) pour le plan, la revue et la livraison.

## Entretien des règles

Conserver les consignes durables hors du bloc BMAD. Actualiser le fichier concerné quand une convention, une commande ou un chemin change. Remplacer les consignes obsolètes, vérifier les liens et mettre à jour la date et la version du fichier (correctif pour le texte, mineure pour un ajout, majeure pour une restructuration).

<!-- bmad:context -->
## Contexte de l'application

Application de gestion des projets, membres, sprints, tâches, invitations et notifications. SAE 501 BUT MMI, Université de Strasbourg. Symfony 7.4, PHP ≥ 8.2, Twig, Doctrine 3, MariaDB, Turbo, Stimulus, Messenger et Bootstrap 5. Consulter le [README](README.md) pour les commandes, les comptes de présentation et l'API.
<!-- /bmad:context -->
