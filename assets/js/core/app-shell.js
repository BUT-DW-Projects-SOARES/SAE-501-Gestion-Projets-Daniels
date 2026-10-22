// Toggle du menu latéral; le dropdown de projet est géré par le JS Bootstrap.
// turbo:load plutôt que DOMContentLoaded: avec Turbo, naviguer remplace le
// <body> sans recharger le document et DOMContentLoaded ne se reproduit pas.
// Le guard data-sidebar-toggle-bound évite un double-bind (hash d'asset changé).
// Meme seuil que la media query --ecran-etroit du CSS.
const ecranEtroitPx = 420;
document.addEventListener('turbo:load', () => {
	const appShell = document.body;
	const menuButton = document.querySelector('.menu-icon');
	const sidebar = document.querySelector('.sidebar');

	if (sidebar) {
		// Sur écran étroit (≤ 420px), la sidebar est fermée par défaut, et le burger
		// (passage large ↔ étroit) redéclare l'état à chaque navigation Turbo, le <body> étant remplacé.
		const applyDefaultState = () => {
			const isCollapsed = window.matchMedia(`(max-width: ${ecranEtroitPx}px)`).matches;
			appShell.classList.toggle('sidebar-collapsed', isCollapsed);
			if (menuButton) {
				menuButton.setAttribute('aria-expanded', String(!isCollapsed));
				// Le libellé suit l'état : Ouvrir quand le menu est fermé, Fermer sinon.
				menuButton.setAttribute('aria-label', isCollapsed ? 'Ouvrir le menu' : 'Fermer le menu');
			}
			sidebar.setAttribute('aria-hidden', String(isCollapsed));
			// inert : sans lui, les liens resteraient tabulables dans une
			// sidebar masquée (aria-hidden seul ne suffit pas).
			sidebar.toggleAttribute('inert', isCollapsed);
		};
		applyDefaultState();
		window.matchMedia(`(max-width: ${ecranEtroitPx}px)`).addEventListener('change', applyDefaultState);
	}

	if (menuButton && appShell && sidebar && !menuButton.hasAttribute('data-sidebar-toggle-bound')) {
		menuButton.setAttribute('data-sidebar-toggle-bound', '');
		menuButton.addEventListener('click', () => {
			const isCollapsed = appShell.classList.toggle('sidebar-collapsed');
			menuButton.setAttribute('aria-expanded', String(!isCollapsed));
			menuButton.setAttribute('aria-label', isCollapsed ? 'Ouvrir le menu' : 'Fermer le menu');
			sidebar.setAttribute('aria-hidden', String(isCollapsed));
			sidebar.toggleAttribute('inert', isCollapsed);
		});
	}
});
