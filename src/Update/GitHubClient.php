<?php

namespace Goldofiles\Update;

/**
 * Accès en lecture aux releases d'un dépôt GitHub.
 *
 * Le jeton est facultatif : il n'est utile que tant que le dépôt est privé.
 * Il n'est envoyé qu'à api.github.com. Le téléchargement d'un asset passe par
 * une redirection vers un stockage signé, et y transmettre l'en-tête
 * Authorization ferait échouer la requête, en plus d'exposer le jeton à un
 * second hôte. Les redirections sont donc suivies à la main.
 */
class GitHubClient
{
    private const API = 'https://api.github.com';

    /** Une archive du composant pèse moins de 100 Ko ; au-delà, c'est autre chose. */
    private const MAX_DOWNLOAD = 20 * 1024 * 1024;

    public function __construct(
        private readonly string $repository,
        private readonly ?string $token = null,
    ) {
    }

    /**
     * Dernière release publiée (ni brouillon, ni pré-version).
     *
     * @return array<string, mixed>
     * @throws UpdateException
     */
    public function latestRelease(): array
    {
        $corps = $this->get(self::API . '/repos/' . $this->repository . '/releases/latest', 'application/vnd.github+json');
        $release = json_decode($corps, true);

        if (!is_array($release) || !isset($release['tag_name'])) {
            throw new UpdateException(
                'La réponse de GitHub est illisible.',
                'Release illisible : ' . substr($corps, 0, 200)
            );
        }

        return $release;
    }

    /**
     * Contenu binaire d'un asset de release.
     *
     * @throws UpdateException
     */
    public function downloadAsset(int $id): string
    {
        return $this->get(self::API . '/repos/' . $this->repository . '/releases/assets/' . $id, 'application/octet-stream');
    }

    /**
     * @throws UpdateException
     */
    protected function get(string $url, string $accept): string
    {
        if (!function_exists('curl_init')) {
            throw new UpdateException(
                'La mise à jour demande l\'extension PHP curl.',
                'Extension curl absente.'
            );
        }

        for ($sauts = 0; $sauts < 5; $sauts++) {
            $entetes = [
                'Accept: ' . $accept,
                'User-Agent: Goldofiles',
                'X-GitHub-Api-Version: 2022-11-28',
            ];

            if ($this->token !== null && $this->token !== '' && parse_url($url, PHP_URL_HOST) === 'api.github.com') {
                $entetes[] = 'Authorization: Bearer ' . $this->token;
            }

            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => $entetes,
                CURLOPT_HEADER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_MAXFILESIZE => self::MAX_DOWNLOAD,
            ]);

            $reponse = curl_exec($curl);
            $statut = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $tailleEntetes = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
            $redirection = (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL);
            $erreur = curl_error($curl);

            if ($reponse === false) {
                throw new UpdateException('GitHub ne répond pas. Réessayez plus tard.', "curl {$url} : {$erreur}");
            }

            if ($statut >= 300 && $statut < 400 && $redirection !== '') {
                $url = $redirection;

                continue;
            }

            $corps = substr((string) $reponse, $tailleEntetes);

            if ($statut === 404) {
                throw new UpdateException(
                    'Aucune version publiée n\'a été trouvée sur GitHub. Si le dépôt est privé, '
                    . 'renseignez « update.token » dans config.php.',
                    "GitHub 404 : {$url}"
                );
            }

            if ($statut === 401 || $statut === 403) {
                throw new UpdateException(
                    'GitHub refuse l\'accès. Vérifiez le jeton « update.token » de config.php.',
                    "GitHub {$statut} : {$url} " . substr($corps, 0, 200)
                );
            }

            if ($statut !== 200) {
                throw new UpdateException(
                    'GitHub ne répond pas correctement. Réessayez plus tard.',
                    "GitHub {$statut} : {$url} " . substr($corps, 0, 200)
                );
            }

            return $corps;
        }

        throw new UpdateException('GitHub ne répond pas correctement.', "Trop de redirections : {$url}");
    }
}
