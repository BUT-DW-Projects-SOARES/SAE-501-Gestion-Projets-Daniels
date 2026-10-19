// Toggle du menu latéral; le dropdown de projet est géré par le JS Bootstrap.
// turbo:load plutôt que DOMContentLoaded: avec Turbo, naviguer remplace le
// <body> sans recharger le document et DOMContentLoaded ne se reproduit pas.
// Le guard data-sidebar-toggle-bound évite un double-bind (hash d'asset changé).
document.addEventListener('turbo:load', () => {
	const appShell = document.body;
	const menuButton = document.querySelector('.menu-icon');
	const sidebar = document.querySelector('.sidebar');

	if (menuButton && appShell && sidebar && !menuButton.hasAttribute('data-sidebar-toggle-bound')) {
		menuButton.setAttribute('data-sidebar-toggle-bound', '');
		menuButton.addEventListener('click', () => {
			const isCollapsed = appShell.classList.toggle('sidebar-collapsed');
			menuButton.setAttribute('aria-expanded', String(!isCollapsed));
			sidebar.setAttribute('aria-hidden', String(isCollapsed));
		});
	}
});
