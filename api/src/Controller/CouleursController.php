<?php

namespace App\Controller;

use App\Security\DroitsMembres;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Couleurs d'une organisation ou d'une fiche de structure : la principale, puis jusqu'à trois bandes, et la couleur
 * du texte posé dessus. Elles identifient l'organisateur partout. Administration seulement.
 *   PUT /api/structures/{id}/couleurs   { "couleurs": ["#FFD700", "#FF0000"], "texte": "#000000" | null }
 * Une liste vide retire les couleurs : la structure prend alors celles dont elle dépend.
 */
final class CouleursController extends AbstractController
{
    #[Route('/api/structures/{id}/couleurs', methods: ['PUT'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function __invoke(string $id, Request $requete, Connection $base): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ADMIN);
        $d = json_decode($requete->getContent(), true);
        $liste = is_array($d) ? ($d['couleurs'] ?? null) : null;
        $texte = is_array($d) ? ($d['texte'] ?? null) : null;
        $hex = fn ($c) => is_string($c) && preg_match('/^#[0-9A-Fa-f]{6}$/', $c) ? strtoupper($c) : null;
        if (!is_array($liste) || !array_is_list($liste) || count($liste) > 4 || in_array(null, array_map($hex, $liste), true)
            || (null !== $texte && null === $hex($texte))) {
            return $this->json(['detail' => 'Attendu : couleurs (quatre au plus, au format #RRGGBB) et texte (#RRGGBB ou null).'], 400);
        }
        $couleurs = array_values(array_unique(array_map($hex, $liste)));
        $texte = null === $texte || !$couleurs ? null : $hex($texte);
        $valeurs = ['couleurs' => '{'.implode(',', $couleurs).'}', 'couleur_texte' => $texte];
        if (!Uuid::isValid($id)) {
            return $this->json(['detail' => 'Structure inconnue.'], 404);
        }
        $modifie = $base->update('annuaire.organisation', $valeurs, ['id' => $id])
            ?: $base->executeStatement("update annuaire.personne set couleurs = :c, couleur_texte = :t where id = :i and type = 'structure'", ['c' => $valeurs['couleurs'], 't' => $texte, 'i' => $id]);
        if (!$modifie) {
            return $this->json(['detail' => 'Structure inconnue.'], 404);
        }

        return $this->json(['id' => $id, 'couleurs' => $couleurs, 'couleurTexte' => $texte]);
    }
}
