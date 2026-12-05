<?php

namespace App\EventListener;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Uid\Uuid;
use App\Security\Utilisateur;

/**
 * Pose, à chaque requête, la personne du compte connecté dans le réglage de session `app.utilisateur` : les déclencheurs
 * de la base (annuaire.maj_auteur) y lisent l'auteur de ce qu'ils créent et modifient (fiches, adhésions, paiements),
 * quelle que soit la façon d'écrire (ORM, requête directe). Sans connexion, le réglage est vidé : pas d'auteur.
 * Le listener passe après l'authentification (priorité du pare-feu : 8).
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
final class AuteurDeLaRequete
{
    public function __construct(private Security $securite, private Connection $base) {}

    public function __invoke(RequestEvent $evenement): void
    {
        if (!$evenement->isMainRequest()) {
            return;
        }
        $utilisateur = $this->securite->getUser();
        $personne = $utilisateur instanceof Utilisateur ? $utilisateur->getPersonne() : null;
        $this->base->executeStatement("select set_config('app.utilisateur', :p, false)", ['p' => null !== $personne && Uuid::isValid($personne) ? $personne : '']);
    }
}
