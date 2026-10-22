// Restitution du focus pour les menus d'actions (colonnes, sprints,
// cartes, lignes): une modale ouverte depuis un item du menu rend cet
// item l'element sur lequel Bootstrap ramenerait le focus a la
// fermeture, mais l'item est alors masque (menu referme) et le focus
// retombe sur <body>. On capture le declencheur (relatedTarget du data
// API, le focus etant deja pris par la modale au moment de shown) et on
// remet le focus sur le bouton du menu.

const boutonsMenu = new Map();

document.addEventListener('shown.bs.modal', (event) => {
    const item = event.relatedTarget;
    if (item instanceof HTMLElement && item.classList.contains('dropdown-item')) {
        boutonsMenu.set(event.target, item.closest('ul')?.previousElementSibling ?? null);
    }
});

document.addEventListener('hidden.bs.modal', (event) => {
    const bouton = boutonsMenu.get(event.target);
    boutonsMenu.delete(event.target);
    if (bouton && bouton !== document.activeElement) {
        bouton.focus();
    }
});
