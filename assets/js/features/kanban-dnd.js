// Drag-and-drop du kanban (SortableJS, CDN dans le layout), deux niveaux :
// cartes entre les colonnes (zones .col-cards) et colonnes entre elles
// (poignee = entete de colonne, groupe distinct des cartes). Deplacement
// optimiste dans le DOM + POST de l'endpoint "deplacer", toast vert en
// succes, rollback + toast rouge en cas d'echec (aucun echec silencieux).
// turbo:load plutot que DOMContentLoaded: avec Turbo, naviguer remplace le
// <body> sans recharger le document et DOMContentLoaded ne se reproduit pas.
// Le guard data-dnd-bound evite un double-bind (hash d'asset change).

// Memes delai et gabarit que le toast du layout et le DnD sprints.
const delaiToastMs = 5000;
const animationMs = 150;
// Jeton CSRF: 18 octets aleatoires, soit 24 caracteres apres btoa.
const octetsJeton = 18;

function majCompteur(zone) {
    // Le compteur de la colonne est le span .col-count de l'entete de la
    // section qui porte la zone; le DOM est deja a jour (deplacement
    // optimiste), on recompte donc les cartes presentes.
    const nb = zone.querySelectorAll('.col-card').length;
    const section = zone.closest('.column');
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
    // Le placeholder "Aucune tache." ne doit rester visible que si la
    // colonne est vide, comme au rendu serveur.
    const placeholder = zone.querySelector('.col-vide');
    if (placeholder) {
        placeholder.hidden = nb > 0;
    }
}

function toast(message, type) {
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

function restaurerCarte(item, zoneSource, indexSource) {
    // Retour de la carte a sa position d'origine: on la detache d'abord
    // (l'index de reference est lu apres le move, il serait decale d'un
    // cran pour un drop vers le haut), puis insertion avant l'enfant qui
    // occupait la position (null si fin de liste).
    item.remove();
    zoneSource.insertBefore(item, zoneSource.children[indexSource] ?? null);
}

function restaurerColonne(item, board, indexSource) {
    // Retour de la colonne a sa position d'origine: on la detache d'abord
    // (l'index de reference est lu apres le move, il serait decale d'un
    // cran pour un drop vers le haut), puis insertion avant la colonne qui
    // occupait la position (null si plus personne, fin de liste).
    item.remove();
    const colonnes = Array.from(board.querySelectorAll('.column'));
    board.insertBefore(item, colonnes[indexSource] ?? null);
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

function lierColonnes(board, urlBase) {
    // Poignee = l'entete de la colonne; les boutons d'action de la colonne
    // (modifier/supprimer) sont exclus du drag pour laisser passer les modales.
    new Sortable(board, {
        group: 'kanban-colonnes',
        animation: animationMs,
        handle: '.kb-column > header',
        draggable: '.column',
        filter: '.colonne-actions, .col-add-col',
        ghostClass: 'kb-ghost',
        chosenClass: 'kb-chosen',
        onEnd: (evt) => {
            const { item, oldIndex, newIndex } = evt;

            // Aucun deplacement (drop au meme endroit).
            if (oldIndex === newIndex) {
                return;
            }

            const colonneId = item.dataset.colonneId;
            // Position = id de la colonne avant laquelle inserer, ou "fin".
            const colonnes = Array.from(board.querySelectorAll('.column'));
            const suivante = colonnes[newIndex + 1];
            const position = suivante ? suivante.dataset.colonneId : 'fin';

            const jeton = jetonDoubleSoumis();
            const corps = new URLSearchParams();
            corps.append('colonne_' + colonneId + '_deplacer[position]', position);
            corps.append('colonne_' + colonneId + '_deplacer[_csrf_token]', jeton);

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
                restaurerColonne(item, board, oldIndex);
                toast(message, 'danger');
            };

            fetch(urlBase + '/colonne/' + colonneId + '/deplacer', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'csrf-token': jeton },
                body: corps.toString(),
            })
                .then((reponse) => {
                    if (reponse.ok) {
                        toast('Colonne déplacée.', 'success');
                    } else {
                        return echec(reponse);
                    }
                })
                .catch(() => echec(null));
        },
    });
}

function lierCartes(zone, urlBase) {
    new Sortable(zone, {
        group: 'kanban',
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

            const tacheId = item.dataset.tacheId;
            const cibleId = to.dataset.colonneId;
            // Position = id de la carte avant laquelle inserer, ou "fin". Seuls
            // les .col-card comptent: le placeholder "Aucune tache." d'une
            // colonne vide n'est pas une carte (deposer dessus = "fin").
            const cartes = Array.from(to.querySelectorAll('.col-card'));
            const suivante = cartes[newIndex + 1];
            const position = suivante ? suivante.dataset.tacheId : 'fin';

            const jeton = jetonDoubleSoumis();
            const corps = new URLSearchParams();
            corps.append('tache_' + tacheId + '_deplacer[colonne]', cibleId);
            corps.append('tache_' + tacheId + '_deplacer[position]', position);
            corps.append('tache_' + tacheId + '_deplacer[_csrf_token]', jeton);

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
                restaurerCarte(item, from, oldIndex);
                majCompteur(from);
                if (to !== from) {
                    majCompteur(to);
                }
                toast(message, 'danger');
            };

            fetch(urlBase + '/tache/' + tacheId + '/deplacer', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'csrf-token': jeton },
                body: corps.toString(),
            })
                .then((reponse) => {
                    if (reponse.ok) {
                        // Succes confirme: toast vert, compteurs a jour.
                        majCompteur(from);
                        if (to !== from) {
                            majCompteur(to);
                        }
                        toast('Tâche déplacée.', 'success');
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
    // page, les cartes restent simples.
    if (typeof Sortable === 'undefined') {
        return;
    }
    const board = document.querySelector('.kanban-board');
    if (!board || !board.hasAttribute('data-url-base')) {
        return;
    }
    if (!board.hasAttribute('data-dnd-col-bound')) {
        board.setAttribute('data-dnd-col-bound', '');
        lierColonnes(board, board.dataset.urlBase);
    }
    board.querySelectorAll('.col-cards').forEach((zone) => {
        if (zone.hasAttribute('data-dnd-bound')) {
            return;
        }
        zone.setAttribute('data-dnd-bound', '');
        lierCartes(zone, board.dataset.urlBase);
    });
});
