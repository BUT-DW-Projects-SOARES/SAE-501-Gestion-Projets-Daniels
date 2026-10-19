// Comportements partagés du layout (topbar + sidebar) : toggle du menu
// latéral. Le dropdown de sélection de projet est géré par le JS
// Bootstrap (data-bs-toggle="dropdown"), pas ici.
// Chargé via assets/app.js (importmap) — pas de script inline dans les templates.
//
// turbo:load plutôt que DOMContentLoaded : avec Turbo, naviguer d'une page
// à l'autre remplace le contenu du <body> sans recharger le document —
// DOMContentLoaded ne se reproduit pas, et le bouton .menu-icon de la page
// suivante n'aurait jamais reçu son listener (burger mort après navigation).
// Le guard data-sidebar-toggle-bound évite un double-bind si le module
// venait à s'exécuter une seconde fois (hash d'asset changé).
document.addEventListener('turbo:load', () => {
	const appShell = document.body;
	const menuButton = document.querySelector('.menu-icon');
	const sidebar = document.querySelector('.sidebar');

	if (sidebar) {
		// Sur écran étroit (≤ 420px), la sidebar est fermée par défaut ;
		// le burger (et le passage large ↔ étroit) redéclarent l'état
		// à chaque navigation Turbo, le <body> étant remplacé.
		const applyDefaultState = () => {
			const isCollapsed = window.matchMedia('(max-width: 420px)').matches;
			appShell.classList.toggle('sidebar-collapsed', isCollapsed);
			if (menuButton) {
				menuButton.setAttribute('aria-expanded', String(!isCollapsed));
			}
			sidebar.setAttribute('aria-hidden', String(isCollapsed));
		};
		applyDefaultState();
		window.matchMedia('(max-width: 420px)').addEventListener('change', applyDefaultState);
	}

	if (menuButton && appShell && sidebar && !menuButton.hasAttribute('data-sidebar-toggle-bound')) {
		menuButton.setAttribute('data-sidebar-toggle-bound', '');
		menuButton.addEventListener('click', () => {
			const isCollapsed = appShell.classList.toggle('sidebar-collapsed');
			menuButton.setAttribute('aria-expanded', String(!isCollapsed));
			sidebar.setAttribute('aria-hidden', String(isCollapsed));
		});
	}
});
