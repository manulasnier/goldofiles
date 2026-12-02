<?php

namespace Goldofiles;

use InvalidArgumentException;

/**
 * Configuration du composant.
 *
 * Le fichier de configuration du projet hôte ne renseigne que ce qu'il veut
 * changer : tout le reste vient de defaults(). Deux clés seulement sont
 * réellement obligatoires, `storage.root` et `storage.url`.
 *
 * La lecture se fait par chemin pointé — get('upload.max_size') — pour éviter
 * la cascade de `?? []` sur des tableaux imbriqués côté appelant.
 */
final class Config
{
    /** @var array<string, mixed> Configuration fusionnée. */
    private array $values;

    /**
     * @param array<string, mixed> $values Configuration du projet hôte.
     */
    public function __construct(array $values = [])
    {
        $this->values = self::merge(self::defaults(), $values);
        $this->validate();
    }

    /**
     * Charge la configuration depuis un fichier PHP qui retourne un tableau.
     *
     * @throws InvalidArgumentException Si le fichier est absent ou ne retourne
     *                                  pas un tableau.
     */
    public static function fromFile(string $file): self
    {
        if (!is_file($file)) {
            throw new InvalidArgumentException(
                "Fichier de configuration introuvable : {$file}. "
                . 'Copier config.example.php en config.php et l\'adapter.'
            );
        }

        $values = require $file;

        if (!is_array($values)) {
            throw new InvalidArgumentException("Le fichier {$file} doit retourner un tableau.");
        }

        return new self($values);
    }

    /**
     * Valeur de configuration par chemin pointé.
     *
     * @param string $key     Chemin, ex. « upload.max_size »
     * @param mixed  $default Valeur retournée si la clé est absente.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $node = $this->values;

        foreach (explode('.', $key) as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return $default;
            }

            $node = $node[$segment];
        }

        return $node;
    }

    /**
     * Valeur booléenne, pour les drapeaux de permission.
     */
    public function bool(string $key, bool $default = false): bool
    {
        return (bool) $this->get($key, $default);
    }

    /**
     * Valeur entière, pour les tailles et dimensions.
     */
    public function int(string $key, int $default = 0): int
    {
        return (int) $this->get($key, $default);
    }

    /**
     * Extensions autorisées pour un type d'ouverture donné.
     *
     * Les types sont déclarés sous forme de chaîne — « jpg jpeg png » — parce
     * que c'est ce qui se relit le plus vite dans un fichier de conf. La
     * conversion en liste est faite ici, une fois.
     *
     * @return list<string> Extensions en minuscules, sans point.
     */
    public function extensions(string $type): array
    {
        $declared = trim($this->typeSetting($type, 'extensions'));

        if ($declared === '') {
            return [];
        }

        return array_values(array_unique(
            array_map(strtolower(...), preg_split('/\s+/', $declared) ?: [])
        ));
    }

    /**
     * Dossier auquel un type d'ouverture est confiné.
     *
     * Ouvrir la médiathèque depuis le bouton « image » de CKEditor et pouvoir
     * descendre dans le dossier des documents n'a pas de sens : on y voit des
     * fichiers qu'on n'a pas le droit d'y déposer, et le refus arrive après
     * coup. Confiner chaque type à son dossier supprime la situation au lieu
     * de l'expliquer.
     *
     * @return string Chemin logique normalisé, ou chaîne vide si le type n'est
     *                pas confiné et voit toute la médiathèque.
     */
    public function typeRoot(string $type): string
    {
        return trim(str_replace('\\', '/', $this->typeSetting($type, 'root')), '/');
    }

    /**
     * Lit un réglage d'un type d'ouverture, quelle que soit sa forme.
     *
     * Un type se déclare de deux façons : une chaîne d'extensions quand il n'y
     * a rien d'autre à dire, ou un tableau quand il faut préciser une racine.
     * La forme courte reste la plus fréquente, autant ne pas obliger à écrire
     * un tableau pour un seul réglage.
     */
    private function typeSetting(string $type, string $key): string
    {
        $declared = $this->get("types.{$type}");

        if (is_string($declared)) {
            return $key === 'extensions' ? $declared : '';
        }

        if (is_array($declared) && isset($declared[$key]) && is_string($declared[$key])) {
            return $declared[$key];
        }

        return '';
    }

    /**
     * Le type d'ouverture demandé est-il déclaré dans la configuration ?
     *
     * Sert de liste blanche sur le paramètre `type` de la requête : un type
     * inconnu ne doit pas retomber silencieusement sur un type permissif.
     */
    public function hasType(string $type): bool
    {
        $declared = $this->get("types.{$type}");

        return is_string($declared) || (is_array($declared) && isset($declared['extensions']));
    }

    /**
     * Extensions refusées quelle que soit la liste blanche.
     *
     * Défense secondaire : la liste blanche `types` est déjà censée suffire.
     * Cette liste existe pour qu'une erreur de configuration côté projet — un
     * « php » ajouté par mégarde dans `types.files` — ne se traduise pas
     * directement par une exécution de code.
     *
     * @return list<string>
     */
    public function deniedExtensions(): array
    {
        $declared = $this->get('upload.denied_extensions', '');

        if (!is_string($declared)) {
            return [];
        }

        return array_map(strtolower(...), preg_split('/\s+/', trim($declared)) ?: []);
    }

