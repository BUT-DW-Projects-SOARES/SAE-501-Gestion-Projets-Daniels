// Défilement par glissement (maintenir le clic puis glisser) sur les zones à
// scroll horizontal, comme sur Trello. S'applique aux éléments
// [data-scroll-drag] : le board Kanban, les deux rangées de colonnes du
// tableau de bord et la page Roadmap. Le tactile garde le swipe natif.
// Chargé via assets/app.js (importmap) — pas de script inline dans les
// templates.
//
// turbo:load plutôt que DOMContentLoaded : avec Turbo, naviguer d'une page
// à l'autre remplace le contenu du <body> sans recharger le document —
// DOMContentLoaded ne se reproduit pas, et les zones de la page suivante
// n'auraient jamais reçu leurs listeners (comme dans app-shell.js).
// Le guard data-scroll-drag-bound évite un double-bind si le module
// venait à s'exécuter une seconde fois (hash d'asset changé).
const DRAG_THRESHOLD_PX = 4;

function bindDragScroll(zone) {
    let armed = false;
    let active = false;
    let pointerId = null;
    let startX = 0;
    let startScrollLeft = 0;

    const onPointerDown = (event) => {
        // Souris ou stylet uniquement, bouton gauche, et jamais depuis un
        // élément interactif (boutons « + », liens…) pour ne pas casser les
        // clics. Si la zone ne déborde pas, il n'y a rien à faire.
        if (event.pointerType !== 'mouse' && event.pointerType !== 'pen') {
            return;
        }
        if (event.button !== 0) {
            return;
        }
        if (event.target.closest('button, a, input, select, textarea')) {
            return;
        }
        if (zone.scrollWidth <= zone.clientWidth) {
            return;
        }
        armed = true;
        active = false;
        pointerId = event.pointerId;
        startX = event.clientX;
        startScrollLeft = zone.scrollLeft;
        zone.addEventListener('pointermove', onPointerMove);
        zone.addEventListener('pointerup', onPointerEnd);
        zone.addEventListener('pointercancel', onPointerEnd);
    };

    const onPointerMove = (event) => {
        if (event.pointerId !== pointerId) {
            return;
        }
        const dx = event.clientX - startX;
        if (!active) {
            // Seuil : un simple clic (ou un micro-mouvement de la souris)
            // reste un clic et le texte reste sélectionnable.
            if (Math.abs(dx) < DRAG_THRESHOLD_PX) {
                return;
            }
            active = true;
            zone.classList.add('is-dragging');
            // Redirige les pointer events vers la zone : le drag reste suivi
            // même quand la souris sort de la zone.
            zone.setPointerCapture(pointerId);
        }
        // Empêche la sélection de texte pendant le glissement.
        event.preventDefault();
        // Comme Trello : tirer la zone vers soi (glisser à droite → on
        // recule, glisser à gauche → on avance).
        zone.scrollLeft = startScrollLeft - dx;
    };

    const onPointerEnd = (event) => {
        if (event.pointerId !== pointerId) {
            return;
        }
        if (active) {
            zone.classList.remove('is-dragging');
        }
        armed = false;
        active = false;
        pointerId = null;
        zone.removeEventListener('pointermove', onPointerMove);
        zone.removeEventListener('pointerup', onPointerEnd);
        zone.removeEventListener('pointercancel', onPointerEnd);
    };

    zone.addEventListener('pointerdown', onPointerDown);
}

document.addEventListener('turbo:load', () => {
    document.querySelectorAll('[data-scroll-drag]').forEach((zone) => {
        if (!zone.hasAttribute('data-scroll-drag-bound')) {
            zone.setAttribute('data-scroll-drag-bound', '');
            bindDragScroll(zone);
        }
    });
});