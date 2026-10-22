// Focus après navigation Turbo: l'élément cliqué est détruit avec l'ancien <body>, le focus retombe sur <body>, on le remet sur le contenu principal.
// Premier chargement sauté: sur rechargement complet le module est réévalué (flag réinitialisé), on ne vole pas le focus de la barre d'URL.
let chargeInitiale = true;

document.addEventListener('turbo:load', () => {
    if (chargeInitiale) {
        chargeInitiale = false;
        return;
    }
    document.getElementById('contenu-principal')?.focus();
});