    /**
     * Configuration par défaut, appliquée sous la configuration du projet.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'storage' => [
                'driver' => 'local',
                'root' => null,
                'url' => null,
                'dir_permissions' => 0755,
                'file_permissions' => 0644,
            ],

            // Contrôle d'accès : fonction retournant true si l'utilisateur
            // courant a le droit d'utiliser le gestionnaire. Le défaut refuse
            // tout — un composant de gestion de fichiers qui s'ouvre parce que
            // la configuration est incomplète serait le pire des défauts.
            'auth' => null,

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

            // Types d'ouverture. Les noms correspondent au paramètre `type` des
            // URL CKEditor (config.filebrowserBrowseUrl…).
            //
            // `root` confine le type à son dossier. La racine de stockage ne
            // contient que ces deux dossiers, et on ne voit jamais au-dessus :
            // ouvrir la médiathèque en mode image montre le contenu de
            // `images/`, jamais celui de `documents/`. Déclarer un type sous sa
            // forme courte — une simple chaîne — le laisse voir toute la
            // médiathèque.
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

            'upload' => [
                'max_size' => 10 * 1024 * 1024,
                'max_image_width' => 6000,
                'max_image_height' => 6000,

                // false : « photo.jpg » déposé deux fois donne « photo-1.jpg ».
                // Écraser silencieusement un média déjà référencé dans des
                // contenus publiés est rarement ce qu'on veut.
                'overwrite' => false,

                'denied_extensions' => 'php php3 php4 php5 php6 php7 php8 phps phtml phtm pht phar '
                    . 'inc hphp shtml shtm cgi pl py pyc pyo rb lua asp aspx ashx asmx jsp jspx jsw '
                    . 'exe com bat cmd msi msp scr dll so dylib sh bash zsh csh ksh run bin '
                    . 'htaccess htpasswd user ini config',
            ],

            'thumbnails' => [
                'enabled' => true,
                'width' => 160,
                'height' => 160,
                'quality' => 80,
                // Dossier de cache, créé à la racine du stockage. Le point de
                // tête le masque des listings, y compris des siens.
                'dir' => '.goldofiles-cache',
            ],

            // Politique SVG : 'sanitize' nettoie le fichier au dépôt (scripts,
            // gestionnaires d'événements, références externes), 'deny' refuse
            // l'extension, 'allow' l'accepte tel quel — à ne choisir qu'avec
            // une raison explicite, un SVG est un document exécutable.
            'svg' => 'sanitize',

            'ui' => [
                'lang' => 'fr',
                'title' => 'Médiathèque',
            ],

            // Mise à jour depuis les releases GitHub, par le bouton de version
            // en pied de médiathèque. Le jeton n'est nécessaire que si le dépôt
            // est privé : un jeton à grain fin, en lecture seule sur ce seul
            // dépôt, suffit.
            'update' => [
                'enabled' => true,
                'repository' => 'manulasnier/goldofiles',
                'token' => null,
            ],

            // Journalisation : fonction (string $level, string $message,
            // array $context). Par défaut, error_log() pour les seules erreurs.
            'log' => null,
        ];
    }

    /**
     * Vérifie que la configuration fusionnée est exploitable.
     *
     * L'échec est volontairement bruyant et immédiat : mieux vaut une erreur
     * explicite à l'installation qu'un composant qui démarre à moitié
     * configuré.
     *
     * @throws InvalidArgumentException
     */
    private function validate(): void
    {
        foreach (['storage.root', 'storage.url'] as $required) {
            if (!is_string($this->get($required)) || $this->get($required) === '') {
                throw new InvalidArgumentException("Configuration : « {$required} » est obligatoire.");
            }
        }

        if (!is_callable($this->get('auth'))) {
            throw new InvalidArgumentException(
                'Configuration : « auth » doit être une fonction retournant un booléen. '
                . 'Goldofiles ne présume d\'aucun mécanisme d\'authentification et refuse '
                . 'de démarrer sans contrôle d\'accès.'
            );
        }

        if (!in_array($this->get('svg'), ['sanitize', 'deny', 'allow'], true)) {
            throw new InvalidArgumentException("Configuration : « svg » attend 'sanitize', 'deny' ou 'allow'.");
        }

        if (preg_match('#^[\w.-]+/[\w.-]+$#', (string) $this->get('update.repository')) !== 1) {
            throw new InvalidArgumentException('Configuration : « update.repository » attend la forme « compte/depot ».');
        }

        if ($this->int('upload.max_size') <= 0) {
            throw new InvalidArgumentException('Configuration : « upload.max_size » doit être positif.');
        }
    }

    /**
     * Fusion récursive : les tableaux associatifs sont fusionnés clé à clé,
     * les autres valeurs sont remplacées.
     *
     * Une liste déclarée par le projet remplace donc entièrement celle par
     * défaut, au lieu de s'y ajouter — c'est le comportement attendu pour une
     * liste d'extensions autorisées, où un ajout accidentel serait une faille.
     *
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function merge(array $defaults, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            if (is_array($value) && isset($defaults[$key]) && is_array($defaults[$key]) && self::isAssoc($value)) {
                $defaults[$key] = self::merge($defaults[$key], $value);

                continue;
            }

            $defaults[$key] = $value;
        }

        return $defaults;
    }

    /**
     * Le tableau est-il associatif (par opposition à une liste) ?
     *
     * @param array<mixed> $value
     */
    private static function isAssoc(array $value): bool
    {
        return $value !== [] && !array_is_list($value);
    }
}
