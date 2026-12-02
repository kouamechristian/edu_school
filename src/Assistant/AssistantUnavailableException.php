<?php

namespace App\Assistant;

/**
 * L'API Claude est injoignable, mal configurée ou a renvoyé une erreur.
 * Le message est destiné à l'utilisateur ; le détail technique est journalisé.
 */
final class AssistantUnavailableException extends \RuntimeException
{
}
