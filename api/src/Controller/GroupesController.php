<?php

namespace App\Controller;

use App\Security\DroitsMembres;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Groupes (alliances, réseaux) de clubs, d'associations et de chapitres, avec leurs membres et les
 * dates d'appartenance (début ou fin vides = inconnu ; fin incluse). Un groupe sert de filtre, par
 * exemple pour le calendrier des clubs Jokers ; ce n'est pas une organisation. Lecture pour tout
 * compte qui a un droit sur les membres, écriture réservée à l'administration.
 *
 *   GET    /api/groupes                         les groupes, chacun avec ses membres
 *   POST   /api/groupes                         { nom, commentaire }
 *   PATCH  /api/groupes/{id}                    { nom, commentaire }
 *   DELETE /api/groupes/{id}
 *   POST   /api/groupes/{id}/membres            { entites: [uuid], debut, fin }
 *   PATCH  /api/appartenances/{id}              { debut, fin }
 *   DELETE /api/appartenances/{id}
 */
final class GroupesController extends AbstractController
{
    public function __construct(private Connection $base) {}

    #[Route('/api/groupes', methods: ['GET'])]
    public function liste(): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::LIRE);
        $membres = $this->base->fetchAllAssociative(
            "select a.id, a.groupe_id, a.entite_id as entite,
                    coalesce(o.nom, concat_ws(' ', p.prenom, p.nom)) as nom,
                    case when o.id is not null then 'organisation' else 'fiche' end as origine,
                    lower(a.periode) as debut, upper(a.periode) - 1 as fin
             from annuaire.appartenance a
             left join annuaire.organisation o on o.id = a.entite_id
             left join annuaire.personne p on p.id = a.entite_id
             order by 4");
        $parGroupe = [];
        foreach ($membres as $m) {
            $parGroupe[$m['groupe_id']][] = array_diff_key($m, ['groupe_id' => 1]);
        }

        return $this->json(array_map(fn ($g) => $g + ['membres' => $parGroupe[$g['id']] ?? []],
            $this->base->fetchAllAssociative('select id, nom, commentaire from annuaire.groupe order by nom')));
    }

    #[Route('/api/groupes', methods: ['POST'])]
    public function creer(Request $requete): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ADMIN);
        [$nom, $commentaire] = $this->texte($requete);
        if ('' === $nom) {
            return $this->json(['detail' => 'nom : le nom du groupe est obligatoire.'], 400);
        }
        $id = (string) Uuid::v7();
        $this->base->transactional(fn () => $this->base->insert('annuaire.groupe', ['id' => $id, 'nom' => $nom, 'commentaire' => $commentaire]));

        return $this->json(['id' => $id], 201);
    }

    #[Route('/api/groupes/{id}', methods: ['PATCH'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function modifier(string $id, Request $requete): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ADMIN);
        [$nom, $commentaire] = $this->texte($requete);
        if ('' === $nom) {
            return $this->json(['detail' => 'nom : le nom du groupe est obligatoire.'], 400);
        }

        return $this->base->transactional(fn () => $this->base->update('annuaire.groupe', ['nom' => $nom, 'commentaire' => $commentaire], ['id' => $id]))
            ? $this->json(['id' => $id]) : $this->json(['detail' => 'Groupe inconnu.'], 404);
    }

    #[Route('/api/groupes/{id}', methods: ['DELETE'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function supprimer(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ADMIN);

        return $this->base->delete('annuaire.groupe', ['id' => $id])
            ? $this->json(null, 204) : $this->json(['detail' => 'Groupe inconnu.'], 404);
    }

    #[Route('/api/groupes/{id}/membres', methods: ['POST'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function ajouter(string $id, Request $requete): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ADMIN);
        $d = json_decode($requete->getContent(), true) ?: [];
        $entites = $d['entites'] ?? [];
        if (!$this->base->fetchOne('select 1 from annuaire.groupe where id = :i', ['i' => $id])) {
            return $this->json(['detail' => 'Groupe inconnu.'], 404);
        }
        if (!is_array($entites) || !$entites || array_filter($entites, fn ($e) => !is_string($e) || !Uuid::isValid($e))) {
            return $this->json(['detail' => 'entites : au moins un identifiant de club, d\'association ou de chapitre.'], 400);
        }
        $periode = $this->periode($d['debut'] ?? null, $d['fin'] ?? null);
        if (null === $periode) {
            return $this->json(['detail' => 'Dates attendues au format AAAA-MM-JJ, la fin après le début.'], 400);
        }
        $this->base->transactional(function () use ($id, $entites, $periode) {
            foreach (array_unique($entites) as $entite) {
                $nom = $this->nomStructure($entite);
                if (null === $nom) {
                    throw new \DomainException('Seuls un club, une association ou un chapitre JaXaJ peuvent appartenir à un groupe.');
                }
                $this->ecrire(fn () => $this->base->executeStatement(
                    'insert into annuaire.appartenance (id, groupe_id, entite_id, periode) values (:id, :g, :e, cast(:p as daterange))',
                    ['id' => (string) Uuid::v7(), 'g' => $id, 'e' => $entite, 'p' => $periode]), $nom);
            }
        });

        return $this->json(['ajoutes' => count(array_unique($entites))], 201);
    }

    #[Route('/api/appartenances/{id}', methods: ['PATCH'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function dates(string $id, Request $requete): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ADMIN);
        $d = json_decode($requete->getContent(), true) ?: [];
        $periode = $this->periode($d['debut'] ?? null, $d['fin'] ?? null);
        if (null === $periode) {
            return $this->json(['detail' => 'Dates attendues au format AAAA-MM-JJ, la fin après le début.'], 400);
        }
        $nom = (string) $this->base->fetchOne("select coalesce(o.nom, p.nom) from annuaire.appartenance a
            left join annuaire.organisation o on o.id = a.entite_id left join annuaire.personne p on p.id = a.entite_id where a.id = :i", ['i' => $id]);
        $n = $this->ecrire(fn () => $this->base->executeStatement('update annuaire.appartenance set periode = cast(:p as daterange) where id = :i',
            ['p' => $periode, 'i' => $id]), $nom);

        return $n ? $this->json(['id' => $id]) : $this->json(['detail' => 'Appartenance inconnue.'], 404);
    }

    #[Route('/api/appartenances/{id}', methods: ['DELETE'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function retirer(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ADMIN);

        return $this->base->delete('annuaire.appartenance', ['id' => $id])
            ? $this->json(null, 204) : $this->json(['detail' => 'Appartenance inconnue.'], 404);
    }

    /** @return array{0: string, 1: ?string} nom et commentaire d'un corps de requête */
    private function texte(Request $requete): array
    {
        $d = json_decode($requete->getContent(), true) ?: [];
        $commentaire = trim((string) ($d['commentaire'] ?? ''));

        return [mb_substr(trim((string) ($d['nom'] ?? '')), 0, 100), '' === $commentaire ? null : $commentaire];
    }

    /** « [début,fin+1) » pour PostgreSQL (fin incluse côté API) ; null si une date est mal formée. */
    private function periode(mixed $debut, mixed $fin): ?string
    {
        $date = fn (mixed $v) => (null === $v || '' === $v) ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $v, 0, 10));
        [$d, $f] = [$date($debut), $date($fin)];
        if ((null !== $debut && '' !== $debut && !$d) || (null !== $fin && '' !== $fin && !$f) || ($d && $f && $f < $d)) {
            return null;
        }

        return '['.($d ? $d->format('Y-m-d') : '').','.($f ? $f->modify('+1 day')->format('Y-m-d') : '').')';
    }

    /** Le nom d'un club, d'une association ou d'un chapitre ; null pour toute autre fiche. */
    private function nomStructure(string $entite): ?string
    {
        $nom = $this->base->fetchOne(
            "select nom from annuaire.organisation where id = :e
             union all select nom from annuaire.personne where id = :e and type = 'structure' limit 1", ['e' => $entite]);

        return false === $nom ? null : $nom;
    }

    private function ecrire(callable $ecriture, string $nom): int
    {
        try {
            return $this->base->transactional($ecriture);
        } catch (DriverException $e) {
            if ('23P01' === $e->getSQLState()) {
                throw new \DomainException(sprintf('« %s » appartient déjà à ce groupe sur ces dates : corrigez ses dates d\'abord.', $nom), 0, $e);
            }
            throw $e;
        }
    }
}
