'use strict';

/**
 * Goldofiles — interface de la médiathèque.
 *
 * JavaScript natif, sans dépendance. Le composant s'affiche dans sa propre
 * iframe et n'hérite donc pas du jQuery du back-office : l'embarquer coûterait
 * une centaine de kilo-octets pour lui seul.
 *
 * Toutes les réponses de l'API partagent la même enveloppe et portent un objet
 * « feedback », succès comme échec. Il n'y a donc qu'un seul chemin d'affichage
 * des messages — bandeau() — et aucune erreur ne peut rester muette.
 */

(function () {
    const amorce = JSON.parse(document.getElementById('gof-amorce').textContent);

    const etat = {
        chemin: amorce.chemin || '',
        type: amorce.type || 'files',
        selection: null,
        entrees: [],
        dossiers: [],
        filtre: '',
        chargement: false,
    };

    const dom = {
        app: document.getElementById('gof-app'),
        fil: document.getElementById('gof-fil'),
        arbre: document.getElementById('gof-arbre'),
        contenu: document.getElementById('gof-contenu'),
        principal: document.getElementById('gof-principal'),
        bandeaux: document.getElementById('gof-bandeaux'),
        selection: document.getElementById('gof-selection'),
        recherche: document.getElementById('gof-recherche'),
        fichiers: document.getElementById('gof-fichiers'),
        depot: document.getElementById('gof-depot'),
        progression: document.getElementById('gof-progression'),
        progressionBarre: document.getElementById('gof-progression-barre'),
        inserer: document.getElementById('gof-inserer'),
        telecharger: document.getElementById('gof-telecharger'),
        dialogue: document.getElementById('gof-dialogue'),
        dialogueForme: document.getElementById('gof-dialogue-forme'),
        dialogueTitre: document.getElementById('gof-dialogue-titre'),
        dialogueTexte: document.getElementById('gof-dialogue-texte'),
        dialogueChamp: document.getElementById('gof-dialogue-champ'),
        dialogueAnnuler: document.getElementById('gof-dialogue-annuler'),
    };

    /* ------------------------------------------------------------------
     * Messages
     * ------------------------------------------------------------------ */

    const ICONES_BANDEAU = {
        success: 'succes',
        info: 'info',
        warning: 'alerte',
        error: 'erreur',
    };

    /**
     * Affiche un message en bandeau.
     *
     * Les messages de succès disparaissent seuls : ils confirment une action
     * que la personne vient de faire, elle n'a pas à les congédier. Les erreurs
     * restent jusqu'à fermeture explicite — une erreur qui s'efface avant
     * d'avoir été lue n'a servi à rien.
     */
    function bandeau(niveau, message, details) {
        const element = document.createElement('div');
        element.className = 'gof-bandeau gof-bandeau--' + niveau;

        const icone = document.createElement('span');
        icone.className = 'gof-i gof-i-' + (ICONES_BANDEAU[niveau] || 'info') + ' gof-bandeau__icone';
        icone.setAttribute('aria-hidden', 'true');

        const texte = document.createElement('div');
        texte.className = 'gof-bandeau__texte';
        texte.textContent = message;

        if (Array.isArray(details) && details.length > 0) {
            const liste = document.createElement('ul');
            liste.className = 'gof-bandeau__detail';

            details.forEach(function (detail) {
                const ligne = document.createElement('li');
                ligne.textContent = detail;
                liste.appendChild(ligne);
            });

            texte.appendChild(liste);
        }

        const fermer = document.createElement('button');
        fermer.type = 'button';
        fermer.className = 'gof-i gof-i-fermer gof-bandeau__fermer';
        fermer.setAttribute('aria-label', 'Fermer le message');
        fermer.addEventListener('click', function () {
            retirerBandeau(element);
        });

        element.append(icone, texte, fermer);
        dom.bandeaux.appendChild(element);

        if (niveau === 'success' || niveau === 'info') {
            window.setTimeout(function () {
                retirerBandeau(element);
            }, 4000);
        }
    }

    function retirerBandeau(element) {
        if (!element.parentNode) {
            return;
        }

        element.classList.add('gof-bandeau--sortie');
        window.setTimeout(function () {
            element.remove();
        }, 180);
    }

    /* ------------------------------------------------------------------
     * Appels à l'API
     * ------------------------------------------------------------------ */

    /**
     * Appelle l'API et affiche systématiquement le feedback reçu.
     *
     * Une panne réseau ou une réponse illisible produisent elles aussi un
     * bandeau : sans cela, un clic sans effet visible laisserait croire que
     * l'action a fonctionné.
     */
    async function api(action, donnees, options) {
        const reglages = options || {};
        const mutation = reglages.mutation === true;

        // Le type d'ouverture accompagne toutes les requêtes, pas seulement le
        // listing : c'est lui qui détermine le dossier auquel l'action est
        // confinée côté serveur. Sans lui, un renommage sous la racine des
        // images serait jugé hors périmètre et refusé.
        const parametres = Object.assign({ type: etat.type }, donnees || {});

        let url = amorce.api + '?action=' + encodeURIComponent(action);
        let corps = null;
        const entetes = {};

        if (mutation) {
            corps = new FormData();
            Object.keys(parametres).forEach(function (cle) {
                corps.append(cle, parametres[cle]);
            });
            entetes['X-Goldofiles-Csrf'] = amorce.csrf;
        } else {
            Object.keys(parametres).forEach(function (cle) {
                url += '&' + encodeURIComponent(cle) + '=' + encodeURIComponent(parametres[cle]);
            });
        }

        let charge;

        try {
            const reponse = await fetch(url, {
                method: mutation ? 'POST' : 'GET',
                body: corps,
                headers: entetes,
                credentials: 'same-origin',
            });

            charge = await reponse.json();
        } catch (erreur) {
            bandeau('error', 'La communication avec le serveur a échoué. Vérifiez votre connexion.');

            return null;
        }

        if (charge.feedback) {
            bandeau(charge.feedback.level, charge.feedback.message, detailsRefus(charge));
        }

        return charge.ok ? charge.data : null;
    }

    /**
     * Détaille les fichiers refusés d'un dépôt par lot.
     */
    function detailsRefus(charge) {
        if (!charge.data || !Array.isArray(charge.data.rejected) || charge.data.rejected.length === 0) {
            return null;
        }

        return charge.data.rejected.map(function (refus) {
            return refus.name + ' — ' + refus.reason;
        });
    }

    /* ------------------------------------------------------------------
     * Rendu
     * ------------------------------------------------------------------ */

    const ICONES_EXTENSION = {
        pdf: 'fichier-pdf',
        doc: 'fichier-word',
        docx: 'fichier-word',
        odt: 'fichier-word',
        xls: 'fichier-excel',
        xlsx: 'fichier-excel',
        ods: 'fichier-excel',
        csv: 'fichier-csv',
        ppt: 'fichier-powerpoint',
        pptx: 'fichier-powerpoint',
        odp: 'fichier-powerpoint',
        zip: 'fichier-archive',
        txt: 'fichier-texte',
        rtf: 'fichier-texte',
        mp3: 'fichier-audio',
        m4a: 'fichier-audio',
        ogg: 'fichier-audio',
        mp4: 'fichier-video',
        webm: 'fichier-video',
    };

    const EXTENSIONS_IMAGE = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg'];

    function iconePour(entree) {
        if (entree.isDir) {
            return 'dossier';
        }

        if (EXTENSIONS_IMAGE.indexOf(entree.extension) !== -1) {
            return 'fichier-image';
        }

        return ICONES_EXTENSION[entree.extension] || 'fichier';
    }

    async function charger(chemin) {
        etat.chargement = true;
        dom.contenu.innerHTML = '<div class="gof-chargement">'
            + '<span class="gof-i gof-i-attente gof-chargement__icone" aria-hidden="true"></span>'
            + '<span>Chargement…</span></div>';

        const donnees = await api('list', { path: chemin, type: etat.type });

        etat.chargement = false;

        if (!donnees) {
            dom.contenu.innerHTML = '';

            return;
        }

        etat.chemin = donnees.path;
        etat.dossiers = donnees.dirs;
        etat.entrees = donnees.files;
        etat.selection = null;

        appliquerPermissions(donnees.permissions);
        rendreFil(donnees.breadcrumb);
        rendreArbre(donnees.tree);
        rendreContenu();
        rendreSelection();
    }

    function rendreFil(chemin) {
        dom.fil.innerHTML = '';

        chemin.forEach(function (etape, index) {
            if (index > 0) {
                const separateur = document.createElement('span');
                separateur.className = 'gof-i gof-i-chevron-droite gof-fil__separateur';
                separateur.setAttribute('aria-hidden', 'true');
                dom.fil.appendChild(separateur);
            }

            const lien = document.createElement('button');
            lien.type = 'button';
            lien.className = 'gof-fil__lien';
            lien.textContent = etape.name;
            lien.addEventListener('click', function () {
                charger(etape.path);
            });

            dom.fil.appendChild(lien);
        });
    }

    function rendreArbre(branches) {
        dom.arbre.innerHTML = '';
        dom.arbre.appendChild(construireArbre(
            [{ path: '', name: amorce.titre, children: branches }]
        ));
    }

    function construireArbre(branches) {
        const liste = document.createElement('ul');
        liste.className = 'gof-arbre';

        branches.forEach(function (branche) {
            const item = document.createElement('li');

            const noeud = document.createElement('button');
            noeud.type = 'button';
            noeud.className = 'gof-arbre__noeud';
            noeud.setAttribute('aria-current', branche.path === etat.chemin ? 'true' : 'false');

            const icone = document.createElement('span');
            icone.className = 'gof-i gof-i-' + (branche.path === '' ? 'racine' : 'dossier');
            icone.setAttribute('aria-hidden', 'true');

            const nom = document.createElement('span');
            nom.className = 'gof-arbre__nom';
            nom.textContent = branche.name;

            noeud.append(icone, nom);
            noeud.addEventListener('click', function () {
                charger(branche.path);
            });

            accepterDepotSurDossier(noeud, branche.path);

            item.appendChild(noeud);

            if (branche.children && branche.children.length > 0) {
                item.appendChild(construireArbre(branche.children));
            }

            liste.appendChild(item);
        });

        return liste;
    }

    function rendreContenu() {
        const filtre = etat.filtre.toLowerCase();
        const correspond = function (entree) {
            return filtre === '' || entree.name.toLowerCase().indexOf(filtre) !== -1;
        };

        const dossiers = etat.dossiers.filter(correspond);
        const fichiers = etat.entrees.filter(correspond);

        dom.contenu.innerHTML = '';

        if (dossiers.length === 0 && fichiers.length === 0) {
            dom.contenu.appendChild(rendreVide());

            return;
        }

        if (dossiers.length > 0) {
            dom.contenu.appendChild(titreSection('Dossiers'));
            dom.contenu.appendChild(rendreGrille(dossiers));
        }

        if (fichiers.length > 0) {
            dom.contenu.appendChild(titreSection('Fichiers'));
            dom.contenu.appendChild(rendreGrille(fichiers));
        }
    }

    function titreSection(libelle) {
        const titre = document.createElement('h2');
        titre.className = 'gof-section__titre';
        titre.textContent = libelle;

        return titre;
    }

    function rendreVide() {
        const vide = document.createElement('div');
        vide.className = 'gof-vide';

        const icone = document.createElement('span');
        icone.className = 'gof-i gof-i-dossier-ouvert gof-vide__icone';
        icone.setAttribute('aria-hidden', 'true');

        const texte = document.createElement('p');
        texte.textContent = etat.filtre === ''
            ? 'Ce dossier est vide.'
            : 'Aucun élément ne correspond à « ' + etat.filtre + ' ».';

        vide.append(icone, texte);

        return vide;
    }

    function rendreGrille(entrees) {
        const grille = document.createElement('ul');
        grille.className = 'gof-grille';

        entrees.forEach(function (entree) {
            grille.appendChild(rendreEntree(entree));
        });

        return grille;
    }

    function rendreEntree(entree) {
        const item = document.createElement('li');
        item.className = 'gof-item';

        const bouton = document.createElement('button');
        bouton.type = 'button';
        bouton.className = 'gof-entree';
        bouton.setAttribute('aria-selected', 'false');
        bouton.dataset.chemin = entree.path;

        const apercu = document.createElement('span');
        apercu.className = 'gof-entree__apercu';

        if (entree.thumbUrl) {
            const image = document.createElement('img');
            image.className = 'gof-entree__image';
            image.src = entree.thumbUrl;
            image.alt = '';
            image.loading = 'lazy';

            // Une vignette qui ne se produit pas — image trop grande, format
            // que GD ne sait pas décoder — ne doit pas laisser un cadre vide :
            // on retombe sur le pictogramme du type de fichier.
            image.addEventListener('error', function () {
                image.replaceWith(icone(entree));
            });

            apercu.appendChild(image);
        } else {
            apercu.appendChild(icone(entree));
        }

        const nom = document.createElement('span');
        nom.className = 'gof-entree__nom';
        nom.textContent = entree.name;
        nom.title = entree.name;

        const meta = document.createElement('span');
        meta.className = 'gof-entree__meta';
        meta.textContent = entree.isDir ? '' : entree.sizeLabel + ' · ' + entree.dateLabel;

        bouton.append(apercu, nom, meta);
        bouton.addEventListener('click', function () {
            selectionner(entree, bouton);
        });
        bouton.addEventListener('dblclick', function () {
            activer(entree);
        });

        item.append(bouton, rendreActions(entree));

        if (entree.isDir) {
            accepterDepotSurDossier(bouton, entree.path);
        } else {
            rendreDeplacable(bouton, entree);
        }

        return item;
    }

    function icone(entree) {
        const element = document.createElement('span');
        element.className = 'gof-i gof-i-' + iconePour(entree) + ' gof-entree__icone'
            + (entree.isDir ? ' gof-entree__icone--dossier' : '');
        element.setAttribute('aria-hidden', 'true');

        return element;
    }

    function rendreActions(entree) {
        const actions = document.createElement('div');
        actions.className = 'gof-entree__actions';

        const boutons = [
            { icone: 'renommer', libelle: 'Renommer', permission: entree.isDir ? 'dirs.rename' : 'files.rename', action: demanderRenommage },
            { icone: 'supprimer', libelle: 'Supprimer', permission: entree.isDir ? 'dirs.delete' : 'files.delete', action: demanderSuppression },
        ];

        boutons.forEach(function (definition) {
            if (!permis(definition.permission)) {
                return;
            }

            const bouton = document.createElement('button');
            bouton.type = 'button';
            bouton.className = 'gof-i gof-i-' + definition.icone + ' gof-entree__action';
            bouton.title = definition.libelle;
            bouton.setAttribute('aria-label', definition.libelle + ' ' + entree.name);
            bouton.addEventListener('click', function (evenement) {
                evenement.stopPropagation();
                definition.action(entree);
            });

            actions.appendChild(bouton);
        });

        return actions;
    }

    /* ------------------------------------------------------------------
     * Sélection
     * ------------------------------------------------------------------ */

    function selectionner(entree, bouton) {
        dom.contenu.querySelectorAll('.gof-entree[aria-selected="true"]').forEach(function (autre) {
            autre.setAttribute('aria-selected', 'false');
        });

        if (etat.selection && etat.selection.path === entree.path) {
            etat.selection = null;
        } else {
            etat.selection = entree;
            bouton.setAttribute('aria-selected', 'true');
        }

        rendreSelection();
    }

    function rendreSelection() {
        const selection = etat.selection;

        dom.selection.innerHTML = '';

        if (!selection) {
            const vide = document.createElement('span');
            vide.textContent = 'Aucun élément sélectionné';
            dom.selection.appendChild(vide);

            dom.inserer.disabled = true;
            dom.telecharger.disabled = true;

            return;
        }

        const nom = document.createElement('span');
        nom.className = 'gof-selection__nom';
        nom.textContent = selection.name;

        const meta = document.createElement('span');
        meta.textContent = selection.isDir ? 'Dossier' : selection.sizeLabel;

        dom.selection.append(nom, meta);

        dom.inserer.disabled = selection.isDir;
        dom.telecharger.disabled = selection.isDir;
    }

    /**
     * Double-clic : on entre dans un dossier, on insère un fichier.
     */
    function activer(entree) {
        if (entree.isDir) {
            charger(entree.path);

            return;
        }

        inserer(entree);
    }

    /* ------------------------------------------------------------------
     * Retour vers CKEditor
     * ------------------------------------------------------------------ */

    /**
     * Renvoie l'URL du fichier à l'éditeur appelant.
     *
     * CKEditor 4 ouvre la médiathèque dans une fenêtre et attend qu'on rappelle
     * la fonction dont il a passé le numéro. Hors contexte éditeur, on se
     * contente de copier l'URL : le composant reste utilisable seul.
     */
    function inserer(entree) {
        if (!entree || entree.isDir || !entree.url) {
            return;
        }

        const absolue = new URL(entree.url, window.location.href).href;

        if (amorce.opener === 'ckeditor' && window.opener && window.opener.CKEDITOR) {
            window.opener.CKEDITOR.tools.callFunction(amorce.funcNum, absolue);
            window.close();

            return;
        }

        if (navigator.clipboard) {
            navigator.clipboard.writeText(absolue).then(function () {
                bandeau('success', 'URL copiée dans le presse-papiers.');
            }, function () {
                bandeau('info', absolue);
            });

            return;
        }

        bandeau('info', absolue);
    }

    /* ------------------------------------------------------------------
     * Dialogue
     * ------------------------------------------------------------------ */

    /**
     * Ouvre le dialogue et résout avec la saisie, ou null si annulation.
     */
    function demander(options) {
        return new Promise(function (resoudre) {
            dom.dialogueTitre.textContent = options.titre;
            dom.dialogueTexte.textContent = options.texte || '';
            dom.dialogueTexte.hidden = !options.texte;

            const avecChamp = Object.prototype.hasOwnProperty.call(options, 'valeur');
            dom.dialogueChamp.hidden = !avecChamp;
            dom.dialogueChamp.value = options.valeur || '';

            const valider = document.getElementById('gof-dialogue-valider');
            valider.textContent = options.libelleValider || 'Valider';
            valider.classList.toggle('gof-bouton--danger', options.danger === true);

            const terminer = function (resultat) {
                dom.dialogueForme.removeEventListener('submit', surSoumission);
                dom.dialogueAnnuler.removeEventListener('click', surAnnulation);
                dom.dialogue.close();
                resoudre(resultat);
            };

            const surSoumission = function (evenement) {
                evenement.preventDefault();
                terminer(avecChamp ? dom.dialogueChamp.value.trim() : true);
            };

            const surAnnulation = function () {
                terminer(null);
            };

            dom.dialogueForme.addEventListener('submit', surSoumission);
            dom.dialogueAnnuler.addEventListener('click', surAnnulation);

            dom.dialogue.showModal();

            if (avecChamp) {
                dom.dialogueChamp.focus();
                dom.dialogueChamp.select();
            }
        });
    }

    /* ------------------------------------------------------------------
     * Actions
     * ------------------------------------------------------------------ */

    async function demanderNouveauDossier() {
        const nom = await demander({
            titre: 'Nouveau dossier',
            valeur: '',
            libelleValider: 'Créer',
        });

        if (!nom) {
            return;
        }

        if (await api('mkdir', { path: etat.chemin, name: nom }, { mutation: true })) {
            charger(etat.chemin);
        }
    }

    async function demanderRenommage(entree) {
        const nom = await demander({
            titre: 'Renommer',
            valeur: entree.name,
            libelleValider: 'Renommer',
        });

        if (!nom || nom === entree.name) {
            return;
        }

        if (await api('rename', { path: entree.path, name: nom }, { mutation: true })) {
            charger(etat.chemin);
        }
    }

    async function demanderSuppression(entree) {
        const confirme = await demander({
            titre: 'Supprimer',
            texte: entree.isDir
                ? 'Le dossier « ' + entree.name +' » et tout son contenu seront supprimés. Cette action est définitive.'
                : 'Le fichier « ' + entree.name + ' » sera supprimé. Cette action est définitive.',
            libelleValider: 'Supprimer',
            danger: true,
        });

        if (!confirme) {
            return;
        }

        if (await api('delete', { path: entree.path }, { mutation: true }) !== null) {
            charger(etat.chemin);
        }
    }

    /* ------------------------------------------------------------------
     * Mise à jour du composant
     * ------------------------------------------------------------------ */

    const boutonVersion = document.getElementById('gof-version');
    const libelleVersion = 'Goldofiles ' + amorce.version;

    /**
     * Vérifie la dernière release, puis l'installe après confirmation.
     *
     * Le serveur répond « à jour » par un bandeau d'information : il n'y a
     * rien à faire ici dans ce cas. Après une mise à jour, la page est
     * rechargée pour charger le nouveau JavaScript et la nouvelle feuille.
     */
    async function verifierMiseAJour() {
        boutonVersion.disabled = true;
        const version = await api('version');
        boutonVersion.disabled = false;

        if (!version || !version.disponible) {
            return;
        }

        const confirme = await demander({
            titre: 'Mise à jour',
            texte: 'La version ' + version.derniere + ' est disponible, vous utilisez la '
                + version.courante + '. Les fichiers de la médiathèque seront remplacés ; '
                + 'sa configuration est conservée.',
            libelleValider: 'Mettre à jour',
        });

        if (!confirme) {
            return;
        }

        boutonVersion.disabled = true;
        boutonVersion.textContent = 'Mise à jour…';

        if (await api('update', {}, { mutation: true })) {
            window.setTimeout(function () {
                window.location.reload();
            }, 1500);

            return;
        }

        boutonVersion.disabled = false;
        boutonVersion.textContent = libelleVersion;
    }

    if (amorce.majPossible) {
        boutonVersion.hidden = false;
        boutonVersion.addEventListener('click', verifierMiseAJour);
    }

    /* ------------------------------------------------------------------
     * Dépôt de fichiers
     * ------------------------------------------------------------------ */

    async function envoyer(fichiers) {
        if (fichiers.length === 0) {
            return;
        }

        const corps = new FormData();
        corps.append('path', etat.chemin);
        corps.append('type', etat.type);

        Array.prototype.forEach.call(fichiers, function (fichier) {
            corps.append('files[]', fichier);
        });

        dom.progression.hidden = false;
        dom.progressionBarre.style.width = '0%';

        const charge = await envoyerAvecProgression(
            amorce.api + '?action=upload',
            corps,
            function (pourcentage) {
                dom.progressionBarre.style.width = pourcentage + '%';
            }
        );

        dom.progression.hidden = true;

        if (!charge) {
            bandeau('error', 'Le dépôt a échoué. Vérifiez votre connexion.');

            return;
        }

        if (charge.feedback) {
            bandeau(charge.feedback.level, charge.feedback.message, detailsRefus(charge));
        }

        charger(etat.chemin);
    }

    /**
     * XMLHttpRequest et non fetch : c'est la seule API qui rapporte
     * l'avancement du téléversement. Sur un lot de photos, une barre de
     * progression change tout — sans elle, l'interface paraît figée.
     */
    function envoyerAvecProgression(url, corps, surProgression) {
        return new Promise(function (resoudre) {
            const requete = new XMLHttpRequest();

            requete.open('POST', url);
            requete.setRequestHeader('X-Goldofiles-Csrf', amorce.csrf);
            requete.withCredentials = true;

            requete.upload.addEventListener('progress', function (evenement) {
                if (evenement.lengthComputable) {
                    surProgression(Math.round((evenement.loaded / evenement.total) * 100));
                }
            });

            requete.addEventListener('load', function () {
                try {
                    resoudre(JSON.parse(requete.responseText));
                } catch (erreur) {
                    resoudre(null);
                }
            });

            requete.addEventListener('error', function () {
                resoudre(null);
            });

            requete.send(corps);
        });
    }

    /* ------------------------------------------------------------------
     * Glisser-déposer
     * ------------------------------------------------------------------ */

    let compteurDepot = 0;

    function brancherDepotFichiers() {
        ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(function (evenement) {
            dom.principal.addEventListener(evenement, function (e) {
                e.preventDefault();
                e.stopPropagation();
            });
        });

        dom.principal.addEventListener('dragenter', function (e) {
            if (!depotDeFichiers(e)) {
                return;
            }

            compteurDepot += 1;
            dom.depot.hidden = false;
        });

        dom.principal.addEventListener('dragleave', function () {
            compteurDepot -= 1;

            if (compteurDepot <= 0) {
                compteurDepot = 0;
                dom.depot.hidden = true;
            }
        });

        dom.principal.addEventListener('drop', function (e) {
            compteurDepot = 0;
            dom.depot.hidden = true;

            if (depotDeFichiers(e) && permis('files.upload')) {
                envoyer(e.dataTransfer.files);
            }
        });
    }

    /**
     * Le glissement transporte-t-il des fichiers du système, par opposition à
     * une entrée de la médiathèque qu'on déplace ?
     */
    function depotDeFichiers(evenement) {
        const types = evenement.dataTransfer && evenement.dataTransfer.types;

        return types && Array.prototype.indexOf.call(types, 'Files') !== -1;
    }

    function rendreDeplacable(element, entree) {
        if (!permis('files.move')) {
            return;
        }

        element.draggable = true;
        element.addEventListener('dragstart', function (evenement) {
            evenement.dataTransfer.setData('application/x-goldofiles', entree.path);
            evenement.dataTransfer.effectAllowed = 'move';
        });
    }

    /**
     * Rend un dossier — de la liste ou de l'arborescence — capable de recevoir
     * un élément déplacé.
     */
    function accepterDepotSurDossier(element, cheminDossier) {
        element.addEventListener('dragover', function (evenement) {
            if (evenement.dataTransfer.types.indexOf('application/x-goldofiles') !== -1) {
                evenement.preventDefault();
                evenement.dataTransfer.dropEffect = 'move';
            }
        });

        element.addEventListener('drop', async function (evenement) {
            const source = evenement.dataTransfer.getData('application/x-goldofiles');

            if (!source) {
                return;
            }

            evenement.preventDefault();
            evenement.stopPropagation();

            if (await api('move', { path: source, target: cheminDossier }, { mutation: true })) {
                charger(etat.chemin);
            }
        });
    }

    /* ------------------------------------------------------------------
     * Permissions
     * ------------------------------------------------------------------ */

    let permissions = amorce.permissions || {};

    function permis(chemin) {
        const parties = chemin.split('.');
        let noeud = permissions;

        for (let index = 0; index < parties.length; index += 1) {
            if (!noeud || typeof noeud !== 'object') {
                return false;
            }

            noeud = noeud[parties[index]];
        }

        return noeud === true;
    }

    /**
     * Masque les commandes que la configuration désactive.
     *
     * Le serveur refuse déjà ces actions : ce masquage est un confort
     * d'interface, jamais un contrôle de sécurité.
     */
    function appliquerPermissions(recues) {
        if (recues) {
            permissions = recues;
        }

        document.querySelectorAll('[data-permission]').forEach(function (element) {
            element.hidden = !permis(element.dataset.permission);
        });
    }

    /* ------------------------------------------------------------------
     * Branchements
     * ------------------------------------------------------------------ */

    document.getElementById('gof-nouveau-dossier').addEventListener('click', demanderNouveauDossier);
    document.getElementById('gof-recharger').addEventListener('click', function () {
        charger(etat.chemin);
    });

    document.getElementById('gof-deposer').addEventListener('click', function () {
        dom.fichiers.click();
    });

    dom.fichiers.addEventListener('change', function () {
        envoyer(dom.fichiers.files);
        dom.fichiers.value = '';
    });

    /*
     * Affichage grille ou liste.
     *
     * Sous 640 px la grille n'a plus de sens : les vignettes deviennent
     * minuscules et les noms sont tronqués. La liste est donc imposée, et le
     * bouton de bascule masqué en CSS — laisser une commande visible qui ne
     * fait rien serait pire que de la retirer.
     *
     * La préférence de bureau est conservée à part : en repassant au large,
     * on retrouve l'affichage choisi plutôt que la liste héritée du mobile.
     */
    const petitEcran = window.matchMedia('(max-width: 640px)');

    let preferenceVue = 'grille';

    try {
        if (window.localStorage.getItem('goldofiles-vue') === 'liste') {
            preferenceVue = 'liste';
        }
    } catch (erreur) {
        // Mode privé ou stockage refusé : on garde l'affichage par défaut.
    }

    function appliquerVue() {
        const vue = petitEcran.matches ? 'liste' : preferenceVue;

        dom.app.dataset.vue = vue;
        document.querySelector('#gof-vue .gof-i').className
            = 'gof-i gof-i-' + (vue === 'grille' ? 'vue-liste' : 'vue-grille');
    }

    document.getElementById('gof-vue').addEventListener('click', function () {
        preferenceVue = preferenceVue === 'grille' ? 'liste' : 'grille';

        try {
            window.localStorage.setItem('goldofiles-vue', preferenceVue);
        } catch (erreur) {
            // La préférence n'est pas mémorisée, ce n'est pas une raison
            // d'interrompre la bascule.
        }

        appliquerVue();
    });

    // Rotation d'un téléphone, redimensionnement d'une fenêtre : l'affichage suit.
    petitEcran.addEventListener('change', appliquerVue);

    dom.recherche.addEventListener('input', function () {
        etat.filtre = this.value.trim();
        rendreContenu();
    });

    dom.inserer.addEventListener('click', function () {
        inserer(etat.selection);
    });

    dom.telecharger.addEventListener('click', function () {
        if (etat.selection && !etat.selection.isDir) {
            window.location.href = amorce.api + '?action=download&path='
                + encodeURIComponent(etat.selection.path);
        }
    });

    document.addEventListener('keydown', function (evenement) {
        if (evenement.key === 'Escape' && !dom.dialogue.open && amorce.opener === 'ckeditor') {
            window.close();
        }

        if (evenement.key === 'Enter' && !dom.dialogue.open && etat.selection) {
            activer(etat.selection);
        }
    });

    appliquerVue();
    brancherDepotFichiers();
    appliquerPermissions(null);
    charger(etat.chemin);
}());
