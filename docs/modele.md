# Gestion des membres : modèle de données

Première brique de l'outil de gestion du club JaXaJ MC. Elle sert d'annuaire, de registre des adhésions et des cotisations, et de référence pour le contrôle d'accès aux événements. D'autres applications du club (agenda et calendrier, événements, cuisine, comptabilité…) s'appuieront dessus : le modèle est pensé pour être consommé par elles, pas seulement par une interface.

## Choix du SGBDR : PostgreSQL

- Un schéma par application dans un même serveur : chaque appli possède ses tables et ses droits, et expose aux autres des vues ou des fonctions. On garde une séparation nette sans multiplier les serveurs, et une appli pourra être détachée plus tard.
- Contraintes d'exclusion sur des périodes : impossible d'avoir deux adhésions qui se chevauchent, deux présidents en même temps ou deux tarifs pour la même période. Ces règles sont garanties par la base, quelle que soit l'appli qui écrit.
- Sécurité par ligne si un chapitre ne doit voir que ses membres, notifications (`LISTEN/NOTIFY`) pour prévenir les autres applis d'un changement, UUID, JSONB.
- L'API de 2021 visait déjà PostgreSQL, et il est installé sur la Dédibox.

Version : 13 au minimum (`gen_random_uuid` intégré). Le PostgreSQL 11 de la Dédibox n'est plus maintenu depuis 2023 et Debian 10 ne reçoit plus de versions récentes : il faudra soit mettre à jour Debian, soit faire tourner un PostgreSQL récent dans un conteneur. Le schéma est testé avec PostgreSQL 15.

## Principes communs à toutes les applications

- Chaque entité a un identifiant UUID stable. Une autre appli référence un membre par cet UUID, jamais par un identifiant interne ou un nom.
- On historise par des périodes (`daterange`) au lieu d'écraser : catégorie de membre, fonction, tarif.
- Une appli est seule à écrire dans ses tables ; les autres passent par son API ou par les vues et fonctions qu'elle publie.
- Données personnelles (RGPD) : `annuaire.entite.anonymise_le` marque une fiche dont les données personnelles ont été effacées, l'historique des adhésions et des paiements restant exploitable.

## Le modèle

```mermaid
erDiagram
    ENTITE ||--o| PERSONNE : "physique"
    ENTITE ||--o| ORGANISATION : "morale"
    ENTITE ||--o{ ADRESSE : ""
    ENTITE ||--o{ CONTACT : ""
    ORGANISATION ||--o{ ORGANISATION : "mère de"
    PERSONNE ||--o{ REPRESENTATION : "représente"
    ORGANISATION ||--o{ REPRESENTATION : ""
    ENTITE ||--o{ ADHESION : "membre"
    ORGANISATION ||--o{ ADHESION : "association"
    ORGANISATION |o--o{ ADHESION : "au titre de"
    CATEGORIE ||--o{ ADHESION : ""
    CATEGORIE ||--o{ TARIF : ""
    ADHESION ||--o{ COTISATION : ""
    TARIF |o--o{ COTISATION : ""
    COTISATION ||--o{ REGLEMENT : ""
    PAIEMENT ||--o{ REGLEMENT : ""
    ENTITE |o--o{ PAIEMENT : "payeur"
```

### Schéma `annuaire`

