# Diagnostic et reprise

Version 1.0.0 | Mise à jour le 15 décembre 2026

| Incident | Vérification et reprise |
| --- | --- |
| Erreur PHPUnit | Isoler le premier échec avec `--filter`, vérifier les données du projet, les rôles et les fixtures. Rejouer le test puis la suite concernée. Conserver les contrôles des dépréciations. |
| Migration ou base inattendue | Suspendre les écritures. Vérifier l'environnement, le suffixe de test et les migrations appliquées. Conserver les données existantes. |
| Carte Kanban déplacée au mauvais endroit | Vérifier le projet et la colonne envoyés en POST, les droits et l'ordre persistant après rechargement. Comparer les parcours web et API. |
| Interface sans styles ou comportement dupliqué | Vérifier le serveur Symfony, l'importmap, les imports de app.js, les contrôleurs Stimulus et un second passage avec Turbo. |
| BMAD indisponible | Vérifier la racine partagée, les compétences exposées et les prérequis. Respecter toute consigne d'arrêt de la compétence. Conserver les documents existants. |
| Divergence Git | Examiner les commits locaux et distants. Préserver l'index, les fichiers de travail et les historiques. Ne jamais imposer une réinitialisation ou un push forcé. |
| Échec de publication | Identifier le projet, le commit et la dernière étape réussie de la CI. Vérifier séparément le code actif, les migrations et les tâches planifiées. |
| Secret exposé | Suspendre la diffusion, masquer la valeur, identifier les supports touchés et avertir le responsable en privé pour la révocation ou le renouvellement. |

Documenter la commande, le premier diagnostic utile sans secret et les vérifications restantes. Ne relancer une commande en échec qu'après avoir identifié une nouvelle hypothèse.
