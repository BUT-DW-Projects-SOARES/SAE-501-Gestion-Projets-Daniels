// Picker d'icônes des modales de colonne (création, modification) : un clic
// sur la grille met à jour le champ caché et l'aperçu de la modale, la
// recherche filtre la grille par nom d'icône.
// turbo:load plutôt que DOMContentLoaded: avec Turbo, naviguer remplace le
// <body> sans recharger le document et DOMContentLoaded ne se reproduit pas.
// Le guard data-icon-picker-bound évite un double-bind (hash d'asset changé).

function bindIconPicker(modale) {
    const grille = modale.querySelector('.icone-picker-grille');
    const apercu = modale.querySelector('.icone-picker-apercu .bi');
    const champ = modale.querySelector('.icone-picker-valeur');
    const recherche = modale.querySelector('.icone-picker-recherche');

    if (!grille || !apercu || !champ || !recherche) {
        return;
    }

    const choisir = (item) => {
        champ.value = item.dataset.icone;
        apercu.className = 'bi ' + item.dataset.icone;
        // aria-pressed suit le choix: l'etat reste annonce aux lecteurs
        // d'ecran apres un clic (le rendu initial ne suffit pas).
        grille.querySelectorAll('.icone-picker-item').forEach((el) => {
            el.classList.toggle('actif', el === item);
            el.setAttribute('aria-pressed', el === item ? 'true' : 'false');
        });
    };

    grille.addEventListener('click', (event) => {
        const item = event.target.closest('.icone-picker-item');
        if (item) {
            choisir(item);
        }
    });

    // Le champ est dans le form de la modale: sans ce garde, la touche
    // Entree soumet le form (la colonne est enregistrée au lieu de
    // filtrer la grille).
    recherche.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
        }
    });

    // Terme insensitif à la casse: "flag" retrouve "bi-flag" et "bi-flag-fill".
    recherche.addEventListener('input', () => {
        const terme = recherche.value.trim().toLowerCase();
        grille.querySelectorAll('.icone-picker-item').forEach((item) => {
            item.classList.toggle('d-none', terme !== '' && !item.dataset.icone.toLowerCase().includes(terme));
        });
    });
}

document.addEventListener('turbo:load', () => {
    document.querySelectorAll('.icone-picker').forEach((zone) => {
        const modale = zone.closest('.modal');
        if (modale && !modale.hasAttribute('data-icon-picker-bound')) {
            modale.setAttribute('data-icon-picker-bound', '');
            bindIconPicker(modale);
        }
    });
});
