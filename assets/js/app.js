import './core/stimulus_bootstrap.js';
import './core/app-shell.js';
import './features/board-menus.js';
import './features/drag-scroll.js';
import './features/icon-picker.js';
import './features/kanban-dnd.js';
import './features/membre-retirer.js';
import './features/navigation-focus.js';
// Apres navigation-focus : sur un re-rendu 422, le focus de la premiere
// erreur doit gagner sur celui du contenu principal (dernier enregistre gagne).
import './features/erreurs-soumissions.js';
import './features/sprint-dnd.js';
import './features/tache-position.js';
/*
 * Welcome to your app's main JavaScript file!
 *
 * This file will be included onto the page via the importmap() Twig function,
 * which should already be in your base.html.twig.
 */
import '../styles/coquille.css';
import '../styles/site.css';
import '../styles/board.css';
import '../styles/formulaires.css';
import '../styles/roadmap.css';
import '../styles/dashboard.css';
import '../styles/projets.css';
import '../styles/recherche.css';
import '../styles/notifications.css';
import '../styles/erreur.css';
import '../styles/accessibilite.css';

