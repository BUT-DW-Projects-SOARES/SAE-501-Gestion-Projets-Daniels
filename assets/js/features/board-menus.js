// Restitution du focus pour les menus d'actions (colonnes, sprints, cartes, lignes): la modale ouverte depuis un item du menu masque cet item au retour, le focus retombe sur <body>.
// On capture le déclencheur (relatedTarget du data API, le focus étant déjà sur la modale à shown) et on le rend au bouton du menu.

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
