<?php

namespace Goldofiles\Http;

/**
 * Protection CSRF par jeton de synchronisation.
 *
 * Le jeton vit en session et doit accompagner **toute** requête mutante. Sans
 * lui, une page tierce visitée par une personne connectée au back-office peut
 * déclencher une suppression de dossier à son insu : le navigateur enverrait
 * ses cookies de session avec la requête.
 *
 * Le jeton est accepté dans un en-tête ou dans le corps. L'en-tête est la voie
 * normale de l'interface ; le corps sert au dépôt de fichiers, où la requête
 * est un `multipart/form-data` construit par le navigateur.
 *
 * KCFinder était explicitement exclu de la protection CSRF. Ici
 * elle est intégrée, et le contrôle est *fail-closed* : une action mutante sans
 * jeton valide est refusée, jamais laissée passer par défaut.
 */
final class Csrf
{
    private const SESSION_KEY = 'goldofiles_csrf';
    private const HEADER = 'x-goldofiles-csrf';
    private const FIELD = '_csrf';

    /**
     * Jeton de la session courante, créé au premier appel.
     */
    public function token(): string
    {
        $this->ensureSession();

        if (!isset($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::SESSION_KEY];
    }

    /**
     * Vérifie le jeton porté par une requête.
     *
     * @throws HttpException Si le jeton est absent ou ne correspond pas.
     */
    public function check(Request $request): void
    {
        $submitted = $request->header(self::HEADER);

        if ($submitted === '') {
            $submitted = $request->string(self::FIELD);
        }

        // hash_equals plutôt que === : la comparaison à temps constant évite de
        // révéler le jeton caractère par caractère par mesure du temps de
        // réponse.
        if ($submitted === '' || !hash_equals($this->token(), $submitted)) {
            throw HttpException::forbidden(
                'Votre session a expiré. Rechargez la page et recommencez.',
                'Jeton CSRF absent ou invalide.'
            );
        }
    }

    /**
     * Démarre une session s'il n'y en a pas déjà une.
     *
     * En usage normal, l'authentification du projet hôte a déjà ouvert la
     * session. Le repli existe pour les projets
     * dont le contrôle d'accès ne repose pas sur une session PHP : la
     * protection CSRF, elle, en a besoin dans tous les cas.
     *
     * L'échec est explicite et non silencieux. Sans session, le jeton serait
     * régénéré à chaque requête et **toute** action mutante serait refusée avec
     * « votre session a expiré » — un composant entièrement inutilisable, et un
     * message qui envoie chercher au mauvais endroit. La cause réelle est
     * presque toujours la même : le projet hôte a émis de la sortie avant
     * d'inclure Goldofiles, souvent une ligne vide après un `?>` en fin de fichier.
     *
     * @throws HttpException
     */
    private function ensureSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (headers_sent($file, $line)) {
            throw HttpException::internal(sprintf(
                'Session impossible : la sortie a déjà commencé (%s:%d). '
                . 'Le projet hôte doit inclure Goldofiles avant tout affichage.',
                $file,
                $line
            ));
        }

        $started = session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);

        if (!$started) {
            throw HttpException::internal('Session impossible : session_start() a échoué.');
        }
    }
}
