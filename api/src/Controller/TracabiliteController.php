<?php

namespace App\Controller;

use App\Security\DroitsMembres;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Qui a créé et modifié la fiche d'une personne, ses adhésions et ses paiements, et quand. Administration seulement.
 *   GET /api/personnes/{id}/tracabilite
 *   → { fiche: { creeLe, creePar, modifieLe, modifiePar }, adhesions: [{ id, association, categorie, … }], paiements: [{ id, montant, … }] }
 * `creePar` et `modifiePar` sont { id, nom } ou null (ligne antérieure à la traçabilité, reprise de données, ligne de commande).
 */
final class TracabiliteController extends AbstractController
{
    public function __construct(private Connection $base) {}

    #[Route('/api/personnes/{id}/tracabilite', methods: ['GET'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function __invoke(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(DroitsMembres::ADMIN);
        if (!Uuid::isValid($id)) {
            return $this->json(['detail' => 'Fiche inconnue.'], 404);
        }
        $auteurs = fn (string $alias) => "case when $alias.id is null then null else json_build_object('id', $alias.id, 'nom', concat_ws(' ', $alias.prenom, $alias.nom)) end";
        $lignes = fn (string $sql) => array_map(function ($l) {
            foreach (['creePar', 'modifiePar'] as $c) {
                $l[$c] = null === $l[$c] ? null : json_decode($l[$c], true);
            }

            return $l;
        }, $this->base->fetchAllAssociative($sql, ['id' => $id]));

        $fiche = $lignes('select p.cree_le as "creeLe", '.$auteurs('c').' as "creePar", p.modifie_le as "modifieLe", '.$auteurs('m').' as "modifiePar"
            from annuaire.personne p left join annuaire.personne c on c.id = p.cree_par left join annuaire.personne m on m.id = p.modifie_par where p.id = :id');
        if (!$fiche) {
            return $this->json(['detail' => 'Fiche inconnue.'], 404);
        }

        return $this->json([
            'fiche' => $fiche[0],
            'adhesions' => $lignes('select a.id, o.nom as association, a.categorie, a.cree_le as "creeLe", '.$auteurs('c').' as "creePar", a.modifie_le as "modifieLe", '.$auteurs('m').' as "modifiePar"
                from adhesion.adhesion a join annuaire.organisation o on o.id = a.association_id
                left join annuaire.personne c on c.id = a.cree_par left join annuaire.personne m on m.id = a.modifie_par
                where a.membre_id = :id order by lower(a.periode) desc'),
            'paiements' => $lignes('select x.id, x.montant, x.date_paiement as "datePaiement", x.cree_le as "creeLe", '.$auteurs('c').' as "creePar", x.modifie_le as "modifieLe", '.$auteurs('m').' as "modifiePar"
                from adhesion.paiement x left join annuaire.personne c on c.id = x.cree_par left join annuaire.personne m on m.id = x.modifie_par
                where x.payeur_id = :id order by x.date_paiement desc, x.cree_le desc'),
        ]);
    }
}
