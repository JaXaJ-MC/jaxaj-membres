# Règles métier

Ce que fait l'application et pourquoi, au-delà de la forme des tables (voir `modele.md`). Chaque règle indique où elle vit dans le code, pour la retrouver et la faire évoluer. Les droits d'accès sont dans `droits.md`.

## Deux volets, des catégories par volet

Les associations JaXaJ appartiennent à un volet (`annuaire.organisation.volet`) : **club** (la mère et ses chapitres) ou **événementiel** (JaXaJ Productions), qui sépare les adhésions d'événements de celles du club. Chaque catégorie d'adhésion appartient aussi à un volet, et une adhésion doit prendre une catégorie du volet de son association (refus 422 sinon, `Adhesion::isCategorieDuVolet`).

| Volet | Catégorie | Cotisation |
|---|---|---|
| club | full patch, observateur, suiveur, support | périodique : calculée d'après les tarifs |
| club | association (membre de la mère) | aucune |
| événementiel | artiste (venu se produire) | aucune |
| événementiel | artiste adhérent (salle de répétition) | périodique |
| événementiel | adhérent (aide l'association, accès aux événements) | périodique |
| événementiel | public (adhésion ponctuelle) | ponctuelle : jamais calculée |

Le public est toujours accueilli par JaXaJ Productions, même quand un chapitre organise : cela distingue le club de l'événementiel. Depuis le 1er janvier 2026, il n'y a plus de cotisation individuelle à la mère, seules les associations de chapitre y adhèrent.

## Tarifs

Un tarif (`adhesion.tarif`) donne un montant pour une **catégorie**, une **périodicité** (mensuelle, annuelle, ponctuelle) et une **période de validité**, avec la décision qui l'a fixé. Deux champs facultatifs le précisent : une **association** et un **type de fiche** (personne, artiste, structure). Vides, ils valent pour tous.

Quand plusieurs tarifs conviennent, le plus précis l'emporte : d'abord celui du type de fiche, puis celui de l'association (`adhesion.tarif_applicable`). Deux tarifs de même catégorie, association, type et périodicité ne peuvent pas se chevaucher dans le temps (contrainte `tarif_pas_de_chevauchement`).

Un tarif à **0 € veut dire gratuit**. C'est ainsi que les clubs et associations (fiches de type `structure`) n'ont pas de cotisation à l'adhésion : un tarif à 0 €, depuis 2009. La règle évolue dans l'écran Tarifs : on borne le tarif gratuit par une date de fin et on ajoute le tarif payant qui commence le lendemain.

Les tarifs se saisissent dans l'interface (administration seulement). Un tarif qui a servi à une cotisation ne se supprime pas : on le corrige.

## Calcul des cotisations d'une personne

`POST /api/personnes/{id}/cotisations/calcul`, service `CalculCotisations`. Corps : `regleesJusquau` (date, facultative) et `simuler` (aperçu sans rien enregistrer).

1. **Retrait du calcul précédent.** Les cotisations marquées `calculee` sont supprimées, sauf celles qu'un vrai paiement a réglées. Les paiements « Historique reconstitué » du calcul précédent sont supprimés aussi. On peut donc relancer le calcul après avoir corrigé un tarif ou une adhésion.
2. **Adhésions concernées.** Seules celles dont la catégorie a une cotisation périodique, de la plus ancienne à la plus récente. Une gestion d'association ne calcule que les adhésions de ses associations.
3. **Adhésion exemptée** (champ `exemption`, un motif) : une seule cotisation gratuite, portant le motif, sur toute la durée de l'adhésion ; en cours, jusqu'à la fin de l'année, prolongée au calcul suivant. Rien si l'adhésion a déjà des cotisations.
4. **Autres adhésions.** On parcourt les périodes du début de l'adhésion à sa fin, au plus tard le mois en cours. Pour chaque période, on cherche le tarif le plus précis valable ce jour-là, annuel avant mensuel s'il y en a deux. Un tarif annuel donne une cotisation sur l'année civile entière, même si l'adhésion commence en cours d'année ; un tarif mensuel, une cotisation par mois.
5. **Tarif à 0 €** : une seule cotisation gratuite, jusqu'à la fin de la validité du tarif ou de l'adhésion (en cours : fin de l'année), plutôt qu'une ligne par période.
6. **Période déjà couverte** : conservée, rien n'est créé, si elle l'est par une cotisation de la même adhésion, ou par une cotisation **payante** d'une autre adhésion du même volet. On ne cotise qu'une fois au club : un mois de passage d'une adhésion à l'autre est dû au titre de la première. Une cotisation gratuite ne couvre rien pour les autres adhésions, ce qui permet à quelqu'un membre de plusieurs chapitres de ne payer que dans l'un, en étant exempté dans les autres.
7. **Sans tarif** : rien n'est créé, la période est signalée dans la réponse (`sans_tarif`, regroupée par association, catégorie et mois consécutifs).
8. **Considérer comme réglé** : si `regleesJusquau` est donné, chaque cotisation payante qui se termine au plus tard à cette date reçoit un paiement « Historique reconstitué » (moyen `autre`, encaissé par l'association). Ces paiements sont reconnaissables pour être écartés des statistiques.

La réponse donne le nombre de cotisations créées (`creees`), le total dû, le nombre réglées (`reglees`), les gratuites (`exemptees`), les périodes conservées (`conservees`) et les périodes sans tarif.

Une cotisation créée à la main (`POST /api/cotisations`) sans montant prend le tarif en vigueur (`TarifAutomatique`) : la périodicité se déduit de la durée (un mois, un an, sinon ponctuelle). Sans tarif : refus 422. Un tarif à 0 € donne une cotisation gratuite.

## Adhésion principale et état du mois

La liste (`GET /api/liste?mois=AAAA-MM`, service `EtatDuMois`) donne, pour chaque personne, une **adhésion principale** qui couvre une partie du mois. Elle sert à l'état affiché et à « Payé ce mois-ci ». Choix, dans cet ordre : une catégorie du club avant les autres, une adhésion qui paie avant une adhésion exemptée (on cotise à une seule association), puis la plus récente. La liste donne aussi toutes les adhésions du mois, pour les filtres.

États possibles : `aucune_adhesion`, `sans_tarif`, `a_payer`, `partiel`, `paye`, `gratuit`. Est « gratuit » : une cotisation gratuite ce mois-là, ou un tarif à 0 € même sans cotisation créée.

« Payé ce mois-ci » (`POST /api/personnes/{id}/paiement-mois`) règle la cotisation du mois : celle de l'adhésion principale, sinon une cotisation payante d'une autre adhésion du même volet qui couvre le mois ; elle ne la crée au tarif en vigueur, sur l'adhésion principale, que si aucune ne le couvre. Puis il enregistre le paiement du reste dû. Refusé si elle est déjà réglée.

## Fiches : type, statut, complétude

**Type de fiche** (`personne.type`) : `personne`, `artiste` (un artiste ou un groupe) ou `structure` (un club ou une association). « Membre du club » n'est pas un type : c'est une personne qui a, ou a eu, une adhésion d'une catégorie du club. Le type règle les champs du formulaire, la complétude et peut régler le tarif.

**Statut** (`personne.statut`) : `actif` ou `disparu` (personne décédée, artiste ou structure qui n'existe plus), avec une date facultative. Une fiche disparue reste, avec son historique ; l'interface la met à part de la liste courante.

**Complétude** (`Completude`, calculée côté serveur, donc sans exposer les coordonnées dans la liste). Ce qu'on attend d'une fiche :

| Fiche | Attendu |
|---|---|
| personne membre du club | nom, prénom, date de naissance, téléphone, e-mail, adresse, une adhésion |
| autre personne | nom, prénom, e-mail, une adhésion |
| club ou association | nom, e-mail, adresse, sous-type, une adhésion |
| artiste ou groupe | nom, e-mail, téléphone, une adhésion |

À quoi s'ajoute, pour tous, « cotisations » : une adhésion qui demande une cotisation (périodique, sans exemption) n'en a aucune, c'est-à-dire que le calcul n'a pas été fait. La liste et la fiche donnent les éléments manquants et le total attendu.

## Clubs et associations : sous-type et arbre « dépend de »

Une fiche de type `structure` a un **sous-type** (`club_moto`, `association`, `autre`), qui permet de distinguer « tous les MC » de « toutes les associations », et un **« dépend de »** (`depend_de`) : l'entité dont elle dépend. En général une association dépend d'un MC, et un MC d'un MC au-dessus de lui. Les organisations de l'annuaire (la mère, les chapitres JaXaJ, Productions) ont le même « dépend de », dans `organisation.parent_id` : un chapitre dépend de la mère, et la mère elle-même peut dépendre d'un MC au-dessus d'elle, qui est une fiche de club. Une organisation peut donc dépendre d'une autre organisation ou d'une fiche structure ; une fiche structure, de l'une ou de l'autre. L'ensemble forme un **arbre** ; une entité sans parent est un sommet. Les organisations n'ont pas de fiche : on les rattache dans la page « Organisations » de l'interface (administration).

« Dépend de » vise une organisation ou une fiche structure, jamais l'entité elle-même, et **sans boucle** : on ne dépend pas, même de loin, d'une de ses descendantes, à travers les deux tables (fonction `annuaire.parent_de`). L'API refuse avec un message clair (`DependDeValide`, `PATCH /api/organisations/{id}/depend-de`) ; des déclencheurs PostgreSQL gardent la règle (`depend_de_sans_boucle`, `parent_sans_boucle`). Pour une fiche qui n'est pas une structure, sous-type et « dépend de » sont vidés à l'enregistrement.

`GET /api/structures` donne tous les nœuds (organisations et fiches) avec leur parent, pour choisir de qui dépend une fiche et reconstituer l'arbre ; les noms de clubs étant publics, il n'est pas limité au périmètre de l'utilisateur. Dans l'interface, la pastille « Descend de X » garde tout ce qui descend de X, à toute profondeur ; elle servira à définir les calendriers (« toutes les associations du Béarn »).

## Groupes (alliances)

Un **groupe** (`annuaire.groupe`) réunit des clubs, des associations et des chapitres JaXaJ : une alliance, un réseau. Il sert de **filtre**, par exemple pour le calendrier de tous les événements des clubs Jokers. Ce n'est **pas une organisation** et il n'est pas dans l'arbre « dépend de » : les membres d'une alliance ne dépendent pas d'elle, et elle n'organise rien en son nom. Un groupe n'a ni adresse ni fiche.

Une **appartenance** (`annuaire.appartenance`) relie une entité (une fiche structure ou une organisation de l'annuaire) à un groupe, avec des **dates facultatives** : un début ou une fin vides veulent dire « inconnu » ; la fin est incluse. Une entité peut appartenir à plusieurs groupes, et à un même groupe sur plusieurs périodes (un club qui sort puis revient), mais pas sur des périodes qui se recouvrent. Seuls un club, une association ou un chapitre peuvent appartenir à un groupe, pas une personne.

L'alliance **Clubs Jokers** est livrée avec JaXaJ MC et ses deux chapitres. Chaque chapitre ou pays de l'alliance organise à tour de rôle, chaque année, un événement de l'alliance : cet événement aura pour organisateur le chapitre ou le pays qui l'accueille, pas l'alliance. Pour le calendrier, « tous les événements des clubs Jokers » veut dire les événements dont l'un des organisateurs appartient au groupe à la date de l'événement.

`GET /api/groupes` donne les groupes avec leurs membres et leurs dates ; l'écriture est réservée à l'administration. La liste des personnes donne, pour chaque fiche, les groupes dont elle est membre **aujourd'hui** (`groupes`), ce qui alimente la pastille « Groupe ». La page « Groupes » de l'interface permet de créer un groupe, d'y ajouter plusieurs membres d'un coup, de corriger leurs dates et de les retirer. La fusion de doublons déplace les appartenances.

## Le mois de passage d'un niveau à l'autre

Quand une personne change de niveau en cours de mois (Observateur jusqu'au 20, Full patch depuis le 21), les deux adhésions couvrent ce mois, mais il ne se cotise **qu'une fois**, au titre de la première : c'est la règle du calcul (une période déjà couverte par une cotisation payante d'une autre adhésion du même volet est conservée). « Payé ce mois-ci » et la liste du mois suivent la même règle : la cotisation d'un mois est celle de l'adhésion du mois, sinon une cotisation payante d'une autre adhésion du même volet ; on ne la crée au tarif que si aucune ne le couvre. Avant cette règle, « Payé ce mois-ci » créait un second mois de novembre sous le Full patch, en doublon de celui de l'Observateur.

`POST /api/personnes/{id}/cotisations/calcul` accepte `conserver: true` : le calcul garde comme réglé ce qui l'était déjà par l'historique reconstitué (il prend comme horizon la fin de la dernière période ainsi réglée), au lieu de tout remettre à payer. L'écran l'utilise pour recalculer automatiquement les cotisations de la personne après **Changer de niveau** et **Clore**.

La complétude signale « cotisations (à calculer) » quand une adhésion à cotisation périodique, sans exemption, couvrait le **mois précédent** et qu'un tarif s'appliquait, mais qu'aucune cotisation ne couvre ce mois-là (celle de l'adhésion, ou une cotisation payante d'une autre adhésion du même volet). Le mois en cours n'est pas exigé : sa cotisation n'existe qu'une fois payée ou calculée, ce qui rendrait presque tout le monde « incomplet » dès le 1er du mois. Elle s'éteint après « Calculer les cotisations ».

## Clubs et associations invités

Un club ou une association qui vient à un événement ne paie rien et n'est pas une personne assurée : on garde la **trace de sa venue** par une adhésion dans la catégorie « Club ou association invité(e) », qui n'a **pas de cotisation** (`invite` pour un chapitre ou la mère, `invite_evenement` pour Productions : une catégorie par volet). Elle se rattache à l'association qui **reçoit**, choisie à la saisie, quel que soit le chapitre dont dépend l'invité (une association du Béarn qui vient chez Euskadi est rattachée à Euskadi). L'accueil peut l'enregistrer, comme le public. « Association de chapitre » (`association`) ne change pas : ce sont les associations membres de la mère, c'est-à-dire les chapitres. La couverture d'assurance des personnes qui entrent reste portée par l'adhésion ponctuelle « public » de chacune.

## Fiches de clubs, d'associations et d'artistes

Les fiches de type « structure » ou « artiste » ne sont pas des personnes physiques : `Security/Visibilite` les rend visibles et modifiables, avec leur détail, par toute personne qui a une capacité, sans qu'une adhésion les rattache à une association (`Extension/FiltreVisibilite` fait de même pour les listes). L'écran de création n'impose l'adhésion à une association qu'aux fiches de personnes. La modification de ces fiches est tracée (voir ci-dessous) : on sait qui a changé quoi.

## Traçabilité : qui a créé et modifié

Les fiches de personnes, les adhésions et les paiements portent `cree_par` et `modifie_par` : la personne du compte connecté qui les a créés et modifiés pour la dernière fois (avec `cree_le` et `modifie_le`). L'API pose à chaque requête le réglage de session `app.utilisateur` (la personne du jeton, `EventListener/AuteurDeLaRequete`) et des déclencheurs de la base (`annuaire.maj_auteur`) le lisent : tout ce qui écrit est tracé, par l'ORM comme par une requête directe, sans que chaque contrôleur y pense. Sans utilisateur (ligne de commande, reprise de données) ou avec un jeton dont la personne n'a pas de fiche, l'auteur reste vide ; une modification sans utilisateur garde le dernier auteur connu. Les lignes saisies avant cette mise en place n'ont pas d'auteur. La fusion de doublons fait passer les auteurs que l'absorbée a été à la fiche gardée. `GET /api/personnes/{id}/tracabilite` (administration seulement) donne, pour la fiche, ses adhésions et ses paiements, qui a créé et modifié, et quand ; l'écran l'affiche sous « Traçabilité ».

## Couleurs des organisateurs

Une organisation JaXaJ ou une fiche de structure (club, association) a des **couleurs** : une principale, puis jusqu'à trois **bandes** (le Béarn : jaune, avec des bandes rouge et bleue ; Euskadi : rouge, avec des bandes blanche et verte), et la **couleur du texte** posé dessus (noir, blanc ou choisie automatiquement). Elles identifient l'organisateur partout : listes d'événements, étiquettes, image du calendrier. Sans couleur propre, une structure prend celles de la première structure dont elle dépend qui en a (une association du MC des Gaves, qui dépend du Béarn, est jaune). `PUT /api/structures/{id}/couleurs` les écrit (administration seulement) ; une liste vide les retire. Couleurs au format `#RRGGBB` en majuscules, quatre au plus ; les trois organisations de départ ont les leurs (`sql/02_reference.sql`).

## Lien « membre de »

Un lien (`annuaire.lien_membre`) rattache une **fiche de personne** à un **groupe** (fiche de type artiste) ou à une **structure** (club, association) dont elle fait partie : on garde la fiche individuelle, saisie avant ou à côté du collectif, et on la rattache. Rôle (chant, trésorier…), début et fin sont facultatifs ; une personne peut appartenir à plusieurs groupes et structures, et un groupe a plusieurs membres. Ce n'est ni la famille, ni « dépend de » (qui relie des structures entre elles), ni un groupe d'alliance, ni une adhésion à JaXaJ (celles-ci gardent leurs règles et leur tarif). `GET /api/personnes/{id}/appartenances` donne les deux sens (`membreDe` depuis une personne, `membres` depuis un groupe) ; `POST /api/liens-membre`, `PATCH` et `DELETE /api/liens-membre/{id}` l'écrivent. On voit les groupes d'une personne avec le détail de sa fiche ; la liste des membres d'un groupe ne nomme que les personnes qu'on voit. On crée un lien depuis une personne dont on voit le détail, vers un groupe ou une structure qu'on voit. Une fusion de doublons fait passer les liens à la fiche gardée, sans doublon.

## Lien famille

Un lien (`annuaire.lien_famille`) dit qu'une personne est **de la famille d'un membre** (nature libre : conjointe, fils…). Il donne à cette personne le niveau « famille » pour les événements ; sans ce lien, une personne est un support ponctuel classique, donc du public. Le lien relie deux fiches de personnes, n'a pas de dates : le niveau se déduit à la lecture de l'adhésion en cours du membre. `GET /api/personnes/{id}/famille` donne les deux sens (« de la famille de », « sa famille ») ; `POST /api/liens-famille` et `DELETE /api/liens-famille/{id}` l'écrivent. C'est une information personnelle : on la voit avec le détail de la fiche, et on n'en nomme l'autre personne que si on la voit elle-même.

## Doublons et fusion

`GET /api/doublons` (administration, service `Doublons`) regroupe les fiches qui se ressemblent : même nom et même prénom, sans accents ni majuscules, sans dates de naissance contradictoires ; ou même e-mail ; ou même téléphone, quelle que soit la façon de l'écrire. Les ressemblances s'enchaînent en groupes. `POST /api/doublons/ecarter` déclare que des fiches ne sont pas des doublons (`annuaire.non_doublon`) : elles ne sont plus proposées ensemble, même après une fusion.

**Fusionner** (`POST /api/personnes/{id}/fusion`, `{"absorber": uuid}`) garde la fiche `{id}` et y verse l'autre, qui est supprimée, dans une transaction :

- les champs vides de la fiche gardée (prénom, surnom, naissance) sont complétés, les commentaires mis bout à bout ;
- les rôles, les paiements, les coordonnées et adresses passent à la fiche gardée (les coordonnées identiques ne sont pas dupliquées, les autres deviennent secondaires) ;
- une même adhésion saisie sur les deux fiches (même association, même catégorie, dates qui se recouvrent) est réunie, de la première à la dernière date ; ses cotisations la suivent, et une cotisation présente des deux côtés sur la même période n'est gardée qu'une fois, avec tous ses paiements ;
- les fiches et organisations qui dépendaient de l'absorbée dépendent de la gardée, qui hérite du parent de l'absorbée si elle n'en avait pas ; les liens famille et les liens « membre de » passent à la fiche gardée, sans doublon ;
- la correspondance de la reprise Free (`reprise.free_membre`, si elle existe) suit la fiche gardée.

Refusée, sans rien modifier, si : deux adhésions à la même association se recouvrent avec des catégories différentes ; la fusion ferait une boucle dans « dépend de » ; deux cotisations se chevauchent sans couvrir la même période ; la fiche absorbée a un compte de connexion (l'interface rattache d'abord le compte à la fiche gardée, voir `jaxaj-comptes`). Une fusion est définitive.

`GET /api/homonymes?nom=&prenom=` sert à avertir avant de créer une fiche : il donne le nombre de fiches de même nom, même hors du périmètre de l'utilisateur, et seulement celles qu'il voit.

## Rôles

Un rôle (`annuaire.representation`) est tenu par une personne dans une organisation sur une période : président, vice-président, trésorier, vice-trésorier, secrétaire, sergent d'armes, chef de file, ou représentant. **Un seul titulaire à la fois** par rôle et par organisation, sauf pour « représentant ». Un chevauchement est refusé avec un message qui nomme le titulaire en place (`SansChevauchement`) ; PostgreSQL reste la garantie. Une adhésion de même : une personne n'a qu'une adhésion à la fois par association.

Une fin de mandat se note par la date de fin ; la suppression d'un rôle est réservée à l'administration, pour une saisie erronée.

## Historique corrigeable

Les dates d'une adhésion ou d'un rôle (début, fin) et l'exemption d'une adhésion se corrigent après coup. La suppression d'une adhésion est réservée à l'administration et refusée si elle porte des cotisations. Les adhésions et rôles de la reprise Free ont des dates approximatives : c'est à corriger fiche par fiche.

## Migrations

`sql/01_schema.sql` et `sql/02_reference.sql` donnent toujours une base neuve complète. Les évolutions d'une base existante sont dans `sql/migrations/` (voir son README). Le contrôle automatique rejoue toutes les migrations sur une base neuve : chacune doit y passer sans erreur (`create or replace`, `if not exists`…). Une migration qui échoue à ce contrôle bloque le déploiement avant qu'il ne parte.
