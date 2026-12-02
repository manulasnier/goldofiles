<?php

namespace Goldofiles\Http;

/**
 * Message destiné à l'utilisateur, affiché en bandeau par l'interface.
 *
 * Toute réponse de l'API en porte un — succès comme échec. C'est ce qui permet
 * au front de n'avoir qu'un seul chemin d'affichage : il lit `feedback`, le
 * rend en bandeau, et n'a jamais à deviner quoi dire à partir d'un code HTTP.
 *
 * Règle de contenu : le message est **toujours** rédigé pour être lu par la
 * personne qui utilise le back-office. Aucun chemin physique, aucun nom de
 * classe, aucune trace d'exécution. Les détails techniques partent au journal,
 * jamais ici.
 */
final class Feedback
{
    public const SUCCESS = 'success';
    public const INFO = 'info';
    public const WARNING = 'warning';
    public const ERROR = 'error';

    /**
     * @param string $level   Une des constantes de niveau.
     * @param string $message Texte affichable tel quel, en français.
     */
    private function __construct(
        public readonly string $level,
        public readonly string $message,
    ) {
    }

    public static function success(string $message): self
    {
        return new self(self::SUCCESS, $message);
    }

    public static function info(string $message): self
    {
        return new self(self::INFO, $message);
    }

    public static function warning(string $message): self
    {
        return new self(self::WARNING, $message);
    }

    public static function error(string $message): self
    {
        return new self(self::ERROR, $message);
    }

    /**
     * @return array{level: string, message: string}
     */
    public function toArray(): array
    {
        return [
            'level' => $this->level,
            'message' => $this->message,
        ];
    }
}
