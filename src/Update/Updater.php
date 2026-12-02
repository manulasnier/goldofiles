<?php

namespace Goldofiles\Update;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Mise à jour du composant depuis ses releases GitHub.
 *
 * Reproduit la procédure manuelle du README : remplacer le dossier par le
 * contenu de l'archive de distribution, en ne gardant que `config.php`. Les
 * fichiers d'une version antérieure qui n'existent plus sont retirés, pour la
 * même raison que le `rm -rf` de la procédure manuelle.
 *
 * Ce code écrit du PHP exécutable dans le dossier du site. D'où des contrôles
 * qui peuvent paraître nombreux, et dont aucun n'est décoratif :
 *
 * - l'archive est l'asset `goldofiles-<version>.zip` de la release, jamais
 *   l'archive des sources du tag, qui contient les tests et les outils ;
 * - son empreinte SHA-256 doit correspondre à celle que GitHub publie ;
 * - chaque entrée doit rester sous `goldofiles/`, sans `..` ni chemin absolu ;
 * - la version lue dans l'archive doit être celle annoncée par la release ;
 * - tout ce qui sera écrit ou supprimé est vérifié avant la première écriture,
 *   pour ne pas laisser un composant à moitié remplacé faute de droits ;
 * - une copie de travail (présence de `.git` ou `_dev`) n'est jamais touchée.
 */
final class Updater
{
    /** Préfixe des entrées de l'archive produite par _tools/build-paquet.php. */
    private const PREFIXE = 'goldofiles/';

    /** Fichiers du projet hôte, jamais remplacés ni supprimés. */
    private const CONSERVES = ['config.php'];

    private const ECHEC_ECRITURE = 'La mise à jour s\'est interrompue en cours d\'écriture. '
        . 'Remplacez le dossier à la main avec l\'archive de la release.';

    public function __construct(
        private readonly string $dossier,
        private readonly string $versionCourante,
        private readonly GitHubClient $github,
    ) {
    }

    /**
     * Le dossier est-il une installation, et non une copie de travail ?
     */
    public function estInstallation(): bool
    {
        return !file_exists($this->dossier . '/.git') && !is_dir($this->dossier . '/_dev');
    }

    /**
     * Compare la version installée à la dernière release.
     *
     * @return array{courante: string, derniere: string, disponible: bool}
     * @throws UpdateException
     */
    public function verifier(): array
    {
        $derniere = self::version((string) $this->github->latestRelease()['tag_name']);

        return [
            'courante' => $this->versionCourante,
            'derniere' => $derniere,
            'disponible' => version_compare($derniere, $this->versionCourante, '>'),
        ];
    }

    /**
     * Installe la dernière release.
     *
     * @return array{avant: string, apres: string}
     * @throws UpdateException
     */
    public function installer(): array
    {
        if (!$this->estInstallation()) {
            throw new UpdateException(
                'Ce dossier est une copie de travail : mettez-le à jour avec git.',
                "Mise à jour refusée sur une copie de travail : {$this->dossier}"
            );
        }

        $verrou = fopen(sys_get_temp_dir() . '/goldofiles-maj-' . md5($this->dossier) . '.lock', 'c');

        if ($verrou === false || !flock($verrou, LOCK_EX | LOCK_NB)) {
            throw new UpdateException('Une mise à jour est déjà en cours.');
        }

        $temporaire = sys_get_temp_dir() . '/goldofiles-maj-' . bin2hex(random_bytes(6));

        try {
            $release = $this->github->latestRelease();
            $version = self::version((string) $release['tag_name']);

            if (!version_compare($version, $this->versionCourante, '>')) {
                throw new UpdateException("Goldofiles est déjà à jour ({$this->versionCourante}).");
            }

            $asset = $this->asset($release, $version);
            $contenu = $this->github->downloadAsset((int) $asset['id']);
            $this->verifierEmpreinte($contenu, (string) ($asset['digest'] ?? ''));

            mkdir($temporaire, 0700);
            file_put_contents($temporaire . '/paquet.zip', $contenu);
            $fichiers = $this->extraire($temporaire . '/paquet.zip', $temporaire . '/x', $version);

            $this->appliquer($temporaire . '/x/' . rtrim(self::PREFIXE, '/'), $fichiers);
        } finally {
            self::supprimer($temporaire);
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }

        return ['avant' => $this->versionCourante, 'apres' => $version];
    }

