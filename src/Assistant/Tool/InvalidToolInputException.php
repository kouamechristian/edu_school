<?php

namespace App\Assistant\Tool;

/**
 * Entrée d'outil invalide (date mal formée, paramètre manquant…).
 *
 * C'est la seule exception dont le message est renvoyé tel quel au modèle, pour
 * qu'il puisse corriger son appel : le message doit donc être rédigé pour lui,
 * sans aucun détail technique. Toute autre exception est remplacée par une
 * erreur générique.
 */
final class InvalidToolInputException extends \InvalidArgumentException
{
}
