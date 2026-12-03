<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;

/** Personne morale : associations JaXaJ, clubs et associations moto… (lecture seule pour l'instant). */
#[ORM\Entity]
#[ORM\Table(name: 'organisation', schema: 'annuaire')]
#[ApiResource(
    operations: [
        new GetCollection(security: "is_granted('MEMBRES_LIRE')", order: ['nom' => 'ASC']),
        new Get(security: "is_granted('MEMBRES_LIRE')"),
    ],
    normalizationContext: ['groups' => ['organisation:lire']],
)]
class Organisation
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[Groups(['organisation:lire'])]
    private Uuid $id;

    #[ORM\Column]
    #[Groups(['organisation:lire'])]
    private string $nom;

    #[ORM\Column(nullable: true)]
    #[Groups(['organisation:lire'])]
    private ?string $sigle = null;

    #[ORM\Column]
    #[Groups(['organisation:lire'])]
    private string $genre;

    /** L'entité dont elle dépend : la mère d'un chapitre, ou une fiche de club ; vide pour un sommet. */
    #[ORM\Column(name: 'parent_id', type: 'uuid', nullable: true)]
    #[Groups(['organisation:lire'])]
    private ?Uuid $dependDe = null;

    /** Associations JaXaJ : club (mère et chapitres) ou evenementiel (Productions). */
    #[ORM\Column(nullable: true)]
    #[Groups(['organisation:lire'])]
    private ?string $volet = null;

    public function getId(): Uuid { return $this->id; }
    public function getNom(): string { return $this->nom; }
    public function getSigle(): ?string { return $this->sigle; }
    public function getGenre(): string { return $this->genre; }
    public function getDependDe(): ?Uuid { return $this->dependDe; }
    public function getVolet(): ?string { return $this->volet; }
}
