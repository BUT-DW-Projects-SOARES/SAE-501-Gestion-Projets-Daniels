// Echec de soumission hors modale (422 sur une action de ligne, jeton
// expire, garde refusee): le re-rendu pose l'alerte dans la ligne mais le
// swap de body par Turbo n'annonce rien et le focus est sur <body>. On met
// le focus sur la premiere erreur pour que le lecteur d'ecran la lise.
// Sur un rendu de succes ces divs n'existent pas.
document.addEventListener('turbo:load', () => {
    const erreur = document.querySelector(
        '.projets-action-error, .admin-project-action-error, .admin-user-action-error, .kanban-action-error, .sprints-action-error'
    );
    if (erreur) {
        erreur.setAttribute('tabindex', '-1');
        erreur.focus();
    }
});
