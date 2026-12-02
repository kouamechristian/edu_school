<?php

namespace App\Assistant;

use App\Entity\User;
use App\Service\SchoolContextService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Construit l'AgentContext de la requête courante : utilisateur connecté,
 * établissement actif (déjà validé contre la liste des établissements autorisés
 * par SchoolContextService) et année scolaire en cours.
 */
final class AgentContextFactory
{
    public function __construct(
        private readonly Security $security,
        private readonly SchoolContextService $schoolContext,
        private readonly RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    public function create(): AgentContext
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedException('Utilisateur non authentifié.');
        }

        $school = $this->schoolContext->getCurrentSchool();
        if ($school === null || !$this->schoolContext->isSchoolAllowed($school)) {
            throw new AccessDeniedException('Aucun établissement actif.');
        }

        return new AgentContext(
            user: $user,
            school: $school,
            schoolYear: $this->schoolContext->getCurrentSchoolYear(),
            roles: array_values($this->roleHierarchy->getReachableRoleNames($user->getRoles())),
            today: new \DateTimeImmutable('today'),
        );
    }
}
