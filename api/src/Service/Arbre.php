<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * L'arbre « dépend de » : une fiche structure (depend_de) ou une organisation (parent_id) dépend d'une
 * autre entité de l'une ou l'autre sorte. Les contrôles communs aux deux.
 */
final class Arbre
{
    public function __construct(private Connection $base) {}

    /** Le nom d'une organisation ou d'une fiche structure ; null pour toute autre entité. */
    public function nom(string $id): ?string
    {
        $nom = $this->base->fetchOne(
            "select nom from annuaire.organisation where id = :c
             union all select nom from annuaire.personne where id = :c and type = 'structure' limit 1", ['c' => $id]);

        return false === $nom ? null : $nom;
    }

    /** Faire dépendre $soi de $cible ferait-il une boucle ? C'est le cas si $cible descend de $soi. */
    public function boucle(string $soi, string $cible): bool
    {
        return (bool) $this->base->fetchOne(
            'with recursive ascendants(id) as (
               select cast(:c as uuid)
               union
               select x.p from ascendants a, lateral (select annuaire.parent_de(a.id) as p) x where x.p is not null
             ) select 1 from ascendants where id = cast(:soi as uuid)', ['c' => $cible, 'soi' => $soi]);
    }
}
