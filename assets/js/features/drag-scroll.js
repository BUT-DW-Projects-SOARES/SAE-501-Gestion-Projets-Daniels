// Défilement par glissement (maintenir puis glisser) sur les zones [data-scroll-drag] (board kanban, colonnes du dashboard, roadmap), comme sur Trello; le tactile garde le swipe natif.
// turbo:load plutôt que DOMContentLoaded (le <body> est remplacé sans recharger le document); le guard data-scroll-drag-bound évite un double-bind.
const DRAG_THRESHOLD_PX = 4;

function bindDragScroll(zone) {
    let armed = false;
    let active = false;
    let pointerId = null;
    let startX = 0;
    let startScrollLeft = 0;

    const onPointerDown = (event) => {
        // Souris ou stylet uniquement, bouton gauche, jamais depuis un élément
        // interactif (boutons "+", liens) pour ne pas casser les clics; rien à faire si la zone ne déborde pas.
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