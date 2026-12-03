<?php

namespace App\Controller;

use App\Security\DroitsMembres;
use App\Security\Visibilite;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Lien « membre de » : une personne fait partie d'un groupe (fiche « artiste ») ou d'une structure (club,
 * association). Début, fin et rôle sont facultatifs. On voit les liens d'une personne avec le détail de sa
 * fiche ; sur la fiche du groupe, on ne nomme que les membres qu'on voit soi-même.
 *   GET    /api/personnes/{id}/appartenances   →   { "membreDe": [lien…], "membres": [lien…] }
 *   POST   /api/liens-membre                   { personne, collectif, role, debut, fin }
 *   PATCH  /api/liens-membre/{id}              { role, debut, fin }
 *   DELETE /api/liens-membre/{id}
 */
final class LienMembreController extends AbstractController
{
    public function __construct(private Connection $base, private Visibilite $visibilite) {}

    #[Route('/api/personnes/{id}/appartenances', methods: ['GET'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function lire(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::LIRE);
        if (!Uuid::isValid($id) || !$this->visibilite->voitPersonne($id)) {
            throw $this->createAccessDeniedException();
        }
        $membreDe = $this->visibilite->voitDetail($id) ? array_map(fn ($l) => [
            'id' => $l['id'], 'collectif' => $l['collectif_id'], 'nom' => $l['nom'], 'type' => $l['type'],
            'role' => $l['role'], 'debut' => $l['debut'], 'fin' => $l['fin'],
        ], $this->base->fetchAllAssociative(
            "select l.id, l.collectif_id, p.nom, p.type, l.role, l.debut, l.fin
             from annuaire.lien_membre l join annuaire.personne p on p.id = l.collectif_id
             where l.personne_id = :id order by p.nom", ['id' => $id])) : [];
        $membres = array_map(fn ($l) => [
            'id' => $l['id'], 'personne' => $l['personne_id'], 'nom' => $l['nom'], 'role' => $l['role'], 'debut' => $l['debut'], 'fin' => $l['fin'],
        ], array_values(array_filter($this->base->fetchAllAssociative(
            "select l.id, l.personne_id, concat_ws(' ', p.prenom, p.nom) as nom, l.role, l.debut, l.fin
             from annuaire.lien_membre l join annuaire.personne p on p.id = l.personne_id
             where l.collectif_id = :id order by p.nom, p.prenom", ['id' => $id]),
            fn ($l) => $this->visibilite->voitPersonne($l['personne_id']))));

        return $this->json(['membreDe' => $membreDe, 'membres' => $membres]);
    }

    #[Route('/api/liens-membre', methods: ['POST'])]
    public function creer(Request $requete): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ECRIRE_PERSONNE);
        $d = json_decode($requete->getContent(), true) ?: [];
        [$personne, $collectif] = [$d['personne'] ?? null, $d['collectif'] ?? null];
        if (!is_string($personne) || !is_string($collectif) || !Uuid::isValid($personne) || !Uuid::isValid($collectif)) {
            return $this->json(['detail' => 'Attendu : personne et collectif (identifiants de fiches).'], 400);
        }
        $v = $this->valeurs($d);
        if ($personne === $collectif) {
            return $this->json(['detail' => 'Une fiche n\'est pas membre d\'elle-même.'], 422);
        }
        // On crée le lien depuis une personne dont on voit le détail, vers un groupe ou une structure qu'on voit.
        if (!$this->visibilite->voitDetail($personne) || !$this->visibilite->voitPersonne($collectif)) {
            throw $this->createAccessDeniedException();
        }
        $type = fn (string $id) => $this->base->fetchOne('select type from annuaire.personne where id = :i', ['i' => $id]);
        if ('personne' !== $type($personne) || !in_array($type($collectif), ['artiste', 'structure'], true)) {
            return $this->json(['detail' => 'Le lien relie une fiche de personne à une fiche de groupe (artiste) ou de structure.'], 422);
        }
        if ($this->base->fetchOne('select 1 from annuaire.lien_membre where personne_id = :p and collectif_id = :c', ['p' => $personne, 'c' => $collectif])) {
            return $this->json(['detail' => 'Ce lien existe déjà : modifiez ses dates ou son rôle.'], 409);
        }
        $id = (string) Uuid::v7();
        $this->base->insert('annuaire.lien_membre', ['id' => $id, 'personne_id' => $personne, 'collectif_id' => $collectif] + $v);

        return $this->json(['id' => $id], 201);
    }

    #[Route('/api/liens-membre/{id}', methods: ['PATCH'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function modifier(string $id, Request $requete): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ECRIRE_PERSONNE);
        $lien = $this->base->fetchAssociative('select personne_id, role, debut, fin from annuaire.lien_membre where id = :i', ['i' => $id]);
        if (!$lien) {
            return $this->json(['detail' => 'Lien inconnu.'], 404);
        }
        if (!$this->visibilite->voitDetail($lien['personne_id'])) {
            throw $this->createAccessDeniedException();
        }
        $v = $this->valeurs((json_decode($requete->getContent(), true) ?: []) + $lien);
        $this->base->update('annuaire.lien_membre', $v, ['id' => $id]);

        return $this->json(['id' => $id]);
    }

    #[Route('/api/liens-membre/{id}', methods: ['DELETE'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function supprimer(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ECRIRE_PERSONNE);
        $lien = Uuid::isValid($id) ? $this->base->fetchAssociative('select personne_id from annuaire.lien_membre where id = :i', ['i' => $id]) : false;
        if (!$lien) {
            return $this->json(['detail' => 'Lien inconnu.'], 404);
        }
        if (!$this->visibilite->voitDetail($lien['personne_id'])) {
            throw $this->createAccessDeniedException();
        }
        $this->base->delete('annuaire.lien_membre', ['id' => $id]);

        return $this->json(null, 204);
    }

    /** @return array{role: ?string, debut: ?string, fin: ?string} */
    private function valeurs(array $d): array
    {
        $role = trim((string) ($d['role'] ?? ''));
        if (mb_strlen($role) > 80) {
            throw new \DomainException('role : 80 caractères au plus.');
        }
        $date = function (string $champ) use ($d): ?string {
            $v = $d[$champ] ?? null;
            if (null === $v || '' === $v) {
                return null;
            }
            $x = is_string($v) ? \DateTimeImmutable::createFromFormat('!Y-m-d', substr($v, 0, 10)) : false;
            if (!$x) {
                throw new \DomainException("$champ : date attendue au format AAAA-MM-JJ.");
            }

            return $x->format('Y-m-d');
        };
        [$debut, $fin] = [$date('debut'), $date('fin')];
        if ($debut && $fin && $fin < $debut) {
            throw new \DomainException('La fin précède le début.');
        }

        return ['role' => '' === $role ? null : $role, 'debut' => $debut, 'fin' => $fin];
    }
}
