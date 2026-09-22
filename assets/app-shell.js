// Comportements partagés du layout (topbar + sidebar) :
// toggle du menu latéral et dropdown de sélection de projet.
// Chargé via assets/app.js (importmap) — pas de script inline dans les templates.
document.addEventListener('DOMContentLoaded', () => {
	const appShell = document.body;
	const menuButton = document.querySelector('.menu-icon');
	const sidebar = document.querySelector('.sidebar');
	const projectSwitcher = document.querySelector('.project-switcher');
	const projectDropdown = document.querySelector('.project-dropdown');

	if (menuButton && appShell && sidebar) {
		menuButton.addEventListener('click', () => {
			const isCollapsed = appShell.classList.toggle('sidebar-collapsed');
			menuButton.setAttribute('aria-expanded', String(!isCollapsed));
			sidebar.setAttribute('aria-hidden', String(isCollapsed));
		});
	}

	if (projectSwitcher && projectDropdown) {
		projectSwitcher.addEventListener('click', () => {
			const isOpen = projectDropdown.hidden;
			projectDropdown.hidden = !isOpen;
			projectSwitcher.setAttribute('aria-expanded', String(isOpen));
		});
	}
});
