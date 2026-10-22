// Drag-and-drop de la page sprints (SortableJS, CDN dans le layout), deux
// niveaux: sprints entre eux (poignee = entete de colonne, groupe distinct
// des taches) et taches entre les sprints (zones = listes de cartes, y
// compris la colonne "Sans sprint"). Deplacement optimiste dans le DOM +
// POST de l'endpoint "deplacer", toast vert en succes, rollback + toast
// rouge en cas d'echec (aucun echec silencieux). turbo:load plutot que
// DOMContentLoaded: avec Turbo, naviguer remplace le <body> sans recharger
// le document. Les guards data-dnd-* evitent un double-bind (hash d'asset
// change).

// Memes delai et gabarit que le toast du layout et le DnD kanban.
const delaiToastMs = 5000;
const animationMs = 150;
// Jeton CSRF: 18 octets aleatoires, soit 24 caracteres apres btoa.
const octetsJeton = 18;

function majCompteurSprint(zone) {
    // Le compteur de la colonne est le span .col-count de l'entete de la
    // section qui porte la zone; le DOM est deja a jour (deplacement
    // optimiste), on recompte donc les cartes presentes.
    const nb = zone.querySelectorAll('.col-card').length;
    const section = zone.closest('.sprint-col');
    const span = section ? section.querySelector('.col-count') : null;
    if (span) {
        // Seulement le noeud du nombre: le span masque "taches" doit rester,
        // sinon le lecteur d'ecran n'entend plus que le nombre.
        if (span.firstChild && span.firstChild.nodeType === Node.TEXT_NODE) {
            span.firstChild.nodeValue = String(nb);
        } else {
            span.textContent = String(nb);
        }
    }
    const placeholder = zone.querySelector('.col-vide');
    if (placeholder) {
        placeholder.hidden = nb > 0;
    }
}

function toastSprint(message, type) {
    // type: "success" (confirmation) ou "danger" (echec + rollback). Le layout
    // ne rend le conteneur de toasts qu'en cas de flash: a defaut on le cree
    // ici, meme classe et meme positionnement que le layout.
    let conteneur = document.querySelector('.toast-container');
    if (!conteneur) {
        conteneur = document.createElement('div');
        conteneur.className = 'toast-container position-fixed start-50 translate-middle-x p-3';
        conteneur.setAttribute('aria-live', 'polite');
        document.body.appendChild(conteneur);
    }

    const toast = document.createElement('div');
    toast.className = 'toast flash-message text-bg-' + type;
    toast.setAttribute('role', 'status');
    toast.dataset.bsAutohide = 'true';
    toast.dataset.bsDelay = String(delaiToastMs);

    const corps = document.createElement('div');
    corps.className = 'toast-body';
    corps.textContent = message;
    toast.appendChild(corps);
    conteneur.appendChild(toast);

    if (typeof bootstrap !== 'undefined') {
        // new obligatoire: les classes Bootstrap sont des constructeurs.
        try {
            new bootstrap.Toast(toast).show();
        } catch (e) {
            toast.classList.add('show');
            window.setTimeout(() => toast.remove(), delaiToastMs);
        }
    } else {
        toast.classList.add('show');
        window.setTimeout(() => toast.remove(), delaiToastMs);
    }
    toast.addEventListener('hidden.bs.toast', () => toast.remove());
}

function jetonDoubleSoumis() {
    // Jeton aleatoire de 24 caracteres, envoye en champ ET en-tete
    // csrf-token (comme les formulaires Turbo de la page): sans cet en-tete
    // le POST DnD est refuse apres une premiere soumission de formulaire.
    if (window.crypto && typeof crypto.getRandomValues === 'function') {
        return btoa(String.fromCharCode.apply(null, crypto.getRandomValues(new Uint8Array(octetsJeton))));
    }
    let octets = '';
    for (let i = 0; i < octetsJeton; i++) {
        octets += String.fromCharCode(Math.floor(Math.random() * 256));
    }
    return btoa(octets);
}

function restaurerColonneSprint(item, board, indexSource) {
    // Retour de la colonne a sa position d'origine: on la detache d'abord
    // (l'index de reference est lu apres le move, il serait decale d'un
    // cran pour un drop vers le haut), puis insertion avant la colonne qui
    // occupait la position (null si plus personne, fin de liste).
    item.remove();
    const colonnes = Array.from(board.querySelectorAll('.sprint-col:not(.sprint-col--sans)'));
    board.insertBefore(item, colonnes[indexSource] ?? null);
}

