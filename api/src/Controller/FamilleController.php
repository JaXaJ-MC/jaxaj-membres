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
 * Lien famille : une personne est de la famille d'un membre, ce qui lui donne le niveau « famille »
 * (voir les niveaux d'accès du calendrier). Un lien est une information personnelle : on le voit
 * avec le détail de la fiche, et on ne nomme l'autre personne que si on la voit elle-même.
 *   GET    /api/personnes/{id}/famille     →   { "familleDe": [lien…], "famille": [lien…] }
 *   POST   /api/liens-famille              { personne, membre, nature }
 *   DELETE /api/liens-famille/{id}
 */
final class FamilleController extends AbstractController
{
    public function __construct(private Connection $base, private Visibilite $visibilite) {}

    #[Route('/api/personnes/{id}/famille', methods: ['GET'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function lire(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::LIRE);
        if (!Uuid::isValid($id) || !$this->visibilite->voitDetail($id)) {
            throw $this->createAccessDeniedException();
        }
        $liens = fn (string $moi, string $autre) => array_map(fn ($l) => [
            'id' => $l['id'], 'nature' => $l['nature'], 'personne' => $l['autre'],
            'nom' => $this->visibilite->voitPersonne($l['autre']) ? $l['nom'] : null,  // sinon : hors du périmètre
        ], $this->base->fetchAllAssociative(
            "select l.id, l.nature, l.$autre as autre, concat_ws(' ', p.prenom, p.nom) as nom
             from annuaire.lien_famille l join annuaire.personne p on p.id = l.$autre
             where l.$moi = :id order by p.nom, p.prenom", ['id' => $id]));

        return $this->json(['familleDe' => $liens('personne_id', 'membre_id'), 'famille' => $liens('membre_id', 'personne_id')]);
    }

    #[Route('/api/liens-famille', methods: ['POST'])]
    public function creer(Request $requete): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ECRIRE_PERSONNE);
        $d = json_decode($requete->getContent(), true) ?: [];
        [$personne, $membre] = [$d['personne'] ?? null, $d['membre'] ?? null];
        $nature = trim((string) ($d['nature'] ?? ''));
        if (!is_string($personne) || !is_string($membre) || !Uuid::isValid($personne) || !Uuid::isValid($membre) || mb_strlen($nature) > 60) {
            return $this->json(['detail' => 'Attendu : personne et membre (identifiants de fiches), nature (60 caractères au plus).'], 400);
        }
        if ($personne === $membre) {
            return $this->json(['detail' => 'Une personne n\'est pas de sa propre famille.'], 422);
        }
        // On crée le lien depuis une fiche dont on voit le détail, vers une personne qu'on voit.
        if (!$this->visibilite->voitPersonne($personne) || !$this->visibilite->voitPersonne($membre)
            || !($this->visibilite->voitDetail($personne) || $this->visibilite->voitDetail($membre))) {
            throw $this->createAccessDeniedException();
        }
        $existe = fn (string $id) => (bool) $this->base->fetchOne("select 1 from annuaire.personne where id = :i and type = 'personne'", ['i' => $id]);
        if (!$existe($personne) || !$existe($membre)) {
            return $this->json(['detail' => 'Le lien famille relie deux fiches de personnes.'], 422);
        }
        if ($this->base->fetchOne('select 1 from annuaire.lien_famille where personne_id = :p and membre_id = :m', ['p' => $personne, 'm' => $membre])) {
            return $this->json(['detail' => 'Ce lien existe déjà.'], 409);
        }
        $id = (string) Uuid::v7();
        $this->base->insert('annuaire.lien_famille', ['id' => $id, 'personne_id' => $personne, 'membre_id' => $membre, 'nature' => '' === $nature ? null : $nature]);

        return $this->json(['id' => $id], 201);
    }

    #[Route('/api/liens-famille/{id}', methods: ['DELETE'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function supprimer(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ECRIRE_PERSONNE);
        $lien = Uuid::isValid($id) ? $this->base->fetchAssociative('select personne_id, membre_id from annuaire.lien_famille where id = :i', ['i' => $id]) : false;
        if (!$lien) {
            return $this->json(['detail' => 'Lien inconnu.'], 404);
        }
        if (!($this->visibilite->voitDetail($lien['personne_id']) || $this->visibilite->voitDetail($lien['membre_id']))) {
            throw $this->createAccessDeniedException();
        }
        $this->base->delete('annuaire.lien_famille', ['id' => $id]);

        return $this->json(null, 204);
    }
}
