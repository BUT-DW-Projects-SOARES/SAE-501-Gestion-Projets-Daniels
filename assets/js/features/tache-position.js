// Select "Avant la tâche" des modales de tâche: les optgroups portent le nom de la colonne (data-colonne), seuls ceux de la colonne ciblée restent visibles, un point d'insertion d'une autre colonne retombe sur "À la fin"; un appel initial masque les autres groupes à l'affichage.
// turbo:load plutôt que DOMContentLoaded (le <body> est remplacé sans recharger le document).

function synchroniserPositionTache(position) {
    const form = position.closest('form');
    if (!form) {
        return;
    }
    const colonne = form.querySelector('select[name$="[colonne]"]');
    if (!colonne) {
        return;
    }
    const noms = new Map();
    for (const option of colonne.options) {
        noms.set(option.value, option.text);
    }
    const nomCible = noms.get(colonne.value);
    for (const groupe of position.querySelectorAll('optgroup[data-colonne]')) {
        groupe.hidden = groupe.dataset.colonne !== nomCible;
    }
    // Ancrage d'une colonne non affichee (test de l'optgroup de la
    // selection, pas du dernier groupe): retombe sur "A la fin".
    const groupeSelection = position.selectedOptions.length ? position.selectedOptions[0].closest('optgroup[data-colonne]') : null;
    if (position.value !== 'fin' && (null === groupeSelection || groupeSelection.hidden)) {
        position.value = 'fin';
    }
}

document.addEventListener('turbo:load', () => {
    document.querySelectorAll('select[data-position-tache]').forEach((position) => {
        if (position.hasAttribute('data-position-tache-bound')) {
            return;
        }
        position.setAttribute('data-position-tache-bound', '');
        const form = position.closest('form');
        const colonne = form ? form.querySelector('select[name$="[colonne]"]') : null;
        if (colonne) {
            colonne.addEventListener('change', () => synchroniserPositionTache(position));
        }
        synchroniserPositionTache(position);
    });
});
