<?php

namespace App\Validator;

use App\Entity\Personne;
use Doctrine\DBAL\Connection;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

final class DependDeValideValidator extends ConstraintValidator
{
    public function __construct(private Connection $base) {}

    public function validate(mixed $fiche, Constraint $contrainte): void
    {
        if (!$fiche instanceof Personne || 'structure' !== $fiche->getType() || null === $fiche->getDependDe()) {
            return;  // seules les structures dépendent d'une autre ; pour les autres, le champ est vidé à l'enregistrement
        }
        $cible = (string) $fiche->getDependDe();
        $soi = (string) $fiche->getId();
        if ($cible === $soi) {
            $this->violation('Une structure ne dépend pas d\'elle-même.');

            return;
        }
        $nom = $this->base->fetchOne(
            "select nom from annuaire.organisation where id = :c
             union all select nom from annuaire.personne where id = :c and type = 'structure' limit 1", ['c' => $cible]);
        if (false === $nom) {
            $this->violation('« Dépend de » doit être un club, une association ou un chapitre JaXaJ.');

            return;
        }
        $boucle = $this->base->fetchOne(
            'with recursive ascendants(id) as (
               select cast(:c as uuid)
               union
               select p.depend_de from annuaire.personne p join ascendants a on p.id = a.id where p.depend_de is not null
             ) select 1 from ascendants where id = cast(:soi as uuid)', ['c' => $cible, 'soi' => $soi]);
        if ($boucle) {
            $this->violation(sprintf('Cela ferait une boucle : « %s » dépend déjà, directement ou non, de cette fiche.', $nom));
        }
    }

    private function violation(string $message): void
    {
        $this->context->buildViolation($message)->atPath('dependDe')->addViolation();
    }
}
