<?php

namespace App\Controller;

use App\Security\DroitsMembres;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Les structures de l'arbre « dépend de » : organisations de l'annuaire (chapitres JaXaJ, mère…)
 * et fiches de clubs et d'associations, avec ce dont chacune dépend. Sert à choisir de qui dépend
 * une fiche et à reconstituer l'arbre. Les noms de clubs et d'associations sont des informations
 * publiques : la liste n'est pas limitée au périmètre de l'utilisateur.
 *   GET /api/structures   →   [{ id, nom, origine: organisation|fiche, sousType, dependDe, statut, couleurs, couleurTexte, couleurLiseret }]
 * `couleurs` : celles de la structure elle-même (vide si elle n'en a pas : elle prend alors celles dont elle dépend).
 */
final class StructuresController extends AbstractController
{
    #[Route('/api/structures', methods: ['GET'])]
    public function __invoke(Connection $base): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::LIRE);

        return $this->json(array_map(fn ($l) => ['couleurs' => json_decode($l['couleurs'], true)] + $l, $base->fetchAllAssociative(
            "select o.id, o.nom, 'organisation' as origine, o.genre as \"sousType\", o.parent_id as \"dependDe\", 'actif' as statut,
                    to_json(o.couleurs) as couleurs, o.couleur_texte as \"couleurTexte\", o.couleur_liseret as \"couleurLiseret\"
             from annuaire.organisation o
             union all
             select p.id, p.nom, 'fiche', p.sous_type, p.depend_de, p.statut, to_json(p.couleurs), p.couleur_texte, p.couleur_liseret
             from annuaire.personne p where p.type = 'structure'
             order by nom")));
    }
}
