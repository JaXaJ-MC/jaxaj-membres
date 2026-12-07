# Droits d'accès

Qui voit qui, avec quel détail, et qui peut écrire quoi. Les droits sont posés sur un compte de connexion (`jaxaj-comptes`) et arrivent dans le JWT sous la forme `application:role` ou `application:role:<association>`. Cette application lit ceux qui commencent par `membres:`. Sans association, le droit vaut pour toutes ; avec une association, pour celle-là seulement, et plusieurs associations s'ajoutent.

Le contrôle se fait **côté serveur** (`Security/DroitsMembres`, `Security/Visibilite`, `Extension/FiltreVisibilite`). L'interface masque les boutons que l'utilisateur n'a pas le droit d'utiliser, mais elle ne fait jamais foi : changer l'adresse d'une page ou retirer un filtre ne donne aucun accès de plus.

## Les droits

| Droit | Pour qui | Ce qu'il permet |
|---|---|---|
| `membres:admin` | l'administration | tout, y compris les tarifs, les doublons, les suppressions |
| `membres:gestion[:asso]` | le bureau d'un chapitre | les trois capacités ci-dessous |
| `membres:inscription[:asso]` | saisir les nouveaux membres | créer des fiches et de nouvelles adhésions |
| `membres:historique[:asso]` | vérifier les historiques | corriger les adhésions (dates, niveau, exemption), les clore, attribuer et corriger des rôles, lancer le calcul des cotisations |
| `membres:tresorerie[:asso]` | tenir la caisse | encaisser (« Payé ce mois-ci »), créer des cotisations |
| `membres:accueil[:asso]` | l'entrée d'un événement | chercher dans tout le monde, inscrire une personne, la faire adhérer comme public, encaisser le public |

Les trois capacités peuvent être données **séparément**, au fil des missions d'un bénévole : on commence par l'inscription, puis l'historique, puis la trésorerie. `gestion` vaut les trois. Elles se cumulent entre elles et avec l'accueil.

Les droits d'un compte se modifient sans nouvelle invitation, dans la fiche, sous « Compte de connexion » : « Modifier les droits » (plusieurs associations possibles par droit) et « Désactiver ». Ils s'appliquent au plus tard 15 minutes plus tard, à l'expiration du jeton en cours.

## Qui voit qui

- **Administration, ou une capacité sans association** : tout le monde, avec le détail (coordonnées, date de naissance, commentaire).
- **Accueil** : tout le monde, pour identifier qui se présente à l'entrée, sans le détail. Le contrôle de passage (`/api/personnes/{id}/acces`) répond pour n'importe quelle personne. Le détail n'est visible que pour les **fiches créées le jour même**, afin de relire et corriger sa saisie.
- **Une capacité (ou la gestion) limitée à des associations** : les personnes qui ont ou ont eu une **adhésion ou un rôle** dans ces associations, anciens compris, avec leur détail et **tout leur historique**, y compris dans d'autres associations (la mère, un autre chapitre, Productions), pour le vérifier avec elles. Les autres personnes sont absentes des listes et leur fiche répond « accès refusé », même en tapant l'adresse à la main.
- **Clubs, associations et artistes** (fiches de type « structure » ou « artiste ») : ce ne sont pas des personnes physiques. Toute personne qui a une capacité (gestion, inscription, historique, trésorerie, avec ou sans association) les voit et les modifie, avec leur détail, **sans adhésion à rattacher**. Créer un club ou un groupe n'oblige donc plus à lui inventer une adhésion de support ; seule la création d'une fiche de personne en réclame une pour les bureaux limités, sans quoi elle disparaîtrait de leur vue. Les membres d'un groupe, eux, restent limités aux personnes que l'utilisateur voit.
- **Les droits se cumulent** : l'accueil et la gestion d'un chapitre voient tout le monde, avec le détail des personnes du chapitre et des fiches du jour.

Le détail d'une fiche n'est envoyé que si l'utilisateur y a droit ; la fiche porte alors `"detail": true`, ce qui dit à l'interface qu'elle peut afficher les coordonnées et proposer « Modifier » (sans quoi enregistrer un formulaire vide effacerait des coordonnées qu'on ne voyait pas).

## Qui écrit quoi

L'écriture se limite aux associations du droit : une capacité sur le Béarn ne permet pas d'écrire à Euskadi, même sur une personne qu'on voit.

| Action | Droit |
|---|---|
| créer une fiche | toute capacité, ou l'accueil |
| rattacher une personne à un groupe ou une structure (lien « membre de »), le corriger ou le retirer | toute capacité ou l'accueil, depuis une personne dont on voit le détail, vers un groupe ou une structure qu'on voit |
| ajouter ou retirer un lien famille | toute capacité ou l'accueil, depuis une fiche dont on voit le détail, vers une personne qu'on voit |
| modifier une fiche | qui en voit le détail |
| créer une adhésion | inscription ; l'accueil, pour les catégories « public » et « club ou association invité(e) » de son association |
| modifier une adhésion, changer de niveau, la clore, corriger ses dates et son exemption | historique |
| attribuer ou corriger un rôle | historique |
| calculer les cotisations | administration, ou historique (adhésions de ses associations seulement) |
| encaisser, créer une cotisation | trésorerie ; l'accueil, pour le public |
| supprimer une adhésion ou un rôle, saisir un tarif, choisir les couleurs d'une organisation ou d'une structure, fusionner des doublons, gérer les groupes et leurs membres, rattacher une organisation à l'arbre | administration |

La traçabilité (qui a créé et modifié une fiche, une adhésion, un paiement) n'est visible que de l'administration.

Lire les tarifs, les catégories et les organisations est ouvert à tout compte qui a un droit sur les membres.

## Créer le compte d'un bénévole

1. Sur sa fiche : « Transformer en compte », avec son adresse e-mail. L'invitation part de l'adresse de l'association choisie.
2. Cocher une capacité, par exemple « inscription », avec comme périmètre son association (plusieurs possibles).
3. Plus tard, ajouter les autres capacités avec « Modifier les droits ».
4. Pour couper l'accès sans rien effacer : « Désactiver ».

Une personne n'a qu'un compte, et une fiche n'a qu'un compte. Fusionner deux fiches dont l'une a un compte rattache d'abord le compte à la fiche gardée.

## Pour étendre

Un nouveau rôle de l'application se déclare dans `Security/DroitsMembres` (constante et règle), dans `Security/Utilisateur::CAPACITES` s'il s'agit d'une capacité, et dans la liste proposée à la création d'un compte (`jaxaj-gestion`, composant `BlocCompte`). La visibilité des listes se règle dans `Security/Visibilite` et `Extension/FiltreVisibilite`, qui doivent rester d'accord : l'un décide pour une fiche, l'autre filtre les listes.
