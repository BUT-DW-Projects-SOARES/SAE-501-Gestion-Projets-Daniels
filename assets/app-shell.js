// Comportements partagés du layout (topbar + sidebar) : toggle du menu
// latéral. Le dropdown de sélection de projet est géré par le JS
// Bootstrap (data-bs-toggle="dropdown"), pas ici.
// Chargé via assets/app.js (importmap) — pas de script inline dans les templates.
document.addEventListener('DOMContentLoaded', () => {
	const appShell = document.body;
	const menuButton = document.querySelector('.menu-icon');
	const sidebar = document.querySelector('.sidebar');

	if (menuButton && appShell && sidebar) {
		menuButton.addEventListener('click', () => {
			const isCollapsed = appShell.classList.toggle('sidebar-collapsed');
			menuButton.setAttribute('aria-expanded', String(!isCollapsed));
			sidebar.setAttribute('aria-hidden', String(isCollapsed));
		});
	}
});
