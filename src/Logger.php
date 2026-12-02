<?php

namespace Goldofiles;

/**
 * Journalisation.
 *
 * Délègue à la fonction fournie par la clé de configuration `log`, ou retombe
 * sur `error_log()`. Le projet hôte peut ainsi router les événements vers son
 * propre système sans que le composant ait à le connaître.
 *
 * Ce qui ne doit **jamais** arriver ici : noms de fichiers déposés, contenus,
 * jetons de session, identifiants. Le contexte est prévu pour des données
 * techniques — codes d'erreur, chemins internes, durées.
 */
final class Logger
{
    /** @var callable|null */
    private $handler;

    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler;
    }

    public static function fromConfig(Config $config): self
    {
        $handler = $config->get('log');

        return new self(is_callable($handler) ? $handler : null);
    }

    /**
     * Refus de sécurité — tentative caractérisée, à conserver.
     *
     * @param array<string, mixed> $context
     */
    public function security(string $message, array $context = []): void
    {
        $this->write('security', $message, $context);
    }

    /**
     * Erreur technique.
     *
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $level, string $message, array $context): void
    {
        if ($this->handler !== null) {
            ($this->handler)($level, $message, $context);

            return;
        }

        error_log(sprintf(
            '[goldofiles] %s %s %s',
            $level,
            $message,
            $context === [] ? '' : (string) json_encode($context, JSON_UNESCAPED_UNICODE)
        ));
    }
}
