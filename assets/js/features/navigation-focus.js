// Focus apres navigation Turbo: l'element qui avait le focus (lien ou bouton
// clique) est detruit avec l'ancien <body>, le focus retombe sur <body> et
// l'utilisateur clavier doit retabuler depuis le haut de page. On remet le
// focus sur le contenu principal. Le premier chargement est saute: sur
// rechargement complet le module est re-evalue (flag reinitialise), et on ne
// vole pas le focus de la barre d'URL a l'arrivee sur le site.
let chargeInitiale = true;

document.addEventListener('turbo:load', () => {
    if (chargeInitiale) {
        chargeInitiale = false;
        return;
    }
    document.getElementById('contenu-principal')?.focus();
});
