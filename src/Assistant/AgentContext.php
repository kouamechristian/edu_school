<?php

namespace App\Assistant;

use App\Entity\School;
use App\Entity\SchoolYear;
use App\Entity\User;

/**
 * Contexte immuable d'un échange avec l'assistant IA.
 *
 * C'est la SEULE source de l'établissement utilisé par les outils : il est résolu
 * côté serveur à partir de l'utilisateur connecté (cf. AgentContextFactory), jamais
 * à partir des paramètres envoyés par le modèle. Aucun outil n'accepte
 * d'identifiant d'établissement en entrée.
 */
final readonly class AgentContext
{
    /**
     * @param list<string> $roles rôles atteignables de l'utilisateur (hiérarchie incluse)
     */
    public function __construct(
        public User $user,
        public School $school,
        public ?SchoolYear $schoolYear,
        public array $roles,
        public \DateTimeImmutable $today,
    ) {
    }

    /**
     * @param list<string> $roles
     */
    public function hasAnyRole(array $roles): bool
    {
        return array_intersect($roles, $this->roles) !== [];
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles, true);
    }
}
