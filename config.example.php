<?php

/**
 * Goldofiles — configuration.
 *
 * Copier ce fichier en « config.php » à côté et l'adapter. config.php n'est pas
 * versionné : il contient des chemins propres au serveur.
 *
 * Tout ce qui n'est pas déclaré ici prend la valeur de Goldofiles\Config::defaults().
 * Le minimum utile tient dans les deux premières sections.
 */

return [

    /* -----------------------------------------------------------------
     * Stockage — obligatoire
     * ----------------------------------------------------------------- */

    'storage' => [
        // Dossier physique qui contient les médias. Doit exister et être
        // accessible en écriture par PHP.
        'root' => dirname(__DIR__, 2) . '/public',

        // URL publique correspondant exactement à ce dossier.
        'url' => '/public',
    ],

    /* -----------------------------------------------------------------
     * Contrôle d'accès — obligatoire
     * -----------------------------------------------------------------
     *
     * Goldofiles ne présume d'aucun mécanisme d'authentification : c'est au projet
     * de dire qui a le droit d'ouvrir la médiathèque. La fonction doit renvoyer
     * true pour un utilisateur autorisé, false sinon.
     *
     * Exemple pour un back-office dont inc/config.php peuple $_SESSION['user'] :
     */

    'auth' => static function (): bool {
        require_once dirname(__DIR__, 2) . '/inc/config.php';

        return !empty($_SESSION['user']);
    },

    /* -----------------------------------------------------------------
     * Droits accordés dans l'interface
     * ----------------------------------------------------------------- */

    'permissions' => [
        'files' => [
            'upload' => true,
            'delete' => true,
            'rename' => true,
            'move' => true,
            'copy' => true,
        ],
        'dirs' => [
            'create' => true,
            'delete' => true,
            'rename' => true,
        ],
    ],

    /* -----------------------------------------------------------------
     * Types d'ouverture
     * -----------------------------------------------------------------
     *
     * Le nom de la clé correspond au paramètre « type » des URL CKEditor.
     *
     * « extensions » est une LISTE BLANCHE : une extension absente d'ici est
     * refusée. Une liste déclarée ici remplace entièrement celle par défaut.
     *
     * « root » confine le type à son dossier. La racine de stockage ne contient
     * que « images/ » et « documents/ », et on ne voit jamais au-dessus :
     * ouvrir la médiathèque depuis le bouton « image » de CKEditor montre le
     * contenu de « images/ », jamais celui de « documents/ ». Sans confinement,
     * on descendrait dans un dossier où l'on voit des fichiers qu'on n'a pas le
     * droit d'y déposer, et le refus n'arriverait qu'après coup.
     *
     * Le dossier est créé au premier affichage s'il manque.
     *
     * Pour qu'un type voie toute la médiathèque, le déclarer sous sa forme
     * courte — une simple chaîne d'extensions, sans racine :
     *
     *     'tout' => 'jpg png pdf zip',
     */

    'types' => [
        'images' => [
            'extensions' => 'jpg jpeg png gif webp avif svg',
            'root' => 'images',
        ],
        'files' => [
            'extensions' => 'pdf doc docx xls xlsx ppt pptx odt ods odp '
                . 'txt csv rtf zip mp3 m4a ogg mp4 webm',
            'root' => 'documents',
        ],
    ],

    /* -----------------------------------------------------------------
     * Dépôt de fichiers
     * ----------------------------------------------------------------- */

    'upload' => [
        'max_size' => 10 * 1024 * 1024,
        'max_image_width' => 6000,
        'max_image_height' => 6000,

        // false : un doublon devient « photo-1.jpg » au lieu d'écraser
        // « photo.jpg », qui peut déjà être référencé dans des contenus publiés.
        'overwrite' => false,
    ],

    /* -----------------------------------------------------------------
     * Vignettes
     * ----------------------------------------------------------------- */

    'thumbnails' => [
        'enabled' => true,
        'width' => 160,
        'height' => 160,
    ],

    /* -----------------------------------------------------------------
     * SVG
     * -----------------------------------------------------------------
     *
     * Un SVG est un document exécutable : ouvert directement dans un navigateur,
     * il exécute le JavaScript qu'il contient, sur le domaine du site.
     *
     *   'sanitize' — accepté, nettoyé au dépôt (recommandé)
     *   'deny'     — refusé
     *   'allow'    — accepté tel quel, à n'utiliser qu'avec une raison explicite
     */

    'svg' => 'sanitize',

    /* -----------------------------------------------------------------
     * Interface
     * ----------------------------------------------------------------- */

    // Le titre est affiché dans l'onglet, en tête du fil d'Ariane et à la
    // racine de l'arborescence.
    //
    // L'apparence n'est pas configurable : la charte graphique et la police
    // Figtree sont définies dans _dev/less/. La modifier passe par le
    // LESS et une recompilation, pas par ce fichier.
    'ui' => [
        'lang' => 'fr',
        'title' => 'Médiathèque',
    ],

    /* -----------------------------------------------------------------
     * Mise à jour
     * -----------------------------------------------------------------
     *
     * Le numéro de version en pied de médiathèque vérifie la dernière release
     * GitHub et propose de l'installer. Le serveur web doit pouvoir écrire dans
     * le dossier du composant ; config.php n'est jamais touché.
     *
     * Tant que le dépôt est privé, il faut un jeton GitHub à grain fin, limité
     * à ce dépôt et en lecture seule sur « Contents ».
     */

    'update' => [
        'enabled' => true,
        'token' => null,
    ],

    /* -----------------------------------------------------------------
     * Journalisation
     * -----------------------------------------------------------------
     *
     * Reçoit les refus de sécurité et les erreurs de stockage. Ne jamais y
     * consigner de nom de fichier déposé ni de jeton : le contexte est prévu
     * pour des données techniques.
     */

    'log' => static function (string $level, string $message, array $context): void {
        error_log(sprintf('[goldofiles] %s %s %s', $level, $message, json_encode($context)));
    },

];