- `entite` : toute personne, physique ou morale. Les adhésions et les coordonnées pointent ici, ce qui permet à une association d'être membre d'une autre : les chapitres Béarn et Euskadi sont les deux membres de l'association mère.
- `personne` et `organisation` : les détails propres à chaque nature. Insérer une personne ou une organisation crée sa ligne dans `entite` (déclencheur). La colonne `personne.recherche`, calculée par PostgreSQL, contient nom, prénom et surnom sans accents ni majuscules, pour la recherche. Les fiches de structure ont en plus un **sous-type** (`club_moto`, `association`, `autre`) et un **« dépend de »** (une entité, en arbre sans boucle). Une personne a un **type** (`personne`, `artiste` pour un artiste ou un groupe, `structure` pour un club ou une association) et un **statut** (`actif`, ou `disparu` avec une date facultative : décédé, ou n'existe plus). Une organisation a un genre (`association_jaxaj`, `club_moto`, `association`…), éventuellement un « dépend de » (`parent_id`, vers une autre organisation ou une fiche de club : la mère d'un chapitre, ou un MC au-dessus de la mère), et, pour les associations JaXaJ, un **volet** (`club` ou `evenementiel`).
- `adresse` et `contact` : plusieurs par entité, une principale par type. Le code postal est un texte et le pays un code ISO à deux lettres.
- `representation` : qui représente quelle organisation, à quel titre et quand. Le bureau de chaque association (président, vice-président, trésorier, vice-trésorier, secrétaire, sergent d'armes, chef de file), ou une personne venue sous l'égide de son club ou de son association moto (représentant). Un seul titulaire à la fois par rôle et par organisation, sauf représentant.
- `lien_famille` : une personne est de la famille d'un membre (nature libre) ; donne le niveau « famille » pour les événements.
- `cree_par`, `modifie_par` (personnes, adhésions, paiements) : la personne du compte connecté qui a créé et modifié la ligne en dernier, posée par des déclencheurs ; voir la traçabilité dans `regles-metier.md`.
- `lien_membre` : une personne fait partie d'un groupe (fiche artiste) ou d'une structure (club, association), avec un rôle et des dates facultatifs. La fiche de la personne n'est pas remplacée : elle est rattachée.
- `groupe` et `appartenance` : un groupe (alliance, réseau) et ses membres datés, clubs, associations ou chapitres. Ce n'est pas une organisation et il n'est pas dans l'arbre « dépend de ».
- `non_doublon` : paires de fiches qui se ressemblent sans être des doublons ; la page des doublons ne les propose plus.

### Schéma `adhesion`

- `categorie` : celles du club (full patch, observateur, suiveur, support, association) et celles de l'événementiel (artiste, artiste adhérent, adhérent, public). Chacune a un volet et un mode de cotisation (périodique, ponctuelle, aucune). Détail dans `regles-metier.md`.
- `tarif` : montant par catégorie et périodicité (mensuelle, annuelle, ponctuelle), sur une période de validité, avec la décision qui l'a fixé. Sans association, le tarif vaut pour toutes ; sans type de fiche, pour tous les types ; le plus précis l'emporte. Un tarif à 0 € veut dire gratuit. Les tarifs de 2026 sont repris pour 2027 en attendant l'AG de janvier.
- `adhesion` : tel membre, à telle association, dans telle catégorie du volet de l'association, sur telle période, éventuellement au titre d'un club ou d'une association, et éventuellement **exemptée** de cotisation (un motif). Passer de suiveur à full patch, c'est clore une adhésion et en ouvrir une autre.
- `cotisation` : ce qui est dû pour une période (un mois, une année, un événement), au montant du tarif applicable, ou gratuite. Une cotisation produite par « Calculer les cotisations » est marquée `calculee` : un nouveau calcul la remplace.
- `paiement` et `reglement` : un paiement (espèces, chèque, virement, carte, en ligne, autre) encaissé par une association, réparti sur une ou plusieurs cotisations. Les paiements du calcul « considérer comme réglé » portent la référence « Historique reconstitué », pour être écartés des statistiques.

### Ce que les autres applications utilisent

- `adhesion.droit_acces(membre, jour, associations)` : le membre a-t-il une cotisation réglée ou gratuite à cette date ? C'est la question posée à l'entrée d'un événement.
- `adhesion.tarif_applicable(categorie, periodicite, jour, association, type)` : le tarif en vigueur, le plus précis.
- `adhesion.cotisation_etat` : chaque cotisation avec ce qui est réglé et le solde.

## Reprise de l'ancienne base (Free, 2009-2020)

| Ancien | Nouveau |
|---|---|
| `prod_membres` | `entite` + `personne`, `adresse`, `contact` (téléphone) |
| `Pays` (texte) | code ISO (`France` → `FR`, `Espagne` → `ES`…) |
| `Code_post` (nombre) | texte, complété à 5 chiffres pour la France et l'Espagne |
| `Type` Support | adhésion `public` |
| `Type` Club, Association | adhésion `public` au titre d'une organisation, à identifier dans les commentaires |
| `Type` Membre, Suiveur, Observateur | adhésion de la catégorie correspondante |
| `Date_insc` | début de la première adhésion |
| `prod_cotisations` mensuelle | cotisation sur le mois, tarif public 5 € |
| `prod_cotisations` annuelle (mois vide) | cotisation sur l'année, tarif public 20 € |
| `Gratuit` | cotisation gratuite |
| `ID_membre` | conservé dans une table de correspondance, pour la traçabilité |

Les adhésions reprises avaient d'abord toutes été rattachées à l'association mère, le seul chapitre de l'époque. La base Free était en réalité celle du public des concerts (tables `prod_*`) : les adhésions « public » ont été rattachées ensuite à JaXaJ Productions (migration `2026-11-21-volet-evenementiel`). L'ancienne base ne notait aucun montant, seulement « payé » ou « gratuit » : la reprise a mis 5 € le mois et 20 € l'année à tout le monde, ce qui est faux pour les adhésions du club. La migration `2026-11-20-cotisations-calculees` a retiré ces cotisations et leurs paiements de reprise pour les catégories du club, à recalculer au vrai tarif ; celles du public restent, avec leurs paiements de reprise. Les doublons possibles (même nom, prénom et date de naissance) sont signalés dans le rapport, puis traités dans la page des doublons de l'interface.

Le script `reprise/reprise_free.py` produit le SQL de reprise et un rapport, à écrire hors du dépôt car ils contiennent les données personnelles. Les adhésions et rôles repris ont des dates approximatives, à corriger fiche par fiche. Résultat sur l'export du 18/11/2026 : 955 personnes, 904 adresses, 855 téléphones, 955 adhésions, 1 339 cotisations sur 1 345 (une sans année, quatre recouvertes par une cotisation annuelle, une en double), aucune incohérence au chargement.

## Décisions (18/11/2026)

- Association mère : JaXaJ MC.
- Deux catégories distinctes : `support`, membre du club validé par lui, et `public` (libellé « Adhérent événement »), personne qui a seulement adhéré pour entrer à un événement. L'ancienne base appelait ce public « Support » : il est repris en `public`.
- Quatrième association, JaXaJ Productions : elle porte le volet événementiel, séparé du club (artistes, adhérents, public), même quand un chapitre organise.
- Pas de formule annuelle pour les membres du club pour l'instant : cotisations mensuelles. À Productions, l'adhérent cotise à l'année (20 €) et l'artiste adhérent aussi (200 €, à confirmer).
- Depuis le 1er janvier 2026, plus de cotisation individuelle à la mère : seules les associations de chapitre y adhèrent. Les tarifs du club valent pour le Béarn et Euskadi.
- Clubs et associations adhérents ne paient pas d'adhésion : tarif à 0 € pour le type de fiche « structure », modifiable dans l'écran Tarifs.
- Un membre de plusieurs chapitres ne cotise qu'à l'un : une exemption (motif) sur les autres adhésions.
- Les reversements des chapitres à la mère et les statistiques relèveront d'une appli de suivi plus tard. Le modèle garde ce qu'il faut pour les calculer : chaque cotisation, son tarif, chaque paiement et l'association qui l'a encaissé.

## Questions ouvertes

- JaXaJ Productions a-t-elle un lien statutaire avec la mère (membre, filiale) ? Pour l'instant, aucun n'est modélisé.
- Montants 2026 à confirmer.
- Les membres se connectent-ils un jour pour consulter leur propre fiche ? Aujourd'hui, seuls l'administration, le bureau et les bénévoles ont un compte (voir `droits.md`).
- Un droit d'entrée aux événements, distinct de la cotisation, relèverait d'une application d'événements qui n'existe pas encore.
