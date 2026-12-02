<?php

namespace App\Assistant;

/**
 * Résultat d'un échange avec l'assistant.
 */
final readonly class AgentResult
{
    /**
     * @param list<string>       $toolsCalled noms des outils appelés, dans l'ordre
     * @param array<string, int> $usage       tokens cumulés sur tous les tours (champ « usage » de l'API)
     */
    public function __construct(
        public string $answer,
        public array $toolsCalled,
        public array $usage,
        public int $turns,
    ) {
    }

    public function inputTokens(): int
    {
        return ($this->usage['input_tokens'] ?? 0)
            + ($this->usage['cache_creation_input_tokens'] ?? 0)
            + ($this->usage['cache_read_input_tokens'] ?? 0);
    }

    public function outputTokens(): int
    {
        return $this->usage['output_tokens'] ?? 0;
    }
}
