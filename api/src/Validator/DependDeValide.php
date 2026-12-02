<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * « Dépend de » d'une fiche structure : un club, une association ou une organisation de l'annuaire,
 * pas la fiche elle-même, et sans boucle (une structure ne dépend pas, même de loin, d'une de ses
 * descendantes). PostgreSQL garde la dernière règle (déclencheur) ; ceci donne un message clair.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class DependDeValide extends Constraint
{
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
