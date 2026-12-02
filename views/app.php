<?php

/**
 * Gabarit de l'interface.
 *
 * Variables attendues :
 *
 * @var \Goldofiles\App $app
 * @var array<string, mixed> $amorce Données d'amorçage transmises au JavaScript.
 * @var string $titre
 * @var string $nonce Nonce CSP à porter sur les blocs en ligne.
 * @var string $assets Préfixe d'URL des assets compilés.
 *
 * Les assets portent le numéro de version dans leur URL : après une mise à
 * jour, le navigateur ne doit pas garder l'ancien JavaScript en cache.
 */

use Goldofiles\Http\Response;

/** Échappement HTML — jamais d'affichage de donnée sans passer par là. */
$e = static fn (string $valeur): string => htmlspecialchars($valeur, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $e($titre) ?></title>
<link rel="stylesheet" href="<?= $e($assets) ?>css/goldofiles.css?v=<?= $e($amorce['version']) ?>">
</head>
<body>

<div class="gof-app" id="gof-app" data-vue="grille">

    <header class="gof-entete">
        <nav class="gof-fil" id="gof-fil" aria-label="Fil d'Ariane"></nav>

        <div class="gof-recherche">
            <span class="gof-i gof-i-rechercher gof-recherche__icone" aria-hidden="true"></span>
            <input
                type="search"
                id="gof-recherche"
                class="gof-recherche__champ"
                placeholder="Filtrer…"
                aria-label="Filtrer le contenu du dossier">
        </div>

        <div class="gof-outils">
            <button type="button" class="gof-bouton gof-bouton--icone gof-vue" id="gof-vue"
                title="Changer d'affichage" aria-label="Changer d'affichage">
                <span class="gof-i gof-i-vue-liste" aria-hidden="true"></span>
            </button>

            <button type="button" class="gof-bouton gof-bouton--icone" id="gof-recharger"
                title="Recharger" aria-label="Recharger">
                <span class="gof-i gof-i-recharger" aria-hidden="true"></span>
            </button>

            <button type="button" class="gof-bouton" id="gof-nouveau-dossier" data-permission="dirs.create">
                <span class="gof-i gof-i-dossier-plus" aria-hidden="true"></span>
                <span class="gof-bouton__libelle">Nouveau dossier</span>
            </button>

            <button type="button" class="gof-bouton gof-bouton--primaire" id="gof-deposer" data-permission="files.upload">
                <span class="gof-i gof-i-deposer" aria-hidden="true"></span>
                <span class="gof-bouton__libelle">Déposer</span>
            </button>

            <input type="file" id="gof-fichiers" class="gof-visuellement-cache" multiple>
        </div>
    </header>

    <aside class="gof-aside">
        <h2 class="gof-aside__titre">Dossiers</h2>
        <div id="gof-arbre"></div>
    </aside>

    <main class="gof-principal" id="gof-principal">
        <div class="gof-progression" id="gof-progression" hidden>
            <div class="gof-progression__barre" id="gof-progression-barre"></div>
        </div>

        <div id="gof-contenu"></div>

        <div class="gof-depot" id="gof-depot" hidden>
            <span class="gof-i gof-i-deposer" aria-hidden="true"></span>
            <span>Déposez vos fichiers ici</span>
        </div>
    </main>

    <footer class="gof-pied">
        <div class="gof-selection" id="gof-selection">
            <span>Aucun élément sélectionné</span>
        </div>

        <div class="gof-outils">
            <button type="button" class="gof-version" id="gof-version" hidden
                title="Rechercher une mise à jour"><?= $e('Goldofiles ' . $amorce['version']) ?></button>

            <button type="button" class="gof-bouton" id="gof-telecharger" disabled>
                <span class="gof-i gof-i-telecharger" aria-hidden="true"></span>
                <span>Télécharger</span>
            </button>

            <button type="button" class="gof-bouton gof-bouton--primaire" id="gof-inserer" disabled>
                <span class="gof-i gof-i-valider" aria-hidden="true"></span>
                <span>Insérer</span>
            </button>
        </div>
    </footer>

</div>

<div class="gof-bandeaux" id="gof-bandeaux" role="status" aria-live="polite"></div>

<dialog class="gof-dialogue" id="gof-dialogue">
    <form method="dialog" class="gof-dialogue__forme" id="gof-dialogue-forme">
        <h2 class="gof-dialogue__titre" id="gof-dialogue-titre"></h2>
        <p class="gof-dialogue__texte" id="gof-dialogue-texte"></p>
        <input type="text" class="gof-dialogue__champ" id="gof-dialogue-champ" hidden>

        <div class="gof-dialogue__actions">
            <button type="button" class="gof-bouton" id="gof-dialogue-annuler">Annuler</button>
            <button type="submit" class="gof-bouton gof-bouton--primaire" id="gof-dialogue-valider">Valider</button>
        </div>
    </form>
</dialog>

<script type="application/json" id="gof-amorce" nonce="<?= $e($nonce) ?>"><?= Response::jsonForHtml($amorce) ?></script>
<script src="<?= $e($assets) ?>js/goldofiles.js?v=<?= $e($amorce['version']) ?>" nonce="<?= $e($nonce) ?>"></script>

</body>
</html>