    /**
     * Numéro de version d'un tag, « v2.1.0 » comme « 2.1.0 ».
     *
     * @throws UpdateException
     */
    public static function version(string $tag): string
    {
        $version = ltrim($tag, 'vV');

        if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
            throw new UpdateException('La dernière release n\'a pas un numéro de version reconnu.', "Tag « {$tag} ».");
        }

        return $version;
    }

    /**
     * @param array<string, mixed> $release
     * @return array<string, mixed>
     * @throws UpdateException
     */
    private function asset(array $release, string $version): array
    {
        $nom = 'goldofiles-' . $version . '.zip';

        foreach ((array) ($release['assets'] ?? []) as $asset) {
            if (is_array($asset) && ($asset['name'] ?? null) === $nom) {
                return $asset;
            }
        }

        throw new UpdateException(
            "La release {$version} ne contient pas l'archive {$nom}.",
            "Asset {$nom} absent de la release {$version}."
        );
    }

    /**
     * @throws UpdateException
     */
    private function verifierEmpreinte(string $contenu, string $digest): void
    {
        if (!str_starts_with($digest, 'sha256:')) {
            throw new UpdateException(
                'GitHub ne publie pas l\'empreinte de l\'archive : mise à jour annulée.',
                "Empreinte absente ou inconnue : « {$digest} »."
            );
        }

        if (!hash_equals(substr($digest, 7), hash('sha256', $contenu))) {
            throw new UpdateException(
                'L\'archive téléchargée ne correspond pas à son empreinte : mise à jour annulée.',
                'Empreinte SHA-256 différente de celle publiée par GitHub.'
            );
        }
    }

    /**
     * Valide puis extrait l'archive.
     *
     * @return list<string> Chemins relatifs des fichiers du paquet.
     * @throws UpdateException
     */
    private function extraire(string $zip, string $cible, string $version): array
    {
        $archive = new ZipArchive();

        if ($archive->open($zip) !== true) {
            throw new UpdateException('L\'archive téléchargée est illisible.', "ZipArchive::open a échoué : {$zip}");
        }

        $fichiers = [];

        for ($i = 0; $i < $archive->numFiles; $i++) {
            $nom = (string) $archive->getNameIndex($i);

            if (
                !str_starts_with($nom, self::PREFIXE)
                || str_contains($nom, '\\')
                || str_contains($nom, "\0")
                || in_array('..', explode('/', $nom), true)
            ) {
                $archive->close();

                throw new UpdateException('L\'archive téléchargée est invalide.', "Entrée refusée : « {$nom} ».");
            }

            $relatif = substr($nom, strlen(self::PREFIXE));

            if ($relatif === '' || str_ends_with($relatif, '/')) {
                continue;
            }

            if (in_array($relatif, self::CONSERVES, true)) {
                $archive->close();

                throw new UpdateException('L\'archive téléchargée est invalide.', "L'archive contient « {$relatif} ».");
            }

            $fichiers[] = $relatif;
        }

        $versionArchive = preg_match(
            "/NUMBER\s*=\s*'([^']+)'/",
            (string) $archive->getFromName(self::PREFIXE . 'src/Version.php'),
            $trouve
        ) === 1 ? $trouve[1] : '';

        if ($versionArchive !== $version) {
            $archive->close();

            throw new UpdateException(
                'L\'archive téléchargée ne correspond pas à la version annoncée.',
                "Version de l'archive « {$versionArchive} », release « {$version} »."
            );
        }

        if (!$archive->extractTo($cible)) {
            $archive->close();

            throw new UpdateException('L\'archive n\'a pas pu être décompressée.', "extractTo a échoué : {$cible}");
        }

        $archive->close();

        return $fichiers;
    }

    /**
     * Remplace le composant par le contenu extrait.
     *
     * @param list<string> $fichiers
     * @throws UpdateException
     */
    private function appliquer(string $source, array $fichiers): void
    {
        $obsoletes = array_values(array_diff($this->fichiersInstalles(), $fichiers, self::CONSERVES));

        $this->verifierDroits($fichiers, $obsoletes);

        // Chaque fichier est écrit à côté puis renommé : rename() remplace la
        // cible d'un coup, une requête concurrente ne lit jamais un fichier
        // à moitié écrit.
        foreach ($fichiers as $relatif) {
            $cible = $this->dossier . '/' . $relatif;
            $dossier = dirname($cible);

            if (!is_dir($dossier) && !mkdir($dossier, 0755, true)) {
                throw new UpdateException(self::ECHEC_ECRITURE, "mkdir impossible : {$dossier}");
            }

            $provisoire = $cible . '.goldofiles-maj';

            if (!copy($source . '/' . $relatif, $provisoire) || !rename($provisoire, $cible)) {
                @unlink($provisoire);

                throw new UpdateException(self::ECHEC_ECRITURE, "Écriture impossible : {$cible}");
            }

            @chmod($cible, 0644);

            if (str_ends_with($relatif, '.php') && function_exists('opcache_invalidate')) {
                opcache_invalidate($cible, true);
            }
        }

        foreach ($obsoletes as $relatif) {
            @unlink($this->dossier . '/' . $relatif);
        }

        $this->retirerDossiersVides($this->dossier);
    }

    /**
     * Vérifie qu'on peut écrire tout ce qui doit l'être, avant d'écrire quoi que ce soit.
     *
     * @param list<string> $fichiers
     * @param list<string> $obsoletes
     * @throws UpdateException
     */
    private function verifierDroits(array $fichiers, array $obsoletes): void
    {
        $refus = [];

        foreach (array_merge($fichiers, $obsoletes) as $relatif) {
            $cible = $this->dossier . '/' . $relatif;

            if (file_exists($cible) && !is_writable($cible)) {
                $refus[] = $relatif;
            }

            // Créer, renommer ou supprimer un fichier demande le droit d'écrire
            // dans son dossier, pas dans le fichier lui-même.
            $dossier = dirname($cible);

            while (!is_dir($dossier)) {
                $dossier = dirname($dossier);
            }

            if (!is_writable($dossier)) {
                $refus[] = substr($dossier, strlen($this->dossier) + 1) . '/';
            }
        }

        if ($refus !== []) {
            $refus = array_values(array_unique($refus));

            throw new UpdateException(
                'Le serveur web ne peut pas écrire dans le dossier de la médiathèque. '
                . 'Mettez-la à jour à la main, ou donnez-lui ce droit.',
                'Droits insuffisants : ' . implode(', ', array_slice($refus, 0, 10))
            );
        }
    }

    /**
     * @return list<string>
     */
    private function fichiersInstalles(): array
    {
        $fichiers = [];
        $iterateur = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dossier, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterateur as $fichier) {
            $fichiers[] = str_replace('\\', '/', substr($fichier->getPathname(), strlen($this->dossier) + 1));
        }

        return $fichiers;
    }

    private function retirerDossiersVides(string $dossier): void
    {
        foreach (scandir($dossier) ?: [] as $entree) {
            $chemin = $dossier . '/' . $entree;

            if ($entree === '.' || $entree === '..' || !is_dir($chemin) || is_link($chemin)) {
                continue;
            }

            $this->retirerDossiersVides($chemin);
            @rmdir($chemin);
        }
    }

    private static function supprimer(string $chemin): void
    {
        if (!file_exists($chemin)) {
            return;
        }

        if (is_file($chemin) || is_link($chemin)) {
            @unlink($chemin);

            return;
        }

        foreach (scandir($chemin) ?: [] as $entree) {
            if ($entree !== '.' && $entree !== '..') {
                self::supprimer($chemin . '/' . $entree);
            }
        }

        @rmdir($chemin);
    }
}
