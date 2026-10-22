// Confirmation inline du retrait de membre (modale membres, gestion de
// projets + admin): Bootstrap ne supporte pas les modales imbriquees, la
// confirmation se deploie a cote du bouton declencheur, le bouton Annuler
// (ou Echap) la referme et rend le focus au declencheur.
let zoneOuverte = null;

const fermeZone = (zone) => {
    zone.classList.remove('open');
    zone.querySelector('[data-membre-retirer-toggle]')?.setAttribute('aria-expanded', 'false');
    if (zoneOuverte === zone) {
        zoneOuverte = null;
    }
};

document.addEventListener('turbo:load', () => {
    // Le module survit aux navigations Turbo: on repart de zéro pour ne pas
    // pointer une zone de l'ancienne page (un Echap serait sinon "avale").
    zoneOuverte = null;
    document.querySelectorAll('[data-membre-retirer-toggle]').forEach((bouton) => {
        bouton.addEventListener('click', () => {
            const zone = bouton.closest('[data-membre-retirer]');
            if (!zone) {
                return;
            }
            if (zoneOuverte && zoneOuverte !== zone) {
                fermeZone(zoneOuverte);
            }
            if (zone.classList.contains('open')) {
                fermeZone(zone);
                return;
            }
            zone.classList.add('open');
            bouton.setAttribute('aria-expanded', 'true');
            zoneOuverte = zone;
            zone.querySelector('button[type="submit"]')?.focus();
        });
    });

    document.querySelectorAll('[data-membre-retirer-annuler]').forEach((bouton) => {
        bouton.addEventListener('click', () => {
            const zone = bouton.closest('[data-membre-retirer]');
            if (!zone) {
                return;
            }
            fermeZone(zone);
            zone.querySelector('[data-membre-retirer-toggle]')?.focus();
        });
    });
});

// Echap ferme la confirmation ouverte (enregistre une seule fois, le
// document survit aux navigations Turbo, les zones sont re-liees dessus).
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && zoneOuverte) {
        const zone = zoneOuverte;
        fermeZone(zone);
        zone.querySelector('[data-membre-retirer-toggle]')?.focus();
    }
});
