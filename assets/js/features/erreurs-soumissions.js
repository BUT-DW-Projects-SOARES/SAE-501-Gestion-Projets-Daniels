// Échec de soumission hors modale (422 sur une action de ligne, jeton expiré, garde refusée): le swap de body par Turbo n'annonce rien, on met le focus sur la première erreur pour que le lecteur d'écran la lise.
// Sur un rendu de succès ces divs n'existent pas.
document.addEventListener('turbo:load', () => {
    const erreur = document.querySelector(
        '.projets-action-error, .admin-project-action-error, .admin-user-action-error, .kanban-action-error, .sprints-action-error'
    );
    if (erreur) {
        erreur.setAttribute('tabindex', '-1');
        erreur.focus();
    }
});
