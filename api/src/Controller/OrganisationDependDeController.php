<?php

namespace App\Controller;

use App\Security\DroitsMembres;
use App\Service\Arbre;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * De qui dépend une organisation (la mère, un chapitre, Productions) : une autre organisation ou une
 * fiche de club ou d'association, sans boucle. Administration seulement.
 *   PATCH /api/organisations/{id}/depend-de   { "dependDe": uuid | null }
 */
final class OrganisationDependDeController extends AbstractController
{
    #[Route('/api/organisations/{id}/depend-de', methods: ['PATCH'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function __invoke(string $id, Request $requete, Connection $base, Arbre $arbre): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ADMIN);
        $cible = (json_decode($requete->getContent(), true) ?: [])['dependDe'] ?? null;
        if (null !== $cible && (!is_string($cible) || !Uuid::isValid($cible))) {
            return $this->json(['detail' => 'dependDe : identifiant d\'un club, d\'une association ou d\'une organisation, ou null.'], 400);
        }
        if (!$base->fetchOne('select 1 from annuaire.organisation where id = :i', ['i' => $id])) {
            return $this->json(['detail' => 'Organisation inconnue.'], 404);
        }
        if (null !== $cible) {
            if ($cible === $id) {
                return $this->json(['detail' => 'Une organisation ne dépend pas d\'elle-même.'], 422);
            }
            if (null === ($nom = $arbre->nom($cible))) {
                return $this->json(['detail' => '« Dépend de » doit être un club, une association ou une organisation JaXaJ.'], 422);
            }
            if ($arbre->boucle($id, $cible)) {
                return $this->json(['detail' => sprintf('Cela ferait une boucle : « %s » dépend déjà, directement ou non, de cette organisation.', $nom)], 422);
            }
        }
        $base->update('annuaire.organisation', ['parent_id' => $cible], ['id' => $id]);

        return $this->json(['id' => $id, 'dependDe' => $cible]);
    }
}
