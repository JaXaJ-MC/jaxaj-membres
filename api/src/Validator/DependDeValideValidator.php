<?php

namespace App\Validator;

use App\Entity\Personne;
use App\Service\Arbre;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

final class DependDeValideValidator extends ConstraintValidator
{
    public function __construct(private Arbre $arbre) {}

    public function validate(mixed $fiche, Constraint $contrainte): void
    {
        if (!$fiche instanceof Personne || 'structure' !== $fiche->getType() || null === $fiche->getDependDe()) {
            return;  // seules les structures dépendent d'une autre ; pour les autres, le champ est vidé à l'enregistrement
        }
        $cible = (string) $fiche->getDependDe();
        $soi = (string) $fiche->getId();
        if ($cible === $soi) {
            $this->violation('Une structure ne dépend pas d\'elle-même.');
        } elseif (null === ($nom = $this->arbre->nom($cible))) {
            $this->violation('« Dépend de » doit être un club, une association ou une organisation JaXaJ.');
        } elseif ($this->arbre->boucle($soi, $cible)) {
            $this->violation(sprintf('Cela ferait une boucle : « %s » dépend déjà, directement ou non, de cette fiche.', $nom));
        }
    }

    private function violation(string $message): void
    {
        $this->context->buildViolation($message)->atPath('dependDe')->addViolation();
    }
}
