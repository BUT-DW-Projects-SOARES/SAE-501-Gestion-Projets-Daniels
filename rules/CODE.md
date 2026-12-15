# Code et interface de Gestion de projets

Version 1.0.0 | Mise à jour le 15 décembre 2026

## Organisation de Symfony

- Placer les contrôleurs dans `src/Controller/` par domaine. Garder `HomeController`, la base `BoardController` et les dossiers Kanban, Sprints, Roadmap, Projets, Invitation et Notifications dans `Home/`. Conserver les domaines Admin, Security et Site séparés.
- Sous `Api/`, utiliser `ApiBaseController` et les sous-dossiers Login, Projet, Sprint et Tache. Respecter les formats JSON, les statuts HTTP et les règles d'accès du [contrat API](../README.md#api).
- Déléguer la logique métier aux services de `src/Service/` par domaine (Admin, Api, Board, Common, Dashboard, Invitation, Mail, Notification, Projet, Sprint et Tache). Partager les contrôles d'appartenance entre les parcours web et API.
- Vérifier les routes avec `php bin/console debug:router`. Le tableau de bord se trouve sous `/home/dashboard`, avec une vue par projet. Les autres vues utilisent `/home/kanban`, `/home/gestion-projets`, `/home/sprints`, `/home/roadmap` et `/home/notifications`. Conserver les déplacements Kanban en POST. Vérifier également les invitations, les comptes, l'administration, le plan du site et les mentions légales.

## Données et interactions

Caler les entités Doctrine et les migrations sur le schéma dbdiagram indiqué dans les [liens utiles](../README.md#liens-utiles). Préserver les relations entre projets, membres, colonnes, sprints et tâches. Pour un déplacement, vérifier le projet de destination et l'ordre des tâches. Contrôler les notifications et les préférences lorsque l'action produit un événement.

## Interface

- Conserver les styles communs de [coquille.css](../assets/styles/coquille.css). Ranger les partiels par zone dans `assets/styles/`. Importer le CSS applicatif depuis [app.js](../assets/js/app.js), sans lien supplémentaire dans Twig.
- Conserver les ressources Bootstrap Icons et Bootstrap 5 du layout, le CSS avant le bundle et le JavaScript après l'importmap. Employer les attributs `data-bs-*` pour les composants Bootstrap.
- Séparer `assets/js/core/`, `features/` et `controllers/`. Vérifier `controllers.json` et [la configuration Stimulus](../config/packages/stimulus.yaml). Nettoyer les écouteurs au démontage et vérifier les navigations Turbo. Tester le clavier, le focus et les messages d'erreur.

## Style

Respecter [.editorconfig](../.editorconfig), UTF-8, LF et quatre espaces, avec les exceptions YAML déclarées. À 500 lignes de code manuscrit, examiner les responsabilités séparables sans disperser un état commun.

Convention groupe (2026-10-19) : dans les commentaires et docblocks du code, jamais de long tiret (« — ») ; phrases courtes, ponctuation simple (deux-points, virgule, parenthèses). Pas de mentions de specs (type « spec-admin-config ») dans les commentaires. Commentaires très courts : 1 à 2 lignes max par commentaire, docblock de classe en 1 phrase, on supprime ce qui reprend le code ou l'évidence, on garde uniquement le « pourquoi » non évident (RGPD, sécurité, piège ORM). Typographie dans les commentaires : guillemets droits ("), jamais de guillemets français (« ») ; pas d'espace avant ; ni avant , (un ; ou une virgule selon le cas) ; pas de points de suspension (…).
