<?php

namespace App\Assistant\Tool;

use App\Assistant\AgentContext;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Outil exposé à l'assistant IA.
 *
 * Règles (V1) :
 *  - lecture seule : aucun outil n'écrit en base ni n'envoie de message ;
 *  - l'établissement vient TOUJOURS de $ctx->school, jamais de $input ;
 *  - au plus AbstractAgentTool::MAX_ROWS lignes renvoyées, avec l'indicateur « tronque ».
 */
#[AutoconfigureTag('app.agent_tool')]
interface AgentToolInterface
{
    /** Nom technique de l'outil (snake_case, unique). */
    public function name(): string;

    /** Description en français destinée au modèle (unités, formats). */
    public function description(): string;

    /**
     * JSON Schema des paramètres d'entrée.
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array;

    /**
     * Rôles autorisés (l'utilisateur doit en avoir au moins un, hiérarchie incluse).
     *
     * @return list<string>
     */
    public function rolesAutorises(): array;

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     *
     * @throws InvalidToolInputException si l'entrée est invalide (message renvoyé au modèle)
     */
    public function execute(array $input, AgentContext $ctx): array;
}
