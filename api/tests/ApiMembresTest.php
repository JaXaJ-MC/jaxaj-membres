<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * API membres avec les jetons de l'appli comptes : droits par profil, recherche, coordonnées
 * masquées pour l'accueil, adhésions, cotisations au tarif en vigueur, contrôle d'accès.
 * Chaque test est annulé à la fin (DAMA).
 */
class ApiMembresTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    /** Jeton tel que l'appli comptes le délivre. */
    private function jeton(array $droits, string $personne = '0190f1d2-0000-7000-8000-000000000002'): array
    {
        $jwt = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'username' => 'test@example.org', 'compte' => '0190f1d2-0000-7000-8000-000000000001',
            'personne' => $personne, 'droits' => $droits,
        ]);

        return ['HTTP_AUTHORIZATION' => 'Bearer '.$jwt, 'HTTP_ACCEPT' => 'application/json'];
    }

    private function association(string $nom): string
    {
        return static::getContainer()->get(Connection::class)
            ->fetchOne('select id from annuaire.organisation where nom = :n', ['n' => $nom]);
    }

    private function envoyer(string $methode, string $chemin, array $corps, array $jeton): array
    {
        $type = 'PATCH' === $methode ? 'application/merge-patch+json' : 'application/json';
        $this->client->request($methode, $chemin, server: $jeton + ['CONTENT_TYPE' => $type], content: json_encode($corps));

        return json_decode($this->client->getResponse()->getContent(), true) ?? [];
    }

    private function creeeHier(string $personne): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            "update annuaire.personne set cree_le = now() - interval '1 day' where id = :id", ['id' => $personne]);
    }

    private function lire(string $chemin, array $jeton): array
    {
        $this->client->request('GET', $chemin, server: $jeton);

        return json_decode($this->client->getResponse()->getContent(), true) ?? [];
    }

    public function testAuthentificationEtDroits(): void
    {
        $this->client->request('GET', '/api/personnes');
        self::assertResponseStatusCodeSame(401);

        $this->lire('/api/personnes', $this->jeton(['calendrier:admin']));
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/api/personnes', server: ['HTTP_AUTHORIZATION' => 'Bearer faux.jeton.signe']);
        self::assertResponseStatusCodeSame(401);

        $this->lire('/api/personnes', $this->jeton(['membres:admin']));
        self::assertResponseIsSuccessful();
    }

    public function testFichePersonneEtRecherche(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $fiche = $this->envoyer('POST', '/api/personnes', [
            'nom' => 'Garçon', 'prenom' => 'José', 'surnom' => 'Jojo', 'dateNaissance' => '1985-06-15',
            'telephone' => '06 12 34 56 78', 'email' => 'jose@example.org',
            'adresse' => ['ligne1' => '1 rue du Port', 'code_postal' => '64100', 'ville' => 'Bayonne', 'pays' => 'FR'],
        ], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('0612345678', $fiche['telephone']);
        self::assertSame('Bayonne', $fiche['adresse']['ville']);

        // Recherche sans accents ni majuscules, plusieurs mots.
        foreach (['jose', 'GARCON', 'jojo garc', 'José Garçon'] as $q) {
            $trouves = $this->lire('/api/personnes?q='.urlencode($q), $admin);
            self::assertSame(['José'], array_column($trouves, 'prenom'), "recherche « $q »");
        }
        self::assertSame([], $this->lire('/api/personnes?q=inconnu', $admin));

        // Modification partielle.
        $modifiee = $this->envoyer('PATCH', '/api/personnes/'.$fiche['id'], ['telephone' => null, 'adresse' => ['ville' => 'Anglet']], $admin);
        self::assertResponseIsSuccessful();
        self::assertNull($modifiee['telephone']);
        self::assertSame(['ligne1' => '1 rue du Port', 'ligne2' => null, 'code_postal' => '64100', 'ville' => 'Anglet', 'pays' => 'FR'], $modifiee['adresse']);

        // Validation.
        $this->envoyer('POST', '/api/personnes', ['nom' => 'X', 'email' => 'pas-un-mail'], $admin);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('POST', '/api/personnes', ['nom' => ''], $admin);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAccueilVoitPeuEtNInscritQueDuPublic(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $prod = $this->association('JaXaJ Productions');
        $accueil = $this->jeton(['membres:accueil:'.$prod]);
        $id = $this->envoyer('POST', '/api/personnes', ['nom' => 'Durand', 'dateNaissance' => '1990-01-01',
            'telephone' => '0600000000'], $admin)['id'];
        $this->creeeHier($id);

        // L'accueil lit une fiche ancienne sans les coordonnées ni la date de naissance.
        $fiche = $this->lire('/api/personnes/'.$id, $accueil);
        self::assertSame('Durand', $fiche['nom']);
        self::assertArrayNotHasKey('telephone', $fiche);
        self::assertArrayNotHasKey('dateNaissance', $fiche);

        // Il inscrit une personne sur place, et la fait adhérer comme adhérent événement à Productions.
        $nouveau = $this->envoyer('POST', '/api/personnes', ['nom' => 'Martin', 'email' => 'martin@example.org'], $accueil);
        self::assertResponseStatusCodeSame(201);

        // Une fiche du jour, il la relit en entier et peut la corriger ; une ancienne, non.
        $fiche = $this->lire('/api/personnes/'.$nouveau['id'], $accueil);
        self::assertSame('martin@example.org', $fiche['email']);
        self::assertTrue($fiche['detail']);  // signale à l'interface que le détail est visible
        $this->envoyer('PATCH', '/api/personnes/'.$nouveau['id'], ['email' => 'p.martin@example.org'], $accueil);
        self::assertResponseIsSuccessful();
        $this->envoyer('PATCH', '/api/personnes/'.$id, ['nom' => 'Dupont'], $accueil);
        self::assertResponseStatusCodeSame(403);
        $adhesion = ['membre' => '/api/personnes/'.$nouveau['id'], 'association' => '/api/organisations/'.$prod,
            'categorie' => '/api/categories/public', 'debut' => '2027-03-13'];
        $this->envoyer('POST', '/api/adhesions', $adhesion, $accueil);
        self::assertResponseStatusCodeSame(201);

        // Mais pas en full patch, ni auprès d'une autre association.
        $this->envoyer('POST', '/api/adhesions', ['categorie' => '/api/categories/full_patch', 'debut' => '2027-06-01'] + $adhesion, $accueil);
        self::assertResponseStatusCodeSame(403);
        $this->envoyer('POST', '/api/adhesions', ['association' => '/api/organisations/'.$this->association('JaXaJ MC Béarn'), 'debut' => '2027-06-01'] + $adhesion, $accueil);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdhesionsCotisationsEtAcces(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $id = $this->envoyer('POST', '/api/personnes', ['nom' => 'Lacoste', 'prenom' => 'Pierre'], $admin)['id'];
        $base = ['membre' => '/api/personnes/'.$id, 'association' => '/api/organisations/'.$bearn];

        // Suiveur de janvier à mars, puis full patch : l'historique est conservé.
        $suiveur = $this->envoyer('POST', '/api/adhesions', $base + ['categorie' => '/api/categories/suiveur', 'debut' => '2027-01-01', 'fin' => '2027-03-31'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('2027-03-31', substr($suiveur['fin'], 0, 10));
        $patch = $this->envoyer('POST', '/api/adhesions', $base + ['categorie' => '/api/categories/full_patch', 'debut' => '2027-04-01'], $admin);
        self::assertResponseStatusCodeSame(201);

        // Chevauchement refusé, avec l'adhésion qui gêne.
        $conflit = $this->envoyer('POST', '/api/adhesions', $base + ['categorie' => '/api/categories/support', 'debut' => '2027-03-15'], $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('déjà une adhésion Suiveur à JaXaJ MC Béarn du 01/01/2027 au 31/03/2027', $conflit['detail']);

        // Association qui n'est pas une association JaXaJ : refusée.
        $this->envoyer('POST', '/api/adhesions', ['association' => '/api/organisations/'.$this->association('JaXaJ MC').'-x'] + $base + ['categorie' => '/api/categories/support'], $admin);
        self::assertResponseStatusCodeSame(400);

        self::assertCount(2, $this->lire('/api/adhesions?membre='.$id, $admin));

        // Cotisation d'avril sans montant : tarif full patch 2027 (repris de 2026), 60 €.
        $avril = $this->envoyer('POST', '/api/cotisations', ['adhesion' => '/api/adhesions/'.$patch['id'], 'debut' => '2027-04-01'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('60.00', $avril['montant']);
        self::assertSame('2027-04-30', substr($avril['fin'], 0, 10));

        // Pas de tarif : message clair.
        $sans = $this->envoyer('POST', '/api/cotisations', ['adhesion' => '/api/adhesions/'.$patch['id'], 'debut' => '2031-04-01'], $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Aucun tarif', $sans['detail']);

        // Accès : cotisation d'avril non réglée → refusé ; mai gratuit → accordé.
        $acces = $this->lire("/api/personnes/$id/acces?jour=2027-04-12", $admin);
        self::assertResponseIsSuccessful();
        self::assertFalse($acces['acces']);
        self::assertCount(1, $acces['cotisations']);
        $this->envoyer('POST', '/api/cotisations', ['adhesion' => '/api/adhesions/'.$patch['id'], 'debut' => '2027-05-01',
            'gratuite' => true, 'motifGratuite' => 'Organisation de l\'événement'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertTrue($this->lire("/api/personnes/$id/acces?jour=2027-05-20", $admin)['acces']);
        self::assertFalse($this->lire("/api/personnes/$id/acces?jour=2027-05-20&association=".$this->association('JaXaJ Productions'), $admin)['acces']);
        self::assertTrue($this->lire("/api/personnes/$id/acces?jour=2027-05-20&association[]=".$this->association('JaXaJ Productions').'&association[]='.$bearn, $admin)['acces']);

        // Clore l'adhésion full patch.
        $close = $this->envoyer('PATCH', '/api/adhesions/'.$patch['id'], ['fin' => '2027-12-31'], $admin);
        self::assertResponseIsSuccessful();
        self::assertSame('2027-12-31', substr($close['fin'], 0, 10));
    }

    public function testListeEtPaiementDuMois(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $avec = $this->envoyer('POST', '/api/personnes', ['nom' => 'Aaaa-Liste', 'prenom' => 'Avec'], $admin)['id'];
        $sans = $this->envoyer('POST', '/api/personnes', ['nom' => 'Aaaa-Liste', 'prenom' => 'Sans'], $admin)['id'];
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$avec, 'association' => '/api/organisations/'.$bearn,
            'categorie' => '/api/categories/suiveur', 'debut' => '2027-01-01'], $admin);
        self::assertResponseStatusCodeSame(201);

        // Liste du mois : suiveur à payer 30 €, l'autre sans adhésion ; triée par nom, prénom.
        $liste = $this->lire('/api/liste?mois=2027-03', $admin);
        self::assertSame('2027-03', $liste['mois']);
        $lignes = array_values(array_filter($liste['personnes'], fn ($p) => 'Aaaa-Liste' === $p['nom']));
        self::assertSame(['Avec', 'Sans'], array_column($lignes, 'prenom'));
        self::assertSame(['statut' => 'a_payer', 'du' => '30.00', 'regle' => null, 'reste' => '30.00'], $lignes[0]['mois']);
        self::assertSame('suiveur', $lignes[0]['categorie']);
        self::assertSame('aucune_adhesion', $lignes[1]['mois']['statut']);

        // « Payé ce mois-ci » : cotisation de mars créée au tarif, paiement enregistré.
        $ligne = $this->envoyer('POST', "/api/personnes/$avec/paiement-mois", ['mois' => '2027-03', 'moyen' => 'cheque'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['statut' => 'paye', 'du' => '30.00', 'regle' => '30.00', 'reste' => '0.00'], $ligne['mois']);
        self::assertSame('2027-03-31', $ligne['derniere_cotisation']);
        self::assertTrue($this->lire("/api/personnes/$avec/acces?jour=2027-03-20", $admin)['acces']);
        $cotisations = $this->lire("/api/cotisations?membre=$avec", $admin);
        self::assertCount(1, $cotisations);
        self::assertSame('2027-03-31', substr($cotisations[0]['fin'], 0, 10));

        // Deuxième fois : refusé, rien n'est enregistré en double.
        $refus = $this->envoyer('POST', "/api/personnes/$avec/paiement-mois", ['mois' => '2027-03'], $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('déjà réglée', $refus['detail']);
        self::assertSame('30.00', static::getContainer()->get(Connection::class)->fetchOne(
            'select sum(p.montant) from adhesion.paiement p where p.payeur_id = :id', ['id' => $avec]));

        // Sans adhésion, moyen inconnu : refusés.
        $this->envoyer('POST', "/api/personnes/$sans/paiement-mois", ['mois' => '2027-03'], $admin);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('POST', "/api/personnes/$avec/paiement-mois", ['mois' => '2027-04', 'moyen' => 'troc'], $admin);
        self::assertResponseStatusCodeSame(400);

        // L'accueil (Productions) ne peut pas encaisser une cotisation de membre du club du Béarn.
        $accueil = $this->jeton(['membres:accueil:'.$this->association('JaXaJ Productions')]);
        self::assertNotEmpty($this->lire('/api/liste?mois=2027-04', $accueil)['personnes']);
        $this->envoyer('POST', "/api/personnes/$avec/paiement-mois", ['mois' => '2027-04'], $accueil);
        self::assertResponseStatusCodeSame(403);
    }

    public function testChangementDeNiveau(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $euskadi = $this->association('JaXaJ MC Euskadi');
        $id = $this->envoyer('POST', '/api/personnes', ['nom' => 'Etcheverry', 'prenom' => 'Ane'], $admin)['id'];
        $suiveur = $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$id, 'association' => '/api/organisations/'.$euskadi,
            'categorie' => '/api/categories/suiveur', 'debut' => '2027-01-01'], $admin)['id'];

        // Suiveur → full patch au 1er avril : l'ancienne se termine le 31 mars, la nouvelle reste ouverte.
        $r = $this->envoyer('POST', "/api/adhesions/$suiveur/changement", ['categorie' => 'full_patch', 'date' => '2027-04-01'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['categorie' => 'suiveur', 'debut' => '2027-01-01', 'fin' => '2027-03-31'], array_diff_key($r['ancienne'], ['id' => 1]));
        self::assertSame(['categorie' => 'full_patch', 'debut' => '2027-04-01', 'fin' => null], array_diff_key($r['nouvelle'], ['id' => 1]));
        self::assertCount(2, $this->lire('/api/adhesions?membre='.$id, $admin));
        self::assertSame('full_patch', array_values(array_filter($this->lire('/api/liste?mois=2027-05', $admin)['personnes'], fn ($p) => $p['id'] === $id))[0]['categorie']);

        // Même niveau, date hors période, catégorie inconnue : refusés.
        $nouvelle = $r['nouvelle']['id'];
        $this->envoyer('POST', "/api/adhesions/$nouvelle/changement", ['categorie' => 'full_patch', 'date' => '2027-06-01'], $admin);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('POST', "/api/adhesions/$nouvelle/changement", ['categorie' => 'observateur', 'date' => '2027-02-01'], $admin);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('POST', "/api/adhesions/$nouvelle/changement", ['categorie' => 'inconnue', 'date' => '2027-06-01'], $admin);
        self::assertResponseStatusCodeSame(400);

        // L'accueil ne peut pas faire passer quelqu'un full patch.
        $this->envoyer('POST', "/api/adhesions/$nouvelle/changement", ['categorie' => 'observateur', 'date' => '2027-06-01'],
            $this->jeton(['membres:accueil']));
        self::assertResponseStatusCodeSame(403);
    }

    public function testRoles(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $mere = $this->association('JaXaJ MC');
        $a = $this->envoyer('POST', '/api/personnes', ['nom' => 'Lassalle', 'prenom' => 'Jean'], $admin)['id'];
        $b = $this->envoyer('POST', '/api/personnes', ['nom' => 'Bordes', 'prenom' => 'Marie'], $admin)['id'];

        $president = $this->envoyer('POST', '/api/roles', ['personne' => '/api/personnes/'.$a, 'organisation' => '/api/organisations/'.$bearn,
            'role' => 'president', 'debut' => '2026-01-17'], $admin);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/roles', ['personne' => '/api/personnes/'.$b, 'organisation' => '/api/organisations/'.$mere,
            'role' => 'tresorier', 'debut' => '2026-01-17'], $admin);
        self::assertResponseStatusCodeSame(201);

        // Un seul président à la fois : refusé tant que le mandat en cours n'est pas terminé.
        $nouveau = ['personne' => '/api/personnes/'.$b, 'organisation' => '/api/organisations/'.$bearn, 'role' => 'president', 'debut' => '2027-01-16'];
        $conflit = $this->envoyer('POST', '/api/roles', $nouveau, $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Un seul président(e) à la fois à JaXaJ MC Béarn : Jean Lassalle l\'est déjà depuis le 17/01/2026, sans date de fin', $conflit['detail']);
        $fin = $this->envoyer('PATCH', '/api/roles/'.$president['id'], ['fin' => '2027-01-15'], $admin);
        self::assertSame('2027-01-15', substr($fin['fin'], 0, 10));
        $this->envoyer('POST', '/api/roles', $nouveau, $admin);
        self::assertResponseStatusCodeSame(201);

        // Sergent d'armes et chef de file : un titulaire à la fois, comme les autres.
        $sergent = ['personne' => '/api/personnes/'.$a, 'organisation' => '/api/organisations/'.$bearn, 'role' => 'sergent_armes', 'debut' => '2026-03-01'];
        $this->envoyer('POST', '/api/roles', $sergent, $admin);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/roles', ['personne' => '/api/personnes/'.$b] + $sergent, $admin);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('POST', '/api/roles', ['role' => 'vice_tresorier'] + $sergent, $admin);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/roles', ['role' => 'chef_de_file'] + $sergent, $admin);
        self::assertResponseStatusCodeSame(201);

        // Rôle inconnu : refusé. Historique par personne et par association.
        $this->envoyer('POST', '/api/roles', ['role' => 'roi'] + $nouveau, $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(5, $this->lire('/api/roles?organisation='.$bearn, $admin));
        self::assertSame(['tresorier', 'president'], array_column($this->lire('/api/roles?personne='.$b, $admin), 'role'));

        // Les rôles en cours (aujourd'hui) apparaissent dans la liste.
        $ligne = array_values(array_filter($this->lire('/api/liste', $admin)['personnes'], fn ($p) => $p['id'] === $b))[0];
        self::assertSame([['role' => 'tresorier', 'organisation' => $mere]], $ligne['roles']);

        // La gestion du Béarn gère les rôles du Béarn, pas ceux de la mère ; l'accueil, aucun.
        $gestionBearn = $this->jeton(['membres:gestion:'.$bearn]);
        $this->envoyer('POST', '/api/roles', ['personne' => '/api/personnes/'.$a, 'organisation' => '/api/organisations/'.$bearn,
            'role' => 'secretaire', 'debut' => '2026-02-01'], $gestionBearn);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/roles', ['personne' => '/api/personnes/'.$a, 'organisation' => '/api/organisations/'.$mere,
            'role' => 'secretaire', 'debut' => '2026-02-01'], $gestionBearn);
        self::assertResponseStatusCodeSame(403);
        $this->envoyer('POST', '/api/roles', ['personne' => '/api/personnes/'.$a, 'organisation' => '/api/organisations/'.$bearn,
            'role' => 'representant', 'debut' => '2026-02-01'], $this->jeton(['membres:accueil']));
        self::assertResponseStatusCodeSame(403);
    }

    /** Corriger l'historique : dates d'une adhésion reprise, début d'un rôle, suppression d'une saisie erronée. */
    public function testCorrectionDeLHistorique(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $gestion = $this->jeton(['membres:gestion']);
        $mere = $this->association('JaXaJ MC');
        $id = $this->envoyer('POST', '/api/personnes', ['nom' => 'Etchart', 'prenom' => 'Paul'], $admin)['id'];
        $base = ['membre' => '/api/personnes/'.$id, 'association' => '/api/organisations/'.$mere, 'categorie' => '/api/categories/full_patch'];

        // Adhésion reprise aux dates approximatives : la nouvelle saisie la recouvre.
        $reprise = $this->envoyer('POST', '/api/adhesions', $base + ['debut' => '2009-01-01', 'fin' => '2018-12-31'], $admin);
        $this->envoyer('POST', '/api/adhesions', $base + ['debut' => '2009-10-17', 'fin' => '2025-12-31'], $admin);
        self::assertResponseStatusCodeSame(422);

        // On corrige ses dates, y compris en avançant le début au-delà de l'ancienne fin.
        $corrigee = $this->envoyer('PATCH', '/api/adhesions/'.$reprise['id'], ['debut' => '2019-06-01', 'fin' => '2020-12-31'], $gestion);
        self::assertResponseIsSuccessful();
        self::assertSame(['2019-06-01', '2020-12-31'], [substr($corrigee['debut'], 0, 10), substr($corrigee['fin'], 0, 10)]);
        $this->envoyer('PATCH', '/api/adhesions/'.$reprise['id'], ['fin' => '2019-01-01'], $gestion);
        self::assertResponseStatusCodeSame(422);

        // Supprimer une saisie erronée : l'administration seulement.
        $this->client->request('DELETE', '/api/adhesions/'.$reprise['id'], server: $gestion);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('DELETE', '/api/adhesions/'.$reprise['id'], server: $admin);
        self::assertResponseStatusCodeSame(204);
        $nouvelle = $this->envoyer('POST', '/api/adhesions', $base + ['debut' => '2009-10-17', 'fin' => '2025-12-31'], $admin);
        self::assertResponseStatusCodeSame(201);

        // Une adhésion avec des cotisations ne se supprime pas.
        $this->envoyer('POST', '/api/cotisations', ['adhesion' => '/api/adhesions/'.$nouvelle['id'], 'debut' => '2025-01-01', 'montant' => '60.00'], $admin);
        self::assertResponseStatusCodeSame(201);
        $this->client->request('DELETE', '/api/adhesions/'.$nouvelle['id'], server: $admin);
        self::assertResponseStatusCodeSame(422);

        // Rôle passé : début et fin modifiables.
        $role = $this->envoyer('POST', '/api/roles', ['personne' => '/api/personnes/'.$id, 'organisation' => '/api/organisations/'.$mere,
            'role' => 'chef_de_file', 'debut' => '2010-01-01', 'fin' => '2011-12-31'], $admin);
        $role = $this->envoyer('PATCH', '/api/roles/'.$role['id'], ['debut' => '2012-01-01', 'fin' => '2013-12-31'], $gestion);
        self::assertSame(['2012-01-01', '2013-12-31'], [substr($role['debut'], 0, 10), substr($role['fin'], 0, 10)]);
    }

    /** Tarifs saisis par l'administration, puis calcul des cotisations d'une personne. */
    public function testTarifsEtCalculDesCotisations(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $gestion = $this->jeton(['membres:gestion']);
        $mere = $this->association('JaXaJ MC');
        $bearn = $this->association('JaXaJ MC Béarn');
        $base = static::getContainer()->get(Connection::class);

        // Tarifs historiques : 50 € l'année jusqu'en 2014, puis 50 € le mois.
        $annuel = ['categorie' => '/api/categories/full_patch', 'periodicite' => 'annuelle', 'montant' => '50', 'debut' => '2009-01-01', 'fin' => '2014-12-31'];
        $this->envoyer('POST', '/api/tarifs', $annuel, $gestion);
        self::assertResponseStatusCodeSame(403);
        $this->envoyer('POST', '/api/tarifs', $annuel + ['decision' => 'AG de 2009'], $admin);
        self::assertResponseStatusCodeSame(201);
        $mensuel = $this->envoyer('POST', '/api/tarifs', ['periodicite' => 'mensuelle', 'debut' => '2015-01-01', 'fin' => '2025-12-31'] + $annuel, $admin);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/tarifs', ['periodicite' => 'mensuelle', 'debut' => '2025-06-01', 'fin' => null] + $annuel, $admin);
        self::assertResponseStatusCodeSame(409);  // chevauche le tarif mensuel en vigueur

        $id = $this->envoyer('POST', '/api/personnes', ['nom' => 'Harriet', 'prenom' => 'Luc'], $admin)['id'];
        $p = ['membre' => '/api/personnes/'.$id, 'categorie' => '/api/categories/full_patch'];
        $this->envoyer('POST', '/api/adhesions', $p + ['association' => '/api/organisations/'.$mere, 'debut' => '2013-10-17', 'fin' => '2025-12-31'], $admin);
        $this->envoyer('POST', '/api/adhesions', $p + ['association' => '/api/organisations/'.$bearn, 'debut' => '2026-01-01'], $admin);
        $moisCourant = (int) date('n') + 12 * ((int) date('Y') - 2026);  // 2026 et 2027 : 60 € le mois

        // Pas pour l'accueil ; l'aperçu n'enregistre rien.
        $this->envoyer('POST', '/api/personnes/'.$id.'/cotisations/calcul', ['simuler' => true], $this->jeton(['membres:accueil']));
        self::assertResponseStatusCodeSame(403);
        $apercu = $this->envoyer('POST', '/api/personnes/'.$id.'/cotisations/calcul', ['regleesJusquau' => '2025-12-31', 'simuler' => true], $admin);
        self::assertSame(2 + 132 + $moisCourant, $apercu['creees']);
        self::assertSame(134, $apercu['reglees']);
        self::assertSame(number_format(100 + 6600 + 60 * $moisCourant, 2, '.', ''), $apercu['total']);
        self::assertSame([], $this->lire('/api/personnes/'.$id.'/cotisations', $admin));

        $this->envoyer('POST', '/api/personnes/'.$id.'/cotisations/calcul', ['regleesJusquau' => '2025-12-31'], $admin);
        $etat = $this->lire('/api/personnes/'.$id.'/cotisations', $admin);
        self::assertCount(2 + 132 + $moisCourant, $etat);
        $annee2013 = array_values(array_filter($etat, fn ($c) => '2013-01-01' === $c['debut']))[0];
        self::assertSame(['2013-12-31', '50.00', true, true], [$annee2013['fin'], $annee2013['montant'], $annee2013['aJour'], $annee2013['historique']]);
        self::assertFalse($etat[0]['aJour']);  // le mois en cours reste à payer

        // Un vrai paiement est conservé quand on recalcule après avoir corrigé un tarif.
        $this->envoyer('POST', '/api/personnes/'.$id.'/paiement-mois', ['mois' => date('Y-m'), 'moyen' => 'especes'], $admin);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('PATCH', '/api/tarifs/'.$mensuel['id'], ['montant' => '55'], $admin);
        $recalcul = $this->envoyer('POST', '/api/personnes/'.$id.'/cotisations/calcul', ['regleesJusquau' => '2025-12-31'], $admin);
        self::assertSame(1, $recalcul['conservees']);
        $etat = $this->lire('/api/personnes/'.$id.'/cotisations', $admin);
        self::assertTrue($etat[0]['aJour']);
        self::assertFalse($etat[0]['calculee'] && $etat[0]['historique']);
        self::assertSame('55.00', array_values(array_filter($etat, fn ($c) => '2015-03-01' === $c['debut']))[0]['montant']);
        self::assertSame(134, (int) $base->fetchOne("select count(*) from adhesion.paiement where payeur_id = :p and reference = 'Historique reconstitué'", ['p' => $id]));

        // Sans tarif : signalé, rien de créé. Un tarif qui a servi ne se supprime pas.
        $vide = $this->envoyer('POST', '/api/personnes', ['nom' => 'Sans', 'prenom' => 'Tarif'], $admin)['id'];
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$vide, 'association' => '/api/organisations/'.$mere,
            'categorie' => '/api/categories/suiveur', 'debut' => '2016-01-01', 'fin' => '2016-03-31'], $admin);
        $r = $this->envoyer('POST', '/api/personnes/'.$vide.'/cotisations/calcul', [], $admin);
        self::assertSame([0, [['association' => $mere, 'categorie' => 'suiveur', 'debut' => '2016-01', 'fin' => '2016-03']]], [$r['creees'], $r['sans_tarif']]);
        $this->client->request('DELETE', '/api/tarifs/'.$mensuel['id'], server: $admin);
        self::assertResponseStatusCodeSame(409);
    }

    /** Productions : catégories de l'événementiel, adhérent exempté de cotisation. */
    public function testVoletEvenementielEtExemption(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $prod = $this->association('JaXaJ Productions');
        $id = $this->envoyer('POST', '/api/personnes', ['nom' => 'Larrieu', 'prenom' => 'Anne'], $admin)['id'];
        $base = ['membre' => '/api/personnes/'.$id, 'association' => '/api/organisations/'.$prod, 'debut' => '2022-04-01'];

        // Pas de full patch chez Productions, ni d'adhérent dans un chapitre.
        $this->envoyer('POST', '/api/adhesions', $base + ['categorie' => '/api/categories/full_patch'], $admin);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('POST', '/api/adhesions', ['association' => '/api/organisations/'.$this->association('JaXaJ MC Béarn'),
            'categorie' => '/api/categories/adherent'] + $base, $admin);
        self::assertResponseStatusCodeSame(422);

        // Adhérent exempté : une cotisation gratuite par an, avec le motif.
        $adhesion = $this->envoyer('POST', '/api/adhesions', $base + ['categorie' => '/api/categories/adherent', 'exemption' => 'Membre du bureau (statuts)'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('Membre du bureau (statuts)', $adhesion['exemption']);
        $r = $this->envoyer('POST', '/api/personnes/'.$id.'/cotisations/calcul', ['regleesJusquau' => '2025-12-31'], $admin);
        $annees = (int) date('Y') - 2022 + 1;
        self::assertSame([1, 1, 0, '0.00', []], [$r['creees'], $r['exemptees'], $r['reglees'], $r['total'], $r['sans_tarif']]);
        $etat = $this->lire('/api/personnes/'.$id.'/cotisations', $admin);
        self::assertCount(1, $etat);  // une seule ligne, sur toute la durée
        self::assertSame([true, true, 'Membre du bureau (statuts)', '2022-04-01', date('Y').'-12-31'],
            [$etat[0]['gratuite'], $etat[0]['aJour'], $etat[0]['motifGratuite'], $etat[0]['debut'], $etat[0]['fin']]);

        // La liste donne toutes les adhésions du mois, pas seulement la principale.
        $ligne = array_values(array_filter($this->lire('/api/liste', $admin)['personnes'], fn ($l) => $l['id'] === $id))[0];
        self::assertSame([['association' => $prod, 'categorie' => 'adherent']], $ligne['adhesions']);

        // Sans exemption : 20 € par an. Un artiste ne cotise pas, le public non plus (ponctuel).
        $this->envoyer('PATCH', '/api/adhesions/'.$adhesion['id'], ['exemption' => ''], $admin);
        $r = $this->envoyer('POST', '/api/personnes/'.$id.'/cotisations/calcul', [], $admin);
        self::assertSame(number_format(20 * $annees, 2, '.', ''), $r['total']);
        $artiste = $this->envoyer('POST', '/api/personnes', ['nom' => 'Les Rugissants'], $admin)['id'];
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$artiste, 'categorie' => '/api/categories/artiste'] + $base, $admin);
        self::assertResponseStatusCodeSame(201);
        $r = $this->envoyer('POST', '/api/personnes/'.$artiste.'/cotisations/calcul', [], $admin);
        self::assertSame([0, []], [$r['creees'], $r['sans_tarif']]);
    }

    /** Gestion d'une association : ses personnes seulement (anciens compris), avec leur détail. */
    public function testGestionLimiteeAUneAssociation(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $euskadi = $this->association('JaXaJ MC Euskadi');
        $prod = $this->association('JaXaJ Productions');
        $personne = fn (string $nom) => $this->envoyer('POST', '/api/personnes', ['nom' => $nom, 'telephone' => '0611223344'], $admin)['id'];
        $adherer = fn (string $p, string $asso, string $cat, string $debut, ?string $fin = null) => $this->envoyer('POST', '/api/adhesions',
            ['membre' => '/api/personnes/'.$p, 'association' => '/api/organisations/'.$asso, 'categorie' => '/api/categories/'.$cat, 'debut' => $debut, 'fin' => $fin], $admin);
        $ancien = $personne('Ancien-du-Bearn');
        $adherer($ancien, $bearn, 'full_patch', '2015-01-01', '2020-12-31');
        $adherer($ancien, $prod, 'adherent', '2022-01-01');
        $basque = $personne('Basque');
        $adherer($basque, $euskadi, 'full_patch', '2026-01-01');
        $sergent = $personne('Sergent');
        $this->envoyer('POST', '/api/roles', ['personne' => '/api/personnes/'.$sergent, 'organisation' => '/api/organisations/'.$bearn,
            'role' => 'sergent_armes', 'debut' => '2026-01-01'], $admin);
        foreach ([$ancien, $basque, $sergent] as $p) {
            $this->creeeHier($p);
        }

        $gestion = $this->jeton(['membres:gestion:'.$bearn]);
        $ids = array_column($this->lire('/api/liste', $gestion)['personnes'], 'id');
        self::assertContains($ancien, $ids);   // ancien du Béarn
        self::assertContains($sergent, $ids);  // rôle au Béarn, sans adhésion
        self::assertNotContains($basque, $ids);
        self::assertSame([$ancien], array_values(array_intersect([$ancien, $basque], array_column($this->lire('/api/personnes?q=a', $gestion), 'id'))));

        // Sa fiche, avec le détail ; de son historique, seulement le Béarn.
        self::assertSame('0611223344', $this->lire('/api/personnes/'.$ancien, $gestion)['telephone']);
        // Tout son historique, pour le vérifier avec elle (ici Productions), sans pouvoir y écrire.
        $historique = $this->lire('/api/adhesions?membre='.$ancien, $gestion);
        self::assertEqualsCanonicalizing(['full_patch', 'adherent'], array_map(fn ($a) => basename($a['categorie']), $historique));
        $prodAdh = array_values(array_filter($historique, fn ($a) => 'adherent' === basename($a['categorie'])))[0];
        $this->envoyer('PATCH', '/api/adhesions/'.$prodAdh['id'], ['debut' => '2022-02-01'], $gestion);
        self::assertResponseStatusCodeSame(403);
        $this->lire('/api/personnes/'.$ancien.'/acces', $gestion);
        self::assertResponseIsSuccessful();

        // Calcul des cotisations : seulement les adhésions du Béarn.
        $r = $this->envoyer('POST', '/api/personnes/'.$ancien.'/cotisations/calcul', ['simuler' => true], $gestion);
        self::assertResponseIsSuccessful();
        self::assertSame([], array_filter($r['sans_tarif'], fn ($t) => $t['association'] !== $bearn));

        // Doublon : il voit qu'une fiche existe ailleurs, sans la voir.
        $h = $this->lire('/api/homonymes?nom=basque', $gestion);
        self::assertSame([1, []], [$h['total'], $h['visibles']]);
        self::assertSame(1, $this->lire('/api/homonymes?nom=Ancien-du-Béarn', $gestion)['total']);

        // Une personne d'ailleurs : refusée partout.
        foreach (['', '/acces', '/cotisations'] as $suite) {
            $this->lire('/api/personnes/'.$basque.$suite, $gestion);
            self::assertResponseStatusCodeSame(403);
        }
        $this->envoyer('PATCH', '/api/personnes/'.$basque, ['nom' => 'X'], $gestion);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->lire('/api/adhesions?membre='.$basque, $gestion));

        // Nouvelle fiche : visible dès que l'adhésion au Béarn est posée.
        $nouveau = $this->envoyer('POST', '/api/personnes', ['nom' => 'Prospect'], $gestion)['id'];
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$nouveau, 'association' => '/api/organisations/'.$bearn,
            'categorie' => '/api/categories/suiveur', 'debut' => '2026-11-01'], $gestion);
        self::assertResponseStatusCodeSame(201);
        $this->lire('/api/personnes/'.$nouveau, $gestion);
        self::assertResponseIsSuccessful();

        // Avec l'accueil en plus : tout le monde, le détail du Béarn seulement (et des fiches du jour).
        $lesDeux = $this->jeton(['membres:gestion:'.$bearn, 'membres:accueil:'.$prod]);
        $fiche = $this->lire('/api/personnes/'.$basque, $lesDeux);
        self::assertArrayNotHasKey('telephone', $fiche);
        self::assertArrayNotHasKey('detail', $fiche);
        self::assertSame('0611223344', $this->lire('/api/personnes/'.$ancien, $lesDeux)['telephone']);
    }

    /** Club et événementiel se calculent chacun de leur côté : l'annuel de Productions ne couvre pas les mois d'un chapitre. */
    public function testCalculClubEtEvenementielIndependants(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $id = $this->envoyer('POST', '/api/personnes', ['nom' => 'Courtade'], $admin)['id'];
        $p = ['membre' => '/api/personnes/'.$id];
        $this->envoyer('POST', '/api/adhesions', $p + ['association' => '/api/organisations/'.$this->association('JaXaJ Productions'),
            'categorie' => '/api/categories/adherent', 'debut' => '2022-04-01', 'exemption' => 'Bureau (statuts)'], $admin);
        $this->envoyer('POST', '/api/adhesions', $p + ['association' => '/api/organisations/'.$this->association('JaXaJ MC Euskadi'),
            'categorie' => '/api/categories/full_patch', 'debut' => '2026-01-01'], $admin);
        $r = $this->envoyer('POST', '/api/personnes/'.$id.'/cotisations/calcul', [], $admin);
        $mois = (int) date('n') + 12 * ((int) date('Y') - 2026);
        self::assertSame([1 + $mois, 0], [$r['creees'], $r['conservees']]);
        self::assertSame(number_format(60 * $mois, 2, '.', ''), $r['total']);
    }

    /** Membre de plusieurs associations, ne cotise qu'à une : les autres exemptées ne bloquent rien. */
    public function testExemptionNeBloquePasLaCotisationAilleurs(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $id = $this->envoyer('POST', '/api/personnes', ['nom' => 'Courtade', 'prenom' => 'Greg'], $admin)['id'];
        $adherer = fn (string $asso, string $debut, ?string $exemption = null) => $this->envoyer('POST', '/api/adhesions',
            ['membre' => '/api/personnes/'.$id, 'association' => '/api/organisations/'.$this->association($asso),
             'categorie' => '/api/categories/full_patch', 'debut' => $debut, 'exemption' => $exemption], $admin);
        $adherer('JaXaJ MC', '2020-01-01', 'Cotise à Euskadi');      // ouverte, plus de tarif pour la mère
        $adherer('JaXaJ MC Béarn', '2026-02-01', 'Cotise à Euskadi');  // exemptée, plus récente qu'Euskadi
        $adherer('JaXaJ MC Euskadi', '2026-01-01');
        $r = $this->envoyer('POST', '/api/personnes/'.$id.'/cotisations/calcul', [], $admin);
        $mois = (int) date('n') + 12 * ((int) date('Y') - 2026);
        self::assertSame(number_format(60 * $mois, 2, '.', ''), $r['total']);  // Euskadi, chaque mois
        self::assertSame([2 + $mois, 2, []], [$r['creees'], $r['exemptees'], $r['sans_tarif']]);  // + une ligne gratuite par exemption

        // Dans la liste, l'état du mois est celui d'Euskadi, où il paie, pas celui du Béarn exempté.
        $ligne = array_values(array_filter($this->lire('/api/liste', $admin)['personnes'], fn ($l) => $l['id'] === $id))[0];
        self::assertSame('2020-01-01', $ligne['premier_full_patch']);  // premier passage, toutes associations
        self::assertSame([$this->association('JaXaJ MC Euskadi'), 'a_payer'], [$ligne['association'], $ligne['mois']['statut']]);
    }

    /** Complétude : ce qu'on attend d'un membre du club, moins d'une personne du public. */
    public function testCompletudeDesFiches(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $completude = fn (string $id) => $this->lire('/api/personnes/'.$id.'/completude', $admin);

        $public = $this->envoyer('POST', '/api/personnes', ['nom' => 'Spectateur'], $admin)['id'];
        self::assertSame(['manquants' => ['prenom', 'email', 'adhesion'], 'total' => 4], $completude($public));
        $this->envoyer('PATCH', '/api/personnes/'.$public, ['prenom' => 'Léa', 'email' => 'lea@example.org'], $admin);
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$public, 'association' => '/api/organisations/'.$this->association('JaXaJ Productions'),
            'categorie' => '/api/categories/public', 'debut' => '2026-11-01'], $admin);
        self::assertSame(['manquants' => [], 'total' => 4], $completude($public));

        $membre = $this->envoyer('POST', '/api/personnes', ['nom' => 'Motard', 'prenom' => 'Paul', 'telephone' => '0600000000'], $admin)['id'];
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$membre, 'association' => '/api/organisations/'.$this->association('JaXaJ MC Béarn'),
            'categorie' => '/api/categories/full_patch', 'debut' => '2026-01-01'], $admin);
        self::assertSame(['manquants' => ['naissance', 'email', 'adresse', 'cotisations'], 'total' => 8], $completude($membre));
        $ligne = array_values(array_filter($this->lire('/api/liste', $admin)['personnes'], fn ($l) => $l['id'] === $membre))[0];
        self::assertSame($completude($membre), $ligne['completude']);
        self::assertSame('personne', $ligne['type']);

        // Un groupe : nom, e-mail, téléphone, adhésion. Un club : nom, e-mail, adresse, adhésion.
        $groupe = $this->envoyer('POST', '/api/personnes', ['nom' => 'Les Rugissants', 'type' => 'artiste', 'email' => 'groupe@example.org'], $admin)['id'];
        self::assertSame(['manquants' => ['telephone', 'adhesion'], 'total' => 4], $completude($groupe));
        $club = $this->envoyer('POST', '/api/personnes', ['nom' => 'MC des Gaves', 'type' => 'structure'], $admin)['id'];
        self::assertSame(['manquants' => ['email', 'adresse', 'soustype', 'adhesion'], 'total' => 5], $completude($club));
        $this->envoyer('POST', '/api/personnes', ['nom' => 'X', 'type' => 'robot'], $admin);
        self::assertResponseStatusCodeSame(422);

        // Un club qui n'existe plus : statut « disparu », toujours dans la liste (l'interface le met à part).
        $fin = $this->envoyer('PATCH', '/api/personnes/'.$club, ['statut' => 'disparu', 'disparuLe' => '2019-06-30'], $admin);
        self::assertSame(['disparu', '2019-06-30'], [$fin['statut'], substr($fin['disparuLe'], 0, 10)]);
        $ligne = array_values(array_filter($this->lire('/api/liste', $admin)['personnes'], fn ($l) => $l['id'] === $club))[0];
        self::assertSame(['disparu', '2019-06-30'], [$ligne['statut'], $ligne['disparu_le']]);
        $actif = $this->envoyer('PATCH', '/api/personnes/'.$club, ['statut' => 'actif'], $admin);
        self::assertSame('actif', $actif['statut']);
        self::assertArrayNotHasKey('disparuLe', $actif);  // la date s'efface
    }

    /** Capacités données une par une, mission après mission : inscription, historique, trésorerie. */
    public function testCapacitesParMission(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $inscription = $this->jeton(['membres:inscription:'.$bearn]);
        $historique = $this->jeton(['membres:historique:'.$bearn]);
        $tresorerie = $this->jeton(['membres:tresorerie:'.$bearn]);

        // Inscription : une fiche et son adhésion support ; pas de correction, pas d'encaissement.
        $id = $this->envoyer('POST', '/api/personnes', ['nom' => 'Nouveau', 'prenom' => 'Support'], $inscription)['id'];
        $adhesion = $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$id, 'association' => '/api/organisations/'.$bearn,
            'categorie' => '/api/categories/support', 'debut' => '2026-11-01'], $inscription);
        self::assertResponseStatusCodeSame(201);
        self::assertTrue($this->lire('/api/personnes/'.$id, $inscription)['detail']);  // il voit sa fiche, en détail
        $this->envoyer('PATCH', '/api/adhesions/'.$adhesion['id'], ['debut' => '2026-10-01'], $inscription);
        self::assertResponseStatusCodeSame(403);
        $this->envoyer('POST', '/api/personnes/'.$id.'/paiement-mois', ['mois' => '2026-11', 'moyen' => 'especes'], $inscription);
        self::assertResponseStatusCodeSame(403);

        // Historique : corriger les dates, un rôle, calculer ; pas de nouvelle adhésion ni d'encaissement.
        $this->envoyer('PATCH', '/api/adhesions/'.$adhesion['id'], ['debut' => '2026-10-01'], $historique);
        self::assertResponseIsSuccessful();
        $this->envoyer('POST', '/api/roles', ['personne' => '/api/personnes/'.$id, 'organisation' => '/api/organisations/'.$bearn,
            'role' => 'representant', 'debut' => '2026-10-01'], $historique);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/personnes/'.$id.'/cotisations/calcul', ['simuler' => true], $historique);
        self::assertResponseIsSuccessful();
        $this->envoyer('POST', '/api/personnes/'.$id.'/cotisations/calcul', ['simuler' => true], $tresorerie);
        self::assertResponseStatusCodeSame(403);
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$id, 'association' => '/api/organisations/'.$bearn,
            'categorie' => '/api/categories/suiveur', 'debut' => '2027-01-01'], $historique);
        self::assertResponseStatusCodeSame(403);

        // Trésorerie : encaisser le mois.
        $this->envoyer('POST', '/api/personnes/'.$id.'/paiement-mois', ['mois' => '2026-11', 'moyen' => 'especes'], $tresorerie);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/personnes/'.$id.'/paiement-mois', ['mois' => '2026-11', 'moyen' => 'especes'], $historique);
        self::assertResponseStatusCodeSame(403);
    }

    /** Doublons : détection (nom, e-mail, téléphone), « pas un doublon », fusion. */
    public function testDoublons(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $groupeDe = fn (string $id) => array_values(array_filter($this->lire('/api/doublons', $admin), fn ($g) => in_array($id, array_column($g['fiches'], 'id'), true)))[0] ?? null;

        $a = $this->envoyer('POST', '/api/personnes', ['nom' => 'Meslier', 'prenom' => 'David', 'telephone' => '0611111111'], $admin)['id'];
        $b = $this->envoyer('POST', '/api/personnes', ['nom' => 'MESLIER', 'prenom' => 'david', 'dateNaissance' => '1968-03-26', 'email' => 'd@example.org'], $admin)['id'];
        $c = $this->envoyer('POST', '/api/personnes', ['nom' => 'Autre', 'email' => 'D@example.org'], $admin)['id'];  // même e-mail que b
        $groupe = $groupeDe($a);
        self::assertEqualsCanonicalizing([$a, $b, $c], array_column($groupe['fiches'], 'id'));
        self::assertEqualsCanonicalizing(['nom', 'email'], $groupe['raisons']);
        $this->lire('/api/doublons', $this->jeton(['membres:gestion']));
        self::assertResponseStatusCodeSame(403);

        // c n'est pas un doublon de b (même e-mail partagé) : écarté.
        $this->envoyer('POST', '/api/doublons/ecarter', ['ids' => [$b, $c]], $admin);
        self::assertResponseStatusCodeSame(204);
        self::assertEqualsCanonicalizing([$a, $b], array_column($groupeDe($a)['fiches'], 'id'));

        // Fusion de b dans a : adhésions, rôles, coordonnées et champs manquants passent à a.
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$b, 'association' => '/api/organisations/'.$bearn,
            'categorie' => '/api/categories/full_patch', 'debut' => '2015-01-01'], $admin);
        $this->envoyer('POST', '/api/roles', ['personne' => '/api/personnes/'.$b, 'organisation' => '/api/organisations/'.$bearn,
            'role' => 'representant', 'debut' => '2015-01-01'], $admin);
        $this->envoyer('POST', '/api/personnes/'.$a.'/fusion', ['absorber' => $b], $admin);
        self::assertResponseIsSuccessful();
        $fiche = $this->lire('/api/personnes/'.$a, $admin);
        self::assertSame(['0611111111', 'd@example.org', '1968-03-26'], [$fiche['telephone'], $fiche['email'], substr($fiche['dateNaissance'], 0, 10)]);
        self::assertCount(1, $this->lire('/api/adhesions?membre='.$a, $admin));
        self::assertCount(1, $this->lire('/api/roles?personne='.$a, $admin));
        $this->lire('/api/personnes/'.$b, $admin);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($groupeDe($a));

        // Même adhésion saisie deux fois, avec ses cotisations : réunie, cotisations sans double, paiements gardés.
        $prod = $this->association('JaXaJ Productions');
        $base = static::getContainer()->get(Connection::class);
        $e = $this->envoyer('POST', '/api/personnes', ['nom' => 'Public', 'prenom' => 'Paul'], $admin)['id'];
        $f = $this->envoyer('POST', '/api/personnes', ['nom' => 'Public', 'prenom' => 'Paul'], $admin)['id'];
        $adh = fn (string $p, string $debut, string $fin) => $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$p,
            'association' => '/api/organisations/'.$prod, 'categorie' => '/api/categories/public', 'debut' => $debut, 'fin' => $fin], $admin)['id'];
        $cot = fn (string $adhesion, string $debut) => $this->envoyer('POST', '/api/cotisations', ['adhesion' => '/api/adhesions/'.$adhesion,
            'debut' => $debut, 'fin' => substr($debut, 0, 4).'-12-31', 'montant' => '20.00'], $admin)['id'];
        $payer = fn (string $cotisation, string $personne) => $base->executeStatement(
            "with p as (insert into adhesion.paiement (payeur_id, encaisse_par, montant, moyen) values (:p, :o, 20, 'autre') returning id)
             insert into adhesion.reglement (paiement_id, cotisation_id, montant) select id, :c, 20 from p", ['p' => $personne, 'o' => $prod, 'c' => $cotisation]);
        $ae = $adh($e, '2012-01-01', '2014-12-31');
        $af = $adh($f, '2013-01-01', '2016-12-31');
        $payer($cot($ae, '2013-01-01'), $e);
        $payer($cot($af, '2013-01-01'), $f);  // la même année, saisie deux fois
        $payer($cot($af, '2015-01-01'), $f);
        $this->envoyer('POST', '/api/personnes/'.$e.'/fusion', ['absorber' => $f], $admin);
        self::assertResponseIsSuccessful();
        $adhesions = $this->lire('/api/adhesions?membre='.$e, $admin);
        self::assertSame([['2012-01-01', '2016-12-31']], array_map(fn ($x) => [substr($x['debut'], 0, 10), substr($x['fin'], 0, 10)], $adhesions));
        $etat = $this->lire('/api/personnes/'.$e.'/cotisations', $admin);
        self::assertSame([['2015-01-01', '20.00'], ['2013-01-01', '40.00']], array_map(fn ($c) => [$c['debut'], $c['regle']], $etat));

        // Niveaux différents sur les mêmes dates : refusée, rien n'est changé.
        $d = $this->envoyer('POST', '/api/personnes', ['nom' => 'Meslier', 'prenom' => 'David'], $admin)['id'];
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$d, 'association' => '/api/organisations/'.$bearn,
            'categorie' => '/api/categories/suiveur', 'debut' => '2016-01-01'], $admin);
        $refus = $this->envoyer('POST', '/api/personnes/'.$a.'/fusion', ['absorber' => $d], $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('niveaux différents (Full patch et Suiveur)', $refus['detail']);
        $this->lire('/api/personnes/'.$d, $admin);
        self::assertResponseIsSuccessful();
    }

    /** Tarifs par type de fiche : clubs et associations gratuits (tarif à 0 €), règle qui évolue dans le temps. */
    public function testTarifsParTypeDeFiche(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $prod = $this->association('JaXaJ Productions');
        $personne = fn (string $nom, string $type) => $this->envoyer('POST', '/api/personnes', ['nom' => $nom, 'type' => $type], $admin)['id'];
        $adherer = fn (string $p, string $categorie) => $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$p,
            'association' => '/api/organisations/'.$prod, 'categorie' => '/api/categories/'.$categorie, 'debut' => '2022-04-01'], $admin);
        $annees = (int) date('Y') - 2022 + 1;
        $calcul = fn (string $p) => $this->envoyer('POST', '/api/personnes/'.$p.'/cotisations/calcul', [], $admin);

        // Livré avec la base : un club ou une association adhérent ne paie pas ; une personne, 20 € par an.
        $club = $personne('MC des Gaves', 'structure');
        $moi = $personne('Quidam', 'personne');
        $adherer($club, 'adherent');
        $adherer($moi, 'adherent');
        $ligne = fn (string $p) => array_values(array_filter($this->lire('/api/liste', $admin)['personnes'], fn ($l) => $l['id'] === $p))[0];
        self::assertSame(['gratuit', 'sans_tarif'], [$ligne($club)['mois']['statut'], $ligne($moi)['mois']['statut']]);  // la personne : tarif annuel seulement
        $r = $calcul($club);
        self::assertSame([1, '0.00', []], [$r['creees'], $r['total'], $r['sans_tarif']]);  // une seule ligne gratuite
        $etat = $this->lire('/api/personnes/'.$club.'/cotisations', $admin);
        self::assertCount(1, $etat);
        self::assertSame([true, '2022-04-01', date('Y').'-12-31'], [$etat[0]['gratuite'], $etat[0]['debut'], $etat[0]['fin']]);
        self::assertSame(number_format(20 * $annees, 2, '.', ''), $calcul($moi)['total']);

        // La règle évolue : gratuit jusqu'en 2024, 50 € par an ensuite (écran Tarifs).
        $gratuit = array_values(array_filter($this->lire('/api/tarifs', $admin), fn ($t) => 'structure' === $t['typeFiche'] && str_ends_with($t['categorie'], '/adherent')))[0];
        $this->envoyer('PATCH', '/api/tarifs/'.$gratuit['id'], ['fin' => '2024-12-31'], $admin);
        self::assertResponseIsSuccessful();
        $this->envoyer('POST', '/api/tarifs', ['categorie' => '/api/categories/adherent', 'typeFiche' => 'structure', 'periodicite' => 'annuelle',
            'montant' => '50', 'debut' => '2025-01-01', 'decision' => 'AG de janvier 2025'], $admin);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/tarifs', ['categorie' => '/api/categories/adherent', 'typeFiche' => 'structure', 'periodicite' => 'annuelle',
            'montant' => '10', 'debut' => '2025-06-01'], $admin);
        self::assertResponseStatusCodeSame(409);  // chevauche : même type, même période
        $r = $calcul($club);
        self::assertSame(number_format(50 * ((int) date('Y') - 2025 + 1), 2, '.', ''), $r['total']);
        $etat = $this->lire('/api/personnes/'.$club.'/cotisations', $admin);
        self::assertSame([true, '2022-04-01', '2024-12-31'], [end($etat)['gratuite'], end($etat)['debut'], end($etat)['fin']]);
        self::assertSame(1 + (int) date('Y') - 2025 + 1, count($etat));

        // Un tarif sans type reste celui de tous : un artiste adhérent paie 200 €, un groupe aussi.
        $groupe = $personne('Les Rugissants', 'artiste');
        $adherer($groupe, 'artiste_adherent');
        self::assertSame(number_format(200 * $annees, 2, '.', ''), $calcul($groupe)['total']);
    }

    /** Clubs et associations : sous-type, « dépend de » en arbre sans boucle. */
    public function testArbreDesStructures(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $structure = fn (string $nom, array $plus = []) => $this->envoyer('POST', '/api/personnes', ['nom' => $nom, 'type' => 'structure'] + $plus, $admin);

        // Un MC dépend d'un chapitre JaXaJ ; une association d'un MC.
        $mc = $structure('MC des Gaves', ['sousType' => 'club_moto', 'dependDe' => $bearn]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([$bearn, 'club_moto'], [$mc['dependDe'], $mc['sousType']]);
        $asso = $structure('Les Amis de la Route', ['sousType' => 'association', 'dependDe' => $mc['id']]);
        self::assertResponseStatusCodeSame(201);

        // Refusés : elle-même, une boucle, une personne physique, un identifiant inconnu, un sous-type inconnu.
        $this->envoyer('PATCH', '/api/personnes/'.$mc['id'], ['dependDe' => $mc['id']], $admin);
        self::assertResponseStatusCodeSame(422);
        $boucle = $this->envoyer('PATCH', '/api/personnes/'.$mc['id'], ['dependDe' => $asso['id']], $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('boucle', $boucle['detail']);
        $physique = $this->envoyer('POST', '/api/personnes', ['nom' => 'Quidam'], $admin)['id'];
        $this->envoyer('PATCH', '/api/personnes/'.$asso['id'], ['dependDe' => $physique], $admin);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('PATCH', '/api/personnes/'.$asso['id'], ['dependDe' => '0190f1d2-0000-7000-8000-00000000dead'], $admin);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('PATCH', '/api/personnes/'.$asso['id'], ['sousType' => 'robot'], $admin);
        self::assertResponseStatusCodeSame(422);

        // L'arbre est lisible : organisations et fiches, avec leur parent.
        $arbre = array_column($this->lire('/api/structures', $admin), null, 'id');
        self::assertSame([$mc['id'], 'fiche'], [$arbre[$asso['id']]['dependDe'], $arbre[$asso['id']]['origine']]);
        self::assertSame('organisation', $arbre[$bearn]['origine']);
        $liste = array_values(array_filter($this->lire('/api/liste', $admin)['personnes'], fn ($l) => $l['id'] === $asso['id']))[0];
        self::assertSame(['association', $mc['id']], [$liste['sous_type'], $liste['depend_de']]);

        // Complétude : le sous-type compte pour une structure.
        $sans = $structure('MC Sans Type')['id'];
        self::assertContains('soustype', $this->lire('/api/personnes/'.$sans.'/completude', $admin)['manquants']);
        self::assertNotContains('soustype', $this->lire('/api/personnes/'.$mc['id'].'/completude', $admin)['manquants']);

        // Une fiche qui n'est plus une structure perd son sous-type et son « dépend de ».
        $fiche = $this->envoyer('PATCH', '/api/personnes/'.$asso['id'], ['type' => 'artiste'], $admin);
        self::assertArrayNotHasKey('dependDe', $fiche);
        self::assertArrayNotHasKey('sousType', $fiche);

        // Fusion de doublons : les fiches qui dépendaient de l'absorbée dépendent de la gardée.
        $gardee = $structure('MC des Gaves', ['sousType' => 'club_moto'])['id'];
        $fille = $structure('Moto Loisirs', ['dependDe' => $mc['id']])['id'];
        $this->envoyer('POST', '/api/personnes/'.$gardee.'/fusion', ['absorber' => $mc['id']], $admin);
        self::assertResponseIsSuccessful();
        $arbre = array_column($this->lire('/api/structures', $admin), null, 'id');
        self::assertSame($gardee, $arbre[$fille]['dependDe']);
        self::assertSame($bearn, $arbre[$gardee]['dependDe']);  // la gardée hérite du parent de l'absorbée
    }

    /** Lien famille : de la famille d'un membre ; visible avec le détail, nom masqué hors périmètre. */
    public function testLienFamille(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $euskadi = $this->association('JaXaJ MC Euskadi');
        $personne = fn (string $nom) => $this->envoyer('POST', '/api/personnes', ['nom' => $nom, 'prenom' => 'Test'], $admin)['id'];
        $adherer = fn (string $p, string $asso) => $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$p,
            'association' => '/api/organisations/'.$asso, 'categorie' => '/api/categories/full_patch', 'debut' => '2020-01-01'], $admin);
        $membre = $personne('Membre');
        $conjointe = $personne('Conjointe');
        $adherer($membre, $bearn);

        $lien = $this->envoyer('POST', '/api/liens-famille', ['personne' => $conjointe, 'membre' => $membre, 'nature' => 'conjointe'], $admin);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/liens-famille', ['personne' => $conjointe, 'membre' => $membre], $admin);
        self::assertResponseStatusCodeSame(409);
        $this->envoyer('POST', '/api/liens-famille', ['personne' => $membre, 'membre' => $membre], $admin);
        self::assertResponseStatusCodeSame(422);
        $groupe = $this->envoyer('POST', '/api/personnes', ['nom' => 'Les Rugissants', 'type' => 'artiste'], $admin)['id'];
        $this->envoyer('POST', '/api/liens-famille', ['personne' => $groupe, 'membre' => $membre], $admin);
        self::assertResponseStatusCodeSame(422);  // deux fiches de personnes

        // Des deux côtés.
        $deLaConjointe = $this->lire('/api/personnes/'.$conjointe.'/famille', $admin);
        self::assertSame([$membre, 'conjointe'], [$deLaConjointe['familleDe'][0]['personne'], $deLaConjointe['familleDe'][0]['nature']]);
        self::assertSame([$conjointe], array_column($this->lire('/api/personnes/'.$membre.'/famille', $admin)['famille'], 'personne'));

        // Une gestion du Béarn voit le membre, pas la conjointe (sans adhésion) : elle crée le lien depuis le membre,
        // mais ne voit pas le nom d'une personne hors de son périmètre.
        $gestion = $this->jeton(['membres:gestion:'.$bearn]);
        $this->lire('/api/personnes/'.$conjointe.'/famille', $gestion);
        self::assertResponseStatusCodeSame(403);
        $vue = $this->lire('/api/personnes/'.$membre.'/famille', $gestion)['famille'][0];
        self::assertSame([$conjointe, null], [$vue['personne'], $vue['nom']]);
        $basque = $personne('Basque');
        $adherer($basque, $euskadi);
        $this->envoyer('POST', '/api/liens-famille', ['personne' => $basque, 'membre' => $membre], $gestion);
        self::assertResponseStatusCodeSame(403);  // elle ne voit pas le Basque

        // Fusion : les liens suivent la fiche gardée.
        $doublon = $personne('Conjointe');
        $this->envoyer('POST', '/api/liens-famille', ['personne' => $doublon, 'membre' => $membre], $admin);
        $this->envoyer('POST', '/api/personnes/'.$conjointe.'/fusion', ['absorber' => $doublon], $admin);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->lire('/api/personnes/'.$membre.'/famille', $admin)['famille']);

        $this->client->request('DELETE', '/api/liens-famille/'.$lien['id'], server: $admin);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->lire('/api/personnes/'.$membre.'/famille', $admin)['famille']);
    }

    /** Couleurs d'organisateur : une principale, des bandes, un texte ; administration seulement. */
    public function testCouleursDesStructures(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $club = $this->envoyer('POST', '/api/personnes', ['nom' => 'MC des Gaves', 'type' => 'structure', 'sousType' => 'club_moto'], $admin)['id'];
        $couleurs = fn (string $id) => array_values(array_filter($this->lire('/api/structures', $admin), fn ($s) => $s['id'] === $id))[0];

        // Les trois organisations de départ ont leurs couleurs.
        self::assertSame(['#FFD700', '#FF0000', '#0000FF'], $couleurs($bearn)['couleurs']);
        self::assertSame('#000000', $couleurs($bearn)['couleurTexte']);
        self::assertSame([], $couleurs($club)['couleurs']);

        $this->envoyer('PUT', '/api/structures/'.$club.'/couleurs', ['couleurs' => ['#ffd700', '#0000ff'], 'texte' => '#000000'], $admin);
        self::assertResponseIsSuccessful();
        self::assertSame([['#FFD700', '#0000FF'], '#000000'], [$couleurs($club)['couleurs'], $couleurs($club)['couleurTexte']]);
        $this->envoyer('PUT', '/api/structures/'.$bearn.'/couleurs', ['couleurs' => ['#123456'], 'texte' => null], $admin);
        self::assertSame(['#123456'], $couleurs($bearn)['couleurs']);
        // Un liseré facultatif : les Hells Angels, fond blanc, texte et liseré rouges.
        $this->envoyer('PUT', '/api/structures/'.$club.'/couleurs', ['couleurs' => ['#ffffff'], 'texte' => '#ff0000', 'liseret' => '#ff0000'], $admin);
        self::assertSame([['#FFFFFF'], '#FF0000', '#FF0000'], [$couleurs($club)['couleurs'], $couleurs($club)['couleurTexte'], $couleurs($club)['couleurLiseret']]);
        $this->envoyer('PUT', '/api/structures/'.$club.'/couleurs', ['couleurs' => ['#FFFFFF']], $admin);
        self::assertNull($couleurs($club)['couleurLiseret']);

        // Refusés : format, nombre, droits, fiche qui n'est pas une structure.
        foreach ([['couleurs' => ['jaune']], ['couleurs' => ['#FFD700', '#FF0000', '#0000FF', '#00FF00', '#FFFFFF']], ['couleurs' => 'rouge'], ['couleurs' => ['#FFD700'], 'texte' => 'noir'], ['couleurs' => ['#FFD700'], 'liseret' => 'rouge']] as $mauvais) {
            $this->envoyer('PUT', '/api/structures/'.$club.'/couleurs', $mauvais, $admin);
            self::assertResponseStatusCodeSame(400);
        }
        $gestion = $this->jeton(['membres:gestion:'.$bearn]);
        $this->envoyer('PUT', '/api/structures/'.$club.'/couleurs', ['couleurs' => ['#FFD700']], $gestion);
        self::assertResponseStatusCodeSame(403);
        $personne = $this->envoyer('POST', '/api/personnes', ['nom' => 'Dupont'], $admin)['id'];
        $this->envoyer('PUT', '/api/structures/'.$personne.'/couleurs', ['couleurs' => ['#FFD700']], $admin);
        self::assertResponseStatusCodeSame(404);

        // Une liste vide retire les couleurs, et le texte avec.
        $this->envoyer('PUT', '/api/structures/'.$club.'/couleurs', ['couleurs' => [], 'texte' => '#000000'], $admin);
        self::assertSame([[], null], [$couleurs($club)['couleurs'], $couleurs($club)['couleurTexte']]);
        $this->envoyer('PUT', '/api/structures/'.$club.'/couleurs', ['couleurs' => ['#FFFFFF'], 'liseret' => '#FF0000'], $admin);
        $this->envoyer('PUT', '/api/structures/'.$club.'/couleurs', ['couleurs' => [], 'liseret' => '#FF0000'], $admin);
        self::assertNull($couleurs($club)['couleurLiseret']);   // pas de couleur, pas de liseré
    }

    /**
     * Changement de niveau en cours de mois (Observateur jusqu'au 20, Full patch depuis le 21) : le mois de passage ne se cotise
     * qu'une fois, que ce soit par le calcul ou par « Payé ce mois-ci » ; la cotisation du mois **précédent** manque tant que
     * rien n'est calculé, et la complétude le dit.
     */
    public function testMoisDePassageNeCotisePasDeuxFois(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $base = static::getContainer()->get(Connection::class);
        $ce = new \DateTimeImmutable('first day of this month');
        $precedent = $ce->modify('-1 month');
        $personne = $this->envoyer('POST', '/api/personnes', ['nom' => 'Passage', 'prenom' => 'Niveau'], $admin)['id'];
        $adhesion = fn (string $categorie, string $debut, ?string $fin) => $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$personne,
            'association' => '/api/organisations/'.$bearn, 'categorie' => '/api/categories/'.$categorie, 'debut' => $debut] + ($fin ? ['fin' => $fin] : []), $admin);
        $adhesion('observateur', $ce->modify('-3 months')->format('Y-m-d'), $precedent->modify('+19 days')->format('Y-m-d'));
        $adhesion('full_patch', $precedent->modify('+20 days')->format('Y-m-d'), null);
        $manquants = fn () => $this->lire('/api/personnes/'.$personne.'/completude', $admin)['manquants'];
        $moisPrecedent = fn () => (int) $base->fetchOne('select count(*) from adhesion.cotisation c join adhesion.adhesion a on a.id = c.adhesion_id
            where a.membre_id = :m and c.periode @> cast(:d as date) and not c.gratuite', ['m' => $personne, 'd' => $precedent->format('Y-m-d')]);

        // Rien n'est calculé : la cotisation du mois manque, et la complétude le dit.
        self::assertContains('cotisations', $manquants());
        // Calcul : un seul mois de passage (au titre de l'Observateur), plus le mois en cours au titre du Full patch ; la complétude s'éteint.
        $this->envoyer('POST', '/api/personnes/'.$personne.'/cotisations/calcul', [], $admin);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $moisPrecedent());
        self::assertNotContains('cotisations', $manquants());
        // Le mois en cours n'est pas exigé : sa cotisation n'existe qu'une fois payée ou calculée, sinon tout le monde serait
        // « incomplet » dès le 1er du mois.
        $base->executeStatement('delete from adhesion.cotisation c using adhesion.adhesion a where a.id = c.adhesion_id and a.membre_id = :m
            and c.periode @> cast(:d as date)', ['m' => $personne, 'd' => $ce->format('Y-m-d')]);
        self::assertNotContains('cotisations', $manquants());
        $this->envoyer('POST', '/api/personnes/'.$personne.'/cotisations/calcul', [], $admin);   // on remet le mois en cours

        // « Payé ce mois-ci » pour le mois de passage : c'est la cotisation existante qui est réglée, rien n'est dupliqué.
        $ligne = $this->envoyer('POST', '/api/personnes/'.$personne.'/paiement-mois', ['mois' => $precedent->format('Y-m'), 'moyen' => 'especes'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('paye', $ligne['mois']['statut']);
        self::assertSame(1, $moisPrecedent());
        $this->envoyer('POST', '/api/personnes/'.$personne.'/paiement-mois', ['mois' => $precedent->format('Y-m'), 'moyen' => 'especes'], $admin);
        self::assertResponseStatusCodeSame(422);   // déjà réglée, pas de second paiement
        self::assertSame(1, (int) $base->fetchOne('select count(*) from adhesion.paiement where payeur_id = :m and moyen = \'especes\'', ['m' => $personne]));

        // Le mois est vu comme payé dans la liste, pas à payer sous l'autre adhésion.
        $liste = $this->lire('/api/liste?mois='.$precedent->format('Y-m'), $admin);
        $ligne = array_values(array_filter($liste['personnes'], fn ($p) => $p['id'] === $personne))[0];
        self::assertSame('paye', $ligne['mois']['statut']);

        // Même chose quand « Payé ce mois-ci » vient avant le calcul : une seule cotisation pour le mois de passage.
        $autre = $this->envoyer('POST', '/api/personnes', ['nom' => 'Passage', 'prenom' => 'Avant'], $admin)['id'];
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$autre, 'association' => '/api/organisations/'.$bearn,
            'categorie' => '/api/categories/observateur', 'debut' => $ce->modify('-3 months')->format('Y-m-d'), 'fin' => $precedent->modify('+19 days')->format('Y-m-d')], $admin);
        $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$autre, 'association' => '/api/organisations/'.$bearn,
            'categorie' => '/api/categories/full_patch', 'debut' => $precedent->modify('+20 days')->format('Y-m-d')], $admin);
        $this->envoyer('POST', '/api/personnes/'.$autre.'/cotisations/calcul', [], $admin);
        $this->envoyer('POST', '/api/personnes/'.$autre.'/paiement-mois', ['mois' => $precedent->format('Y-m'), 'moyen' => 'especes'], $admin);
        self::assertSame(1, (int) $base->fetchOne('select count(*) from adhesion.cotisation c join adhesion.adhesion a on a.id = c.adhesion_id
            where a.membre_id = :m and c.periode @> cast(:d as date) and not c.gratuite', ['m' => $autre, 'd' => $precedent->format('Y-m-d')]));
    }

    /** Recalcul après un changement de niveau : « conserver » garde comme réglé ce qui l'était (historique reconstitué). */
    public function testRecalculApresChangementDeNiveau(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $base = static::getContainer()->get(Connection::class);
        $ce = new \DateTimeImmutable('first day of this month');
        $personne = $this->envoyer('POST', '/api/personnes', ['nom' => 'Recalcul', 'prenom' => 'Auto'], $admin)['id'];
        $adhesion = $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$personne, 'association' => '/api/organisations/'.$bearn,
            'categorie' => '/api/categories/observateur', 'debut' => $ce->modify('-4 months')->format('Y-m-d')], $admin)['id'];
        $reglees = fn () => (int) $base->fetchOne('select count(*) from adhesion.cotisation_etat where membre_id = :m and a_jour and not gratuite', ['m' => $personne]);
        $total = fn () => (int) $base->fetchOne('select count(*) from adhesion.cotisation where adhesion_id in (select id from adhesion.adhesion where membre_id = :m)', ['m' => $personne]);

        // Premier calcul : l'historique jusqu'à la fin du mois dernier est considéré comme réglé.
        $finPrecedent = $ce->modify('-1 day')->format('Y-m-d');
        $this->envoyer('POST', '/api/personnes/'.$personne.'/cotisations/calcul', ['regleesJusquau' => $finPrecedent], $admin);
        $avant = $reglees();
        self::assertGreaterThanOrEqual(4, $avant);

        // Changement de niveau le 1er du mois en cours, puis recalcul « conserver » : le réglé reste réglé, le mois en cours apparaît.
        $this->envoyer('POST', '/api/adhesions/'.$adhesion.'/changement', ['categorie' => 'full_patch', 'date' => $ce->format('Y-m-d')], $admin);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/personnes/'.$personne.'/cotisations/calcul', ['conserver' => true], $admin);
        self::assertResponseIsSuccessful();
        self::assertSame($avant, $reglees());
        self::assertSame($avant + 1, $total());   // le mois en cours, dû
        // Sans « conserver », le recalcul remet tout à payer : c'est pourquoi l'automatique le demande.
        $this->envoyer('POST', '/api/personnes/'.$personne.'/cotisations/calcul', [], $admin);
        self::assertSame(0, $reglees());
    }

    /** Un club ou une association venu(e) : trace de sa venue sans cotisation ; l'accueil peut l'enregistrer. */
    public function testClubInvite(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $productions = $this->association('JaXaJ Productions');
        $accueil = $this->jeton(['membres:accueil:'.$productions]);
        $club = $this->envoyer('POST', '/api/personnes', ['nom' => 'MC Invité', 'type' => 'structure', 'sousType' => 'club_moto'], $admin)['id'];
        $base = static::getContainer()->get(Connection::class);

        $adhesion = fn (string $categorie, string $association) => ['membre' => '/api/personnes/'.$club, 'association' => '/api/organisations/'.$association,
            'categorie' => '/api/categories/'.$categorie, 'debut' => '2027-03-13', 'fin' => '2027-03-13'];
        $this->envoyer('POST', '/api/adhesions', $adhesion('invite_evenement', $productions), $accueil);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/adhesions', $adhesion('full_patch', $productions), $accueil);
        self::assertResponseStatusCodeSame(403);   // l'accueil n'enregistre que le public et les invités
        // Le volet compte : la catégorie du club n'existe pas chez Productions, ni l'inverse.
        $this->envoyer('POST', '/api/adhesions', $adhesion('invite', $productions), $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $base->fetchOne('select count(*) from adhesion.cotisation c join adhesion.adhesion a on a.id = c.adhesion_id where a.membre_id = :m', ['m' => $club]));
        self::assertSame(['aucune', 'aucune'], array_column($base->fetchAllAssociative("select cotisation from adhesion.categorie where code in ('invite', 'invite_evenement')"), 'cotisation'));
    }

    /** Une fiche de club, d'association ou d'artiste se crée sans adhésion et reste visible de qui a une capacité. */
    public function testFichesCollectivesSansAdhesion(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $euskadi = $this->association('JaXaJ MC Euskadi');
        $gestion = $this->jeton(['membres:inscription:'.$bearn]);
        $autre = $this->jeton(['membres:inscription:'.$euskadi]);
        $noms = fn (array $jeton) => array_column($this->lire('/api/personnes?itemsPerPage=100', $jeton), 'nom');

        // Le bureau du Béarn crée un club, un groupe et une personne, sans aucune adhésion.
        $club = $this->envoyer('POST', '/api/personnes', ['nom' => 'MC des Gaves', 'type' => 'structure', 'sousType' => 'club_moto'], $gestion)['id'];
        self::assertResponseStatusCodeSame(201);
        $groupe = $this->envoyer('POST', '/api/personnes', ['nom' => 'Les Rugissants', 'type' => 'artiste'], $gestion)['id'];
        $dupont = $this->envoyer('POST', '/api/personnes', ['nom' => 'Dupont', 'prenom' => 'Jean'], $gestion)['id'];

        // Le club et le groupe se lisent et se modifient ; la personne sans adhésion disparaît de sa vue, comme avant.
        $this->lire('/api/personnes/'.$club, $gestion);
        self::assertResponseIsSuccessful();
        $this->envoyer('PATCH', '/api/personnes/'.$club, ['commentaire' => 'complété'], $gestion);
        self::assertResponseIsSuccessful();
        $this->lire('/api/personnes/'.$dupont, $gestion);
        self::assertResponseStatusCodeSame(403);
        self::assertContains('MC des Gaves', $noms($gestion));
        self::assertContains('Les Rugissants', $noms($gestion));
        self::assertNotContains('Dupont', $noms($gestion));

        // Un autre chapitre les voit aussi, et ne voit toujours pas les personnes qui ne sont pas les siennes.
        self::assertContains('MC des Gaves', $noms($autre));
        $this->lire('/api/personnes/'.$groupe, $autre);
        self::assertResponseIsSuccessful();
        self::assertNotContains('Dupont', $noms($autre));
        $this->lire('/api/personnes/'.$dupont, $autre);
        self::assertResponseStatusCodeSame(403);

        // Sans aucune capacité (un compte qui n'a que d'autres droits) : rien.
        $rien = $this->jeton(['evenements:admin']);
        $this->lire('/api/personnes/'.$club, $rien);
        self::assertResponseStatusCodeSame(403);
    }

    /** Traçabilité : qui a créé et modifié les fiches, les adhésions et les paiements. */
    public function testTracabilite(): void
    {
        $base = static::getContainer()->get(Connection::class);
        $admin = $this->jeton(['membres:admin']);                 // personne inconnue de l'annuaire : pas d'auteur
        $bearn = $this->association('JaXaJ MC Béarn');
        $nom = fn (string $id) => $base->fetchOne("select concat_ws(' ', prenom, nom) from annuaire.personne where id = :i", ['i' => $id]);
        // Deux bénévoles réels : Alice (inscription) et Bruno (historique et trésorerie).
        $alice = $this->envoyer('POST', '/api/personnes', ['nom' => 'Martin', 'prenom' => 'Alice'], $admin)['id'];
        $bruno = $this->envoyer('POST', '/api/personnes', ['nom' => 'Durand', 'prenom' => 'Bruno'], $admin)['id'];
        $par = fn (string $table, string $id, string $colonne) => $base->fetchOne("select $colonne from $table where id = :i", ['i' => $id]);
        self::assertNull($par('annuaire.personne', $alice, 'cree_par'));   // créée par un jeton sans fiche : pas d'auteur

        $jAlice = $this->jeton(['membres:inscription'], $alice);
        $jBruno = $this->jeton(['membres:historique', 'membres:tresorerie'], $bruno);

        // Alice crée une fiche et une adhésion : elle en est la créatrice et la dernière modificatrice.
        $membre = $this->envoyer('POST', '/api/personnes', ['nom' => 'Petit', 'prenom' => 'Paul'], $jAlice)['id'];
        $adhesion = $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$membre, 'association' => '/api/organisations/'.$bearn,
            'categorie' => '/api/categories/full_patch', 'debut' => '2026-01-01'], $jAlice)['id'];
        self::assertSame([$alice, $alice], [$par('annuaire.personne', $membre, 'cree_par'), $par('annuaire.personne', $membre, 'modifie_par')]);
        self::assertSame([$alice, $alice], [$par('adhesion.adhesion', $adhesion, 'cree_par'), $par('adhesion.adhesion', $adhesion, 'modifie_par')]);

        // Bruno corrige l'adhésion : la créatrice reste Alice, le dernier modificateur devient Bruno.
        $this->envoyer('PATCH', '/api/adhesions/'.$adhesion, ['commentaire' => 'corrigé'], $jBruno);
        self::assertResponseIsSuccessful();
        self::assertSame([$alice, $bruno], [$par('adhesion.adhesion', $adhesion, 'cree_par'), $par('adhesion.adhesion', $adhesion, 'modifie_par')]);

        // Bruno encaisse : le paiement porte son nom.
        $this->envoyer('POST', '/api/personnes/'.$membre.'/paiement-mois', ['mois' => '2026-03', 'moyen' => 'especes'], $jBruno);
        self::assertResponseIsSuccessful();
        $paiement = $base->fetchOne('select id from adhesion.paiement where payeur_id = :i', ['i' => $membre]);
        self::assertNotFalse($paiement, 'le paiement est enregistré');
        self::assertSame([$bruno, $bruno], [$par('adhesion.paiement', $paiement, 'cree_par'), $par('adhesion.paiement', $paiement, 'modifie_par')]);

        // Réservé à l'administration, et lisible : noms, rôles et dates.
        $this->lire('/api/personnes/'.$membre.'/tracabilite', $jAlice);
        self::assertResponseStatusCodeSame(403);
        $t = $this->lire('/api/personnes/'.$membre.'/tracabilite', $admin);
        self::assertSame(['Alice Martin', 'Alice Martin'], [$t['fiche']['creePar']['nom'], $t['fiche']['modifiePar']['nom']]);
        self::assertSame(['Alice Martin', 'Bruno Durand'], [$t['adhesions'][0]['creePar']['nom'], $t['adhesions'][0]['modifiePar']['nom']]);
        self::assertSame('JaXaJ MC Béarn', $t['adhesions'][0]['association']);
        self::assertSame('Bruno Durand', $t['paiements'][0]['creePar']['nom']);
        // Sans auteur connu : null, jamais une erreur.
        self::assertNull($this->lire('/api/personnes/'.$alice.'/tracabilite', $admin)['fiche']['creePar']);

        // Sans utilisateur (ligne de commande, reprise) : pas d'auteur, et une modification garde le dernier auteur connu.
        $base->executeStatement("select set_config('app.utilisateur', '', false)");
        $base->executeStatement("update annuaire.personne set commentaire = 'maintenance' where id = :i", ['i' => $membre]);
        self::assertSame($alice, $par('annuaire.personne', $membre, 'modifie_par'));

        // Fusion : les auteurs que l'absorbée a été suivent la fiche gardée, plutôt que de disparaître.
        $doublon = $this->envoyer('POST', '/api/personnes', ['nom' => 'Martin', 'prenom' => 'Alice'], $admin)['id'];
        $this->envoyer('POST', '/api/personnes/'.$doublon.'/fusion', ['absorber' => $alice], $admin);
        self::assertResponseIsSuccessful();
        self::assertSame($doublon, $par('annuaire.personne', $membre, 'cree_par'));
        self::assertSame($doublon, $par('adhesion.adhesion', $adhesion, 'cree_par'));
        self::assertSame('Alice Martin', $nom($doublon));
    }

    /** Lien « membre de » : des fiches de personnes rattachées à un groupe ou à une structure, avec dates et rôle. */
    public function testLienMembre(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $personne = fn (string $nom) => $this->envoyer('POST', '/api/personnes', ['nom' => $nom, 'prenom' => 'Test'], $admin)['id'];
        $adherer = fn (string $p, string $asso) => $this->envoyer('POST', '/api/adhesions', ['membre' => '/api/personnes/'.$p,
            'association' => '/api/organisations/'.$asso, 'categorie' => '/api/categories/full_patch', 'debut' => '2020-01-01'], $admin);
        $groupe = $this->envoyer('POST', '/api/personnes', ['nom' => 'Les Rugissants', 'type' => 'artiste'], $admin)['id'];
        $club = $this->envoyer('POST', '/api/personnes', ['nom' => 'MC des Gaves', 'type' => 'structure', 'sousType' => 'club_moto'], $admin)['id'];
        $chanteur = $personne('Chanteur');
        $batteur = $personne('Batteur');
        $autreGroupe = $this->envoyer('POST', '/api/personnes', ['nom' => 'Autre groupe', 'type' => 'artiste'], $admin)['id'];

        $lien = $this->envoyer('POST', '/api/liens-membre', ['personne' => $chanteur, 'collectif' => $groupe, 'role' => 'chant', 'debut' => '2019-05-01'], $admin);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/liens-membre', ['personne' => $batteur, 'collectif' => $groupe], $admin);
        self::assertResponseStatusCodeSame(201);
        // Une personne peut être membre de plusieurs groupes ou structures.
        $this->envoyer('POST', '/api/liens-membre', ['personne' => $chanteur, 'collectif' => $club], $admin);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/liens-membre', ['personne' => $chanteur, 'collectif' => $groupe], $admin);
        self::assertResponseStatusCodeSame(409);
        $this->envoyer('POST', '/api/liens-membre', ['personne' => $groupe, 'collectif' => $club], $admin);
        self::assertResponseStatusCodeSame(422);   // un groupe n'est pas une personne
        $this->envoyer('POST', '/api/liens-membre', ['personne' => $batteur, 'collectif' => $chanteur], $admin);
        self::assertResponseStatusCodeSame(422);   // on ne rejoint pas une personne
        $this->envoyer('POST', '/api/liens-membre', ['personne' => $batteur, 'collectif' => $club, 'debut' => '2024-01-01', 'fin' => '2023-01-01'], $admin);
        self::assertResponseStatusCodeSame(422);

        // Des deux côtés.
        $deLuiMeme = $this->lire('/api/personnes/'.$chanteur.'/appartenances', $admin);
        self::assertSame(['Les Rugissants', 'MC des Gaves'], array_column($deLuiMeme['membreDe'], 'nom'));
        self::assertSame(['chant', '2019-05-01'], [$deLuiMeme['membreDe'][0]['role'], $deLuiMeme['membreDe'][0]['debut']]);
        self::assertCount(2, $this->lire('/api/personnes/'.$groupe.'/appartenances', $admin)['membres']);

        // Corriger, puis retirer.
        $this->envoyer('PATCH', '/api/liens-membre/'.$lien['id'], ['role' => 'chant et guitare', 'fin' => '2022-12-31'], $admin);
        self::assertResponseIsSuccessful();
        $apres = array_values(array_filter($this->lire('/api/personnes/'.$chanteur.'/appartenances', $admin)['membreDe'], fn ($l) => $l['id'] === $lien['id']))[0];
        self::assertSame(['chant et guitare', '2019-05-01', '2022-12-31'], [$apres['role'], $apres['debut'], $apres['fin']]);

        // Un bureau du Béarn voit le détail du chanteur (adhérent) donc ses liens ; les groupes et structures sont visibles de
        // toute capacité, mais la liste des membres d'un groupe ne nomme que les personnes qu'il voit : le batteur n'y est pas.
        $adherer($chanteur, $bearn);
        $gestion = $this->jeton(['membres:gestion:'.$bearn]);
        self::assertCount(2, $this->lire('/api/personnes/'.$chanteur.'/appartenances', $gestion)['membreDe']);
        self::assertSame([$chanteur], array_column($this->lire('/api/personnes/'.$groupe.'/appartenances', $gestion)['membres'], 'personne'));
        $this->lire('/api/personnes/'.$batteur.'/appartenances', $gestion);
        self::assertResponseStatusCodeSame(403);
        $this->envoyer('POST', '/api/liens-membre', ['personne' => $batteur, 'collectif' => $autreGroupe], $gestion);
        self::assertResponseStatusCodeSame(403);   // il ne voit pas le détail du batteur
        $this->envoyer('POST', '/api/liens-membre', ['personne' => $chanteur, 'collectif' => $autreGroupe], $gestion);
        self::assertResponseStatusCodeSame(201);   // en revanche il rattache son adhérent à n'importe quel groupe
        $this->client->request('DELETE', '/api/liens-membre/'.json_decode($this->client->getResponse()->getContent(), true)['id'], server: $gestion);

        // Fusion de deux fiches de personnes : les liens suivent la fiche gardée, sans doublon.
        $doublon = $personne('Chanteur');
        $this->envoyer('POST', '/api/liens-membre', ['personne' => $doublon, 'collectif' => $groupe], $admin);
        $this->envoyer('POST', '/api/liens-membre', ['personne' => $doublon, 'collectif' => $autreGroupe], $admin);
        $this->envoyer('POST', '/api/personnes/'.$chanteur.'/fusion', ['absorber' => $doublon], $admin);
        self::assertResponseIsSuccessful();
        self::assertCount(3, $this->lire('/api/personnes/'.$chanteur.'/appartenances', $admin)['membreDe']);

        $this->client->request('DELETE', '/api/liens-membre/'.$lien['id'], server: $admin);
        self::assertResponseStatusCodeSame(204);
        self::assertCount(2, $this->lire('/api/personnes/'.$chanteur.'/appartenances', $admin)['membreDe']);
    }

    /** Groupes (alliances) : un filtre qui regroupe clubs, associations et chapitres, avec des dates. */
    public function testGroupesEtAlliances(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $gestion = $this->jeton(['membres:gestion']);
        $bearn = $this->association('JaXaJ MC Béarn');
        $groupes = fn () => array_column($this->lire('/api/groupes', $admin), null, 'nom');

        // Livré : l'alliance des clubs Jokers, avec JaXaJ MC et ses deux chapitres.
        $jokers = $groupes()['Clubs Jokers'];
        self::assertEqualsCanonicalizing(['JaXaJ MC', 'JaXaJ MC Béarn', 'JaXaJ MC Euskadi'], array_column($jokers['membres'], 'nom'));
        self::assertSame([null, null, 'organisation'], [$jokers['membres'][0]['debut'], $jokers['membres'][0]['fin'], $jokers['membres'][0]['origine']]);

        // Lecture pour la gestion, écriture pour l'administration seulement.
        $this->lire('/api/groupes', $gestion);
        self::assertResponseIsSuccessful();
        $this->envoyer('POST', '/api/groupes', ['nom' => 'Autre'], $gestion);
        self::assertResponseStatusCodeSame(403);

        // Un MC du Béarn rejoint l'alliance en 2024 ; une personne physique, non.
        $mc = $this->envoyer('POST', '/api/personnes', ['nom' => 'MC des Gaves', 'type' => 'structure', 'sousType' => 'club_moto', 'dependDe' => $bearn], $admin)['id'];
        $quidam = $this->envoyer('POST', '/api/personnes', ['nom' => 'Quidam'], $admin)['id'];
        $this->envoyer('POST', '/api/groupes/'.$jokers['id'].'/membres', ['entites' => [$quidam]], $admin);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('POST', '/api/groupes/'.$jokers['id'].'/membres', ['entites' => [$mc], 'debut' => '2024-01-01'], $admin);
        self::assertResponseStatusCodeSame(201);
        $liste = fn (string $id) => array_values(array_filter($this->lire('/api/liste', $admin)['personnes'], fn ($l) => $l['id'] === $id))[0];
        self::assertSame([$jokers['id']], $liste($mc)['groupes']);

        // Même club sur des dates qui se recouvrent : refusé, avec son nom.
        $refus = $this->envoyer('POST', '/api/groupes/'.$jokers['id'].'/membres', ['entites' => [$mc], 'debut' => '2025-01-01'], $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('MC des Gaves', $refus['detail']);
        $this->envoyer('POST', '/api/groupes/'.$jokers['id'].'/membres', ['entites' => [$mc], 'debut' => '2025-06-01', 'fin' => '2025-01-01'], $admin);
        self::assertResponseStatusCodeSame(400);

        // Il quitte l'alliance fin 2025 : il n'y est plus aujourd'hui, mais l'historique reste.
        $appartenance = array_values(array_filter($groupes()['Clubs Jokers']['membres'], fn ($m) => $m['entite'] === $mc))[0];
        $this->envoyer('PATCH', '/api/appartenances/'.$appartenance['id'], ['debut' => '2024-01-01', 'fin' => '2025-12-31'], $admin);
        self::assertResponseIsSuccessful();
        self::assertSame([], $liste($mc)['groupes']);
        $apres = array_values(array_filter($groupes()['Clubs Jokers']['membres'], fn ($m) => $m['entite'] === $mc))[0];
        self::assertSame(['2024-01-01', '2025-12-31'], [$apres['debut'], $apres['fin']]);

        // Un autre groupe : création, nom unique, suppression.
        $reseau = $this->envoyer('POST', '/api/groupes', ['nom' => 'Réseau du Sud', 'commentaire' => 'Essai'], $admin)['id'];
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/groupes', ['nom' => 'Réseau du Sud'], $admin);
        self::assertResponseStatusCodeSame(409);
        $this->envoyer('POST', '/api/groupes/'.$reseau.'/membres', ['entites' => [$mc, $bearn]], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertCount(2, $groupes()['Réseau du Sud']['membres']);

        // Fusion de doublons : les appartenances suivent la fiche gardée.
        $gardee = $this->envoyer('POST', '/api/personnes', ['nom' => 'MC des Gaves', 'type' => 'structure'], $admin)['id'];
        $this->envoyer('POST', '/api/personnes/'.$gardee.'/fusion', ['absorber' => $mc], $admin);
        self::assertResponseIsSuccessful();
        self::assertContains($gardee, array_column($groupes()['Réseau du Sud']['membres'], 'entite'));
        $this->client->request('DELETE', '/api/groupes/'.$reseau, server: $admin);
        self::assertResponseStatusCodeSame(204);
        self::assertArrayNotHasKey('Réseau du Sud', $groupes());
    }

    /** La mère et les chapitres peuvent dépendre d'un club : l'arbre traverse organisations et fiches. */
    public function testUneOrganisationDependDUnClub(): void
    {
        $admin = $this->jeton(['membres:admin']);
        $mere = $this->association('JaXaJ MC');
        $bearn = $this->association('JaXaJ MC Béarn');
        $structure = fn (string $nom, array $plus = []) => $this->envoyer('POST', '/api/personnes', ['nom' => $nom, 'type' => 'structure'] + $plus, $admin)['id'];
        $dependDe = fn (string $organisation, ?string $cible) => $this->envoyer('PATCH', '/api/organisations/'.$organisation.'/depend-de', ['dependDe' => $cible], $admin);
        $arbre = fn () => array_column($this->lire('/api/structures', $admin), null, 'id');

        // La mère dépend d'un MC au-dessus d'elle (une fiche), qui est un sommet.
        $dessus = $structure('MC National', ['sousType' => 'club_moto']);
        $dependDe($mere, $dessus);
        self::assertResponseIsSuccessful();
        self::assertSame($dessus, $arbre()[$mere]['dependDe']);
        self::assertSame($mere, $arbre()[$bearn]['dependDe']);  // les chapitres dépendent toujours de la mère

        // Des boucles refusées, sur toute la chaîne : le MC ne dépend pas de la mère, ni d'un de ses chapitres.
        $boucle = $this->envoyer('PATCH', '/api/personnes/'.$dessus, ['dependDe' => $bearn], $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('boucle', $boucle['detail']);
        $this->envoyer('PATCH', '/api/personnes/'.$dessus, ['dependDe' => $mere], $admin);
        self::assertResponseStatusCodeSame(422);
        $enfant = $structure('MC Local', ['dependDe' => $bearn]);
        $dependDe($mere, $enfant);
        self::assertResponseStatusCodeSame(422);  // l'enfant d'un chapitre descend de la mère
        $dependDe($mere, $mere);
        self::assertResponseStatusCodeSame(422);
        $dependDe($mere, $this->envoyer('POST', '/api/personnes', ['nom' => 'Quidam'], $admin)['id']);
        self::assertResponseStatusCodeSame(422);  // une personne physique n'est pas un club

        // Retirer le parent, droit réservé à l'administration.
        $this->envoyer('PATCH', '/api/organisations/'.$mere.'/depend-de', ['dependDe' => null], $this->jeton(['membres:gestion']));
        self::assertResponseStatusCodeSame(403);
        $dependDe($mere, null);
        self::assertNull($arbre()[$mere]['dependDe']);

        // Fusion : une organisation qui dépendait de l'absorbée dépend de la gardée.
        $dependDe($mere, $dessus);
        $gardee = $structure('MC National', ['sousType' => 'club_moto']);
        $this->envoyer('POST', '/api/personnes/'.$gardee.'/fusion', ['absorber' => $dessus], $admin);
        self::assertResponseIsSuccessful();
        self::assertSame($gardee, $arbre()[$mere]['dependDe']);

        // La lecture des organisations donne de qui chacune dépend.
        $organisations = array_column($this->lire('/api/organisations', $admin), null, 'id');
        self::assertSame($gardee, $organisations[$mere]['dependDe']);
    }
}