function lierColonnesSprints(board, urlBase) {
    // Poignee = l'entete de la colonne; la colonne "Sans sprint" et les
    // boutons (actions, +) sont exclus du drag pour laisser passer les
    // modales.
    new Sortable(board, {
        group: 'sprint-colonnes',
        animation: animationMs,
        handle: '.sprint-col > header',
        draggable: '.sprint-col:not(.sprint-col--sans)',
        filter: '.sprint-col-actions, .col-add-col, .col-add',
        ghostClass: 'kb-ghost',
        chosenClass: 'kb-chosen',
        onEnd: (evt) => {
            const { item, oldIndex, newIndex } = evt;

            // Aucun deplacement (drop au meme endroit).
            if (oldIndex === newIndex) {
                return;
            }

            const sprintId = item.dataset.sprintId;
            // Position = id du sprint avant lequel inserer, ou "fin". Seules
            // les colonnes de sprints comptent (pas "Sans sprint").
            const colonnes = Array.from(board.querySelectorAll('.sprint-col:not(.sprint-col--sans)'));
            const suivante = colonnes[newIndex + 1];
            const position = suivante ? suivante.dataset.sprintId : 'fin';

            const jeton = jetonDoubleSoumis();
            const corps = new URLSearchParams();
            corps.append('sprint_' + sprintId + '_deplacer[position]', position);
            corps.append('sprint_' + sprintId + '_deplacer[_csrf_token]', jeton);

            const echec = async (reponse) => {
                // Le message court du serveur (JSON) est affiche au toast;
                // a defaut une phrase de repli.
                let message = 'Le deplacement a echoue.';
                if (reponse) {
                    try {
                        const donnees = await reponse.json();
                        if (donnees && typeof donnees.message === 'string' && donnees.message) {
                            message = donnees.message;
                        }
                    } catch (e) {
                        // Reponse non JSON: on garde le message de repli.
                    }
                }
                restaurerColonneSprint(item, board, oldIndex);
                toastSprint(message, 'danger');
            };

            fetch(urlBase + '/sprint/' + sprintId + '/deplacer', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'csrf-token': jeton },
                body: corps.toString(),
            })
                .then((reponse) => {
                    if (reponse.ok) {
                        toastSprint('Sprint déplacé.', 'success');
                    } else {
                        return echec(reponse);
                    }
                })
                .catch(() => echec(null));
        },
    });
}

function lierTachesSprints(zone, urlBase) {
    // Zone de drop = la liste de cartes d'une colonne sprint (ou "Sans
    // sprint"): la cible est l'id du sprint, ou "sans-sprint".
    new Sortable(zone, {
        group: 'sprint-taches',
        animation: animationMs,
        ghostClass: 'kb-ghost',
        chosenClass: 'kb-chosen',
        filter: '.col-vide',
        onEnd: (evt) => {
            const { item, from, to, oldIndex, newIndex } = evt;

            // Aucun deplacement (drop au meme endroit).
            if (from === to && oldIndex === newIndex) {
                return;
            }

            // Drop dans la meme colonne: le serveur ne change rien (insertion
            // en fin du sprint cible, ou rien si le sprint est inchange),
            // donc pas de POST, pas de toast: le DOM est annule.
            if (from === to) {
                item.remove();
                from.insertBefore(item, from.children[oldIndex] ?? null);
                return;
            }

            const tacheId = item.dataset.tacheId;
            // Cible = id du sprint, ou "sans-sprint" (colonne des orphelines).
            // Le serveur insere toujours en fin du sprint cible.
            const cibleId = to.dataset.sprintId;

            const jeton = jetonDoubleSoumis();
            const corps = new URLSearchParams();
            corps.append('tache_' + tacheId + '_deplacer_sprint[sprint]', cibleId);
            corps.append('tache_' + tacheId + '_deplacer_sprint[_csrf_token]', jeton);

            const echec = async (reponse) => {
                // Le message court du serveur (JSON) est affiche au toast;
                // a defaut une phrase de repli.
                let message = 'Le deplacement a echoue.';
                if (reponse) {
                    try {
                        const donnees = await reponse.json();
                        if (donnees && typeof donnees.message === 'string' && donnees.message) {
                            message = donnees.message;
                        }
                    } catch (e) {
                        // Reponse non JSON: on garde le message de repli.
                    }
                }
                const zoneSource = from;
                // Retour de la carte a sa position d'origine: on la detache
                // d'abord (l'index de reference est lu apres le move, il
                // serait decale d'un cran pour un drop vers le haut).
                item.remove();
                zoneSource.insertBefore(item, zoneSource.children[oldIndex] ?? null);
                majCompteurSprint(zoneSource);
                if (to !== from) {
                    majCompteurSprint(to);
                }
                toastSprint(message, 'danger');
            };

            fetch(urlBase + '/tache/' + tacheId + '/deplacer-sprint', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'csrf-token': jeton },
                body: corps.toString(),
            })
                .then((reponse) => {
                    if (reponse.ok) {
                        // Succes confirme: le serveur a insere en fin du
                        // sprint cible, la carte se cale la-bas dans le DOM
                        // (pas de saut au prochain rechargement).
                        to.appendChild(item);
                        majCompteurSprint(from);
                        if (to !== from) {
                            majCompteurSprint(to);
                        }
                        toastSprint('Tâche déplacée.', 'success');
                    } else {
                        return echec(reponse);
                    }
                })
                .catch(() => echec(null));
        },
    });
}

document.addEventListener('turbo:load', () => {
    // La lib CDN peut manquer (hors ligne): on ne casse pas le reste de la
    // page, les colonnes restent simples.
    if (typeof Sortable === 'undefined') {
        return;
    }
    const board = document.querySelector('.sprint-board');
    if (!board || !board.hasAttribute('data-url-base')) {
        return;
    }
    if (!board.hasAttribute('data-dnd-sprint-col-bound')) {
        board.setAttribute('data-dnd-sprint-col-bound', '');
        lierColonnesSprints(board, board.dataset.urlBase);
    }
    board.querySelectorAll('.col-cards[data-sprint-id]').forEach((zone) => {
        if (zone.hasAttribute('data-dnd-sprint-bound')) {
            return;
        }
        zone.setAttribute('data-dnd-sprint-bound', '');
        lierTachesSprints(zone, board.dataset.urlBase);
    });
});
