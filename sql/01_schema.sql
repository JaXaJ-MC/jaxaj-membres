-- Gestion des membres JaXaJ MC : schéma PostgreSQL (13 ou plus).
--
-- Deux schémas, propriété de l'application « membres » :
--   annuaire  : les personnes physiques et morales, leurs coordonnées, qui représente qui
--   adhesion  : les adhésions aux associations, les tarifs, les cotisations et les paiements
--
-- Conventions communes à toutes les applications du club :
--   - chaque entité a un identifiant UUID stable, que les autres applications utilisent
--     pour y faire référence (jamais un identifiant interne ou un nom) ;
--   - on historise par des périodes (daterange) au lieu d'écraser : statut, tarif, fonction ;
--   - les tables portent cree_le et modifie_le.

create extension if not exists btree_gist;  -- contraintes d'exclusion sur (uuid, daterange)
create extension if not exists unaccent;    -- recherche sans accents

create schema annuaire;
create schema adhesion;

-- Texte normalisé pour la recherche : minuscules, sans accents (« José » → « jose »).
create function annuaire.normaliser(t text) returns text
language sql immutable parallel safe as $$
  select lower(public.unaccent('public.unaccent'::regdictionary, coalesce(t, '')))
$$;

create function annuaire.maj_modifie_le() returns trigger
language plpgsql as $$
begin
  new.modifie_le := now();
  return new;
end
$$;

-- ---------------------------------------------------------------- annuaire

-- Toute personne, physique ou morale. Les adhésions et les coordonnées pointent ici, ce qui
-- permet à une association d'être membre d'une autre (les chapitres membres de la mère).
create table annuaire.entite (
  id           uuid primary key default gen_random_uuid(),
  nature       text not null check (nature in ('physique', 'morale')),
  cree_le      timestamptz not null default now(),
  modifie_le   timestamptz not null default now(),
  anonymise_le timestamptz,  -- RGPD : données personnelles effacées, l'historique reste
  unique (id, nature)
);

-- Couleurs d'organisateur : au plus quatre, au format #RRGGBB en majuscules.
create function annuaire.couleurs_valides(p_couleurs text[]) returns boolean
language sql immutable as $$
  select cardinality(p_couleurs) <= 4 and not exists (select 1 from unnest(p_couleurs) c where c !~ '^#[0-9A-F]{6}$')
$$;

create table annuaire.personne (
  id             uuid primary key default gen_random_uuid(),
  nature         text not null default 'physique' check (nature = 'physique'),
  nom            text not null,
  prenom         text,
  surnom         text,  -- nom de route
  type           text not null default 'personne'  -- personne, artiste (ou groupe), structure (club, association)
                   check (type in ('personne', 'artiste', 'structure')),
  statut         text not null default 'actif'  -- disparu : décédé(e), ou n'existe plus ; hors de la liste courante
                   check (statut in ('actif', 'disparu')),
  disparu_le     date,
  sous_type      text check (sous_type in ('club_moto', 'association', 'autre')),  -- structures seulement
  depend_de      uuid references annuaire.entite (id),  -- structures : de qui elles dépendent (arbre)
  date_naissance date,
  commentaire    text,
  couleurs       text[] not null default '{}',  -- structures : couleur principale, puis bandes
  couleur_texte  text,
  couleur_liseret text,  -- contour facultatif
  cree_par       uuid,  -- la personne du compte qui a créé la fiche (clé étrangère ajoutée plus bas)
  modifie_par    uuid,
  recherche      text generated always as (annuaire.normaliser(
                   nom || ' ' || coalesce(prenom, '') || ' ' || coalesce(surnom, ''))) stored,
  cree_le        timestamptz not null default now(),
  modifie_le     timestamptz not null default now(),
  foreign key (id, nature) references annuaire.entite (id, nature) on delete cascade,
  constraint personne_disparu_le_check check (statut = 'disparu' or disparu_le is null),
  constraint personne_structure_check check ((sous_type is null and depend_de is null) or type = 'structure'),
  constraint personne_depend_de_soi_check check (depend_de is distinct from id),
  constraint personne_couleurs_check check (annuaire.couleurs_valides(couleurs) and (couleur_texte is null or couleur_texte ~ '^#[0-9A-F]{6}$')
    and (couleur_liseret is null or couleur_liseret ~ '^#[0-9A-F]{6}$'))
);

-- Lien famille : une personne est de la famille d'un membre, ce qui lui donne le niveau « famille ».
create table annuaire.lien_famille (
  id          uuid primary key default gen_random_uuid(),
  personne_id uuid not null references annuaire.personne (id) on delete cascade,  -- de la famille de…
  membre_id   uuid not null references annuaire.personne (id) on delete cascade,  -- … ce membre
  nature      text,  -- conjointe, fils, parent… (libre)
  cree_le     timestamptz not null default now(),
  unique (personne_id, membre_id),
  check (personne_id <> membre_id)
);
create index lien_famille_membre on annuaire.lien_famille (membre_id);

-- Lien « membre de » : une personne fait partie d'un groupe (artiste) ou d'une structure (club, association),
-- sans que sa fiche change : on garde la fiche individuelle, venue avant ou à côté du collectif. Début, fin et
-- rôle sont facultatifs. Distinct de la famille, de « dépend de » (structures entre elles), des groupes (alliances)
-- et des adhésions JaXaJ.
create table annuaire.lien_membre (
  id          uuid primary key default gen_random_uuid(),
  personne_id  uuid not null references annuaire.personne (id) on delete cascade,  -- la personne…
  collectif_id uuid not null references annuaire.personne (id) on delete cascade,  -- … membre de ce groupe ou de cette structure
  role        text,                 -- chanteur, bassiste, trésorier… (libre)
  debut       date,
  fin         date,
  cree_le     timestamptz not null default now(),
  unique (personne_id, collectif_id),
  check (personne_id <> collectif_id),
  check (debut is null or fin is null or fin >= debut)
);
create index lien_membre_collectif on annuaire.lien_membre (collectif_id);

create table annuaire.organisation (
  id          uuid primary key default gen_random_uuid(),
  nature      text not null default 'morale' check (nature = 'morale'),
  nom         text not null,
  sigle       text,
  genre       text not null check (genre in
                ('association_jaxaj', 'club_moto', 'association', 'entreprise', 'autre')),
  parent_id   uuid references annuaire.entite (id),  -- de qui elle dépend : la mère d'un chapitre, un club…
  volet       text check (volet in ('club', 'evenementiel')),  -- associations JaXaJ : club ou événementiel
  rna         text,  -- numéro du répertoire national des associations
  siret       text,
  commentaire text,
  couleurs    text[] not null default '{}',  -- couleur principale, puis bandes
  couleur_texte text,
  couleur_liseret text,  -- contour facultatif
  cree_le     timestamptz not null default now(),
  modifie_le  timestamptz not null default now(),
  foreign key (id, nature) references annuaire.entite (id, nature) on delete cascade,
  constraint organisation_couleurs_check check (annuaire.couleurs_valides(couleurs) and (couleur_texte is null or couleur_texte ~ '^#[0-9A-F]{6}$')
    and (couleur_liseret is null or couleur_liseret ~ '^#[0-9A-F]{6}$'))
);

-- « Dépend de », pour une fiche structure (depend_de) comme pour une organisation (parent_id) : l'arbre
-- traverse les deux tables. Pas de boucle : on ne dépend pas, même de loin, d'une de ses descendantes.
create function annuaire.parent_de(p_id uuid) returns uuid
language sql stable as $$
  select coalesce((select depend_de from annuaire.personne where id = p_id),
                  (select parent_id from annuaire.organisation where id = p_id))
$$;

create function annuaire.refuser_boucle_depend_de() returns trigger
language plpgsql as $$
begin
  if new.depend_de is not null and exists (
    with recursive ascendants(id) as (
      select new.depend_de
      union
      select x.p from ascendants a, lateral (select annuaire.parent_de(a.id) as p) x where x.p is not null
    )
    select 1 from ascendants where id = new.id
  ) then
    raise exception 'Boucle : une structure ne peut pas dépendre d''une de ses descendantes' using errcode = '23514';
  end if;
  return new;
end
$$;
create trigger depend_de_sans_boucle before insert or update of depend_de on annuaire.personne
  for each row execute function annuaire.refuser_boucle_depend_de();

create function annuaire.refuser_boucle_parent_organisation() returns trigger
language plpgsql as $$
begin
  if new.parent_id is not null and exists (
    with recursive ascendants(id) as (
      select new.parent_id
      union
      select x.p from ascendants a, lateral (select annuaire.parent_de(a.id) as p) x where x.p is not null
    )
    select 1 from ascendants where id = new.id
  ) then
    raise exception 'Boucle : une organisation ne peut pas dépendre d''une de ses descendantes' using errcode = '23514';
  end if;
  return new;
end
$$;
create trigger parent_sans_boucle before insert or update of parent_id on annuaire.organisation
  for each row execute function annuaire.refuser_boucle_parent_organisation();
-- Paires de fiches qui se ressemblent mais ne sont pas des doublons (homonymes) : la page des
-- doublons ne les propose plus.
create table annuaire.non_doublon (
  a          uuid not null references annuaire.personne (id) on delete cascade,
  b          uuid not null references annuaire.personne (id) on delete cascade,
  cree_le    timestamptz not null default now(),
  primary key (a, b),
  check (a < b)
);

-- Groupes (alliances, réseaux) : un regroupement de clubs, d'associations et de chapitres, qui sert
-- de filtre (« tous les événements des clubs Jokers »). Ce n'est pas une organisation et il n'est pas
-- dans l'arbre « dépend de » : ses membres ne dépendent pas de lui. L'appartenance a des dates
-- facultatives (début ou fin vides = inconnu).
create table annuaire.groupe (
  id          uuid primary key default gen_random_uuid(),
  nom         text not null unique,
  commentaire text,
  cree_le     timestamptz not null default now()
);

create table annuaire.appartenance (
  id        uuid primary key default gen_random_uuid(),
  groupe_id uuid not null references annuaire.groupe (id) on delete cascade,
  entite_id uuid not null references annuaire.entite (id) on delete cascade,
  periode   daterange not null default '(,)',
  cree_le   timestamptz not null default now(),
  check (not isempty(periode)),
  exclude using gist (groupe_id with =, entite_id with =, periode with &&)
);
create index appartenance_entite on annuaire.appartenance (entite_id);

create table annuaire.adresse (
  id          uuid primary key default gen_random_uuid(),
  entite_id   uuid not null references annuaire.entite (id) on delete cascade,
  libelle     text,  -- domicile, siège, local…
  ligne1      text,
  ligne2      text,
  code_postal text,  -- texte : les zéros de tête comptent (01000, 08001)
  ville       text,
  pays        char(2) not null default 'FR' check (pays ~ '^[A-Z]{2}$'),  -- ISO 3166-1
  principale  boolean not null default true,
  cree_le     timestamptz not null default now(),
  modifie_le  timestamptz not null default now()
);
create unique index adresse_une_principale on annuaire.adresse (entite_id) where principale;

create table annuaire.contact (
  id         uuid primary key default gen_random_uuid(),
  entite_id  uuid not null references annuaire.entite (id) on delete cascade,
  type       text not null check (type in ('telephone', 'email', 'site', 'reseau_social')),
  valeur     text not null,
  principal  boolean not null default true,
  cree_le    timestamptz not null default now(),
  modifie_le timestamptz not null default now(),
  check (type <> 'email' or valeur ~ '^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$')
);
create unique index contact_un_principal on annuaire.contact (entite_id, type) where principal;

-- Qui représente quelle organisation, à quel titre et quand : président et trésorier d'une
-- association JaXaJ, ou personne venue sous l'égide de son club ou de son association.
create table annuaire.representation (
  id              uuid primary key default gen_random_uuid(),
  personne_id     uuid not null references annuaire.personne (id) on delete cascade,
  organisation_id uuid not null references annuaire.organisation (id) on delete cascade,
  role            text not null constraint representation_role_check check (role in
                    ('president', 'vice_president', 'tresorier', 'vice_tresorier', 'secretaire',
                     'sergent_armes', 'chef_de_file', 'representant')),
  periode         daterange not null default daterange(current_date, null),
  cree_le         timestamptz not null default now(),
  modifie_le      timestamptz not null default now(),
  -- un seul titulaire à la fois par organisation, sauf pour « représentant »
  exclude using gist (organisation_id with =, role with =, periode with &&)
    where (role <> 'representant')
);

-- ---------------------------------------------------------------- adhesion

-- Catégories de membre : full patch, observateur, suiveur, support, public…
create table adhesion.categorie (
  code        text primary key,
  libelle     text not null,
  membre_club boolean not null,  -- fait partie du club, par opposition au public
  ordre       int not null,
  volet       text not null default 'club' check (volet in ('club', 'evenementiel')),  -- associations où elle s'applique
  cotisation  text not null default 'periodique'  -- périodique : calculée d'après les tarifs
                check (cotisation in ('periodique', 'ponctuelle', 'aucune'))
);

-- Tarifs votés en AG, par catégorie et périodicité. association_id vide : même tarif dans
-- toutes les associations de chapitre.
create table adhesion.tarif (
  id             uuid primary key default gen_random_uuid(),
  categorie      text not null references adhesion.categorie (code),
  association_id uuid references annuaire.organisation (id),
  type_fiche     text check (type_fiche in ('personne', 'artiste', 'structure')),  -- vide : tous les types
  periodicite    text not null check (periodicite in ('mensuelle', 'annuelle', 'ponctuelle')),
  montant        numeric(8, 2) not null check (montant >= 0),
  validite       daterange not null,
  decision       text,  -- « AG du 17 janvier 2026 »
  cree_le        timestamptz not null default now(),
  constraint tarif_pas_de_chevauchement exclude using gist (
    categorie with =,
    (coalesce(association_id, '00000000-0000-0000-0000-000000000000'::uuid)) with =,
    (coalesce(type_fiche, '')) with =,
    periodicite with =,
    validite with &&
  )
);

-- Une adhésion : tel membre (personne ou organisation), à telle association, dans telle
-- catégorie, sur telle période. Passer de suiveur à full patch = clore une adhésion et en
-- ouvrir une autre : l'historique est conservé.
create table adhesion.adhesion (
  id             uuid primary key default gen_random_uuid(),
  membre_id      uuid not null references annuaire.entite (id),
  association_id uuid not null references annuaire.organisation (id),
  categorie      text not null references adhesion.categorie (code),
  periode        daterange not null,
  au_titre_de    uuid references annuaire.organisation (id),  -- club ou association représenté
  commentaire    text,
  exemption      text,  -- motif d'exemption de cotisation (statuts…) : cotisations gratuites
  cree_le        timestamptz not null default now(),
  modifie_le     timestamptz not null default now(),
  cree_par       uuid references annuaire.personne (id) on delete set null,
  modifie_par    uuid references annuaire.personne (id) on delete set null,
  check (not isempty(periode)),
  exclude using gist (membre_id with =, association_id with =, periode with &&)
);

-- Ce qui est dû pour une période (un mois, une année, un événement). Gratuite : rien à payer.
create table adhesion.cotisation (
  id             uuid primary key default gen_random_uuid(),
  adhesion_id    uuid not null references adhesion.adhesion (id) on delete cascade,
  periode        daterange not null,
  montant        numeric(8, 2) not null check (montant >= 0),
  tarif_id       uuid references adhesion.tarif (id),
  gratuite       boolean not null default false,
  motif_gratuite text,
  calculee       boolean not null default false,  -- créée par « Calculer les cotisations », recalculable
  cree_le        timestamptz not null default now(),
  check (not gratuite or montant = 0),
  check (not isempty(periode)),
  exclude using gist (adhesion_id with =, periode with &&)
);

create table adhesion.paiement (
  id            uuid primary key default gen_random_uuid(),
  payeur_id     uuid references annuaire.entite (id),
  encaisse_par  uuid not null references annuaire.organisation (id),  -- association qui encaisse
  montant       numeric(8, 2) not null check (montant > 0),
  date_paiement date not null default current_date,
  moyen         text not null check (moyen in
                  ('especes', 'cheque', 'virement', 'carte', 'en_ligne', 'autre')),
  reference     text,  -- numéro de chèque, identifiant de transaction…
  cree_le       timestamptz not null default now(),
  modifie_le    timestamptz not null default now(),
  cree_par      uuid references annuaire.personne (id) on delete set null,
  modifie_par   uuid references annuaire.personne (id) on delete set null
);

-- Affectation d'un paiement à une ou plusieurs cotisations (trois mois payés d'un coup…).
create table adhesion.reglement (
  paiement_id   uuid not null references adhesion.paiement (id) on delete cascade,
  cotisation_id uuid not null references adhesion.cotisation (id) on delete cascade,
  montant       numeric(8, 2) not null check (montant > 0),
  primary key (paiement_id, cotisation_id)
);

-- ---------------------------------------------------------------- entité créée d'office

-- Insérer une personne ou une organisation crée sa ligne dans annuaire.entite : une appli
-- n'a pas à s'en soucier.
create function annuaire.creer_entite() returns trigger
language plpgsql as $$
begin
  insert into annuaire.entite (id, nature) values (new.id, new.nature) on conflict (id) do nothing;
  return new;
end
$$;

create trigger entite before insert on annuaire.personne
  for each row execute function annuaire.creer_entite();
create trigger entite before insert on annuaire.organisation
  for each row execute function annuaire.creer_entite();

-- ---------------------------------------------------------------- dates de modification

create trigger maj before update on annuaire.entite
  for each row execute function annuaire.maj_modifie_le();
create trigger maj before update on annuaire.personne
  for each row execute function annuaire.maj_modifie_le();
create trigger maj before update on annuaire.organisation
  for each row execute function annuaire.maj_modifie_le();
create trigger maj before update on annuaire.adresse
  for each row execute function annuaire.maj_modifie_le();
create trigger maj before update on annuaire.contact
  for each row execute function annuaire.maj_modifie_le();
create trigger maj before update on annuaire.representation
  for each row execute function annuaire.maj_modifie_le();
create trigger maj before update on adhesion.adhesion
  for each row execute function annuaire.maj_modifie_le();

alter table annuaire.personne add constraint personne_cree_par_fkey foreign key (cree_par) references annuaire.personne (id) on delete set null;
alter table annuaire.personne add constraint personne_modifie_par_fkey foreign key (modifie_par) references annuaire.personne (id) on delete set null;

-- Qui a créé et modifié : l'auteur vient du réglage de session `app.utilisateur`, posé par l'API à chaque requête ; sans lui
-- (ligne de commande, reprise de données), il reste vide.
-- La personne qui agit, si sa fiche existe (un jeton d'une personne inconnue n'est pas une erreur : pas d'auteur).
create function annuaire.utilisateur_courant() returns uuid
language sql stable as $$
  select p.id from annuaire.personne p where p.id = nullif(current_setting('app.utilisateur', true), '')::uuid
$$;

create function annuaire.maj_auteur() returns trigger
language plpgsql as $$
declare v_auteur uuid := annuaire.utilisateur_courant();
begin
  if tg_op = 'INSERT' then
    new.cree_par := coalesce(new.cree_par, v_auteur);
    new.modifie_par := coalesce(new.modifie_par, v_auteur);
  elsif new.modifie_par is not distinct from old.modifie_par then
    -- Une modification sans utilisateur (maintenance) garde le dernier auteur connu ; un changement explicite est respecté
    -- (la fusion de doublons rattache les auteurs à la fiche gardée).
    new.modifie_par := coalesce(v_auteur, old.modifie_par);
  end if;
  return new;
end
$$;

create trigger auteur before insert or update on annuaire.personne for each row execute function annuaire.maj_auteur();
create trigger auteur before insert or update on adhesion.adhesion for each row execute function annuaire.maj_auteur();
create trigger auteur before insert or update on adhesion.paiement for each row execute function annuaire.maj_auteur();
create trigger maj before update on adhesion.paiement for each row execute function annuaire.maj_modifie_le();

-- ---------------------------------------------------------------- création simplifiée

create function annuaire.creer_personne(p_nom text, p_prenom text default null,
                                        p_date_naissance date default null)
returns uuid language plpgsql as $$
declare v_id uuid;
begin
  insert into annuaire.entite (nature) values ('physique') returning id into v_id;
  insert into annuaire.personne (id, nom, prenom, date_naissance)
    values (v_id, p_nom, p_prenom, p_date_naissance);
  return v_id;
end
$$;

create function annuaire.creer_organisation(p_nom text, p_genre text,
                                            p_parent uuid default null)
returns uuid language plpgsql as $$
declare v_id uuid;
begin
  insert into annuaire.entite (nature) values ('morale') returning id into v_id;
  insert into annuaire.organisation (id, nom, genre, parent_id) values (v_id, p_nom, p_genre, p_parent);
  return v_id;
end
$$;

-- ---------------------------------------------------------------- lecture

-- État de chaque cotisation : montant réglé et solde.
create view adhesion.cotisation_etat as
select c.*,
       a.membre_id,
       a.association_id,
       a.categorie,
       coalesce(r.regle, 0) as regle,
       c.montant - coalesce(r.regle, 0) as solde,
       c.gratuite or coalesce(r.regle, 0) >= c.montant as a_jour
from adhesion.cotisation c
join adhesion.adhesion a on a.id = c.adhesion_id
left join (select cotisation_id, sum(montant) as regle
           from adhesion.reglement group by cotisation_id) r on r.cotisation_id = c.id;

-- Contrôle d'accès : le membre a-t-il, à cette date, une cotisation réglée (ou gratuite)
-- auprès de l'une des associations données (toutes si vide) ?
create function adhesion.droit_acces(p_membre uuid, p_jour date default current_date,
                                     p_associations uuid[] default null)
returns boolean language sql stable as $$
  select exists (
    select 1 from adhesion.cotisation_etat
    where membre_id = p_membre
      and periode @> p_jour
      and a_jour
      and (p_associations is null or association_id = any (p_associations))
  )
$$;

-- Tarif applicable à une date.
create function adhesion.tarif_applicable(p_categorie text, p_periodicite text,
                                          p_jour date default current_date,
                                          p_association uuid default null,
                                          p_type text default null)
returns adhesion.tarif language sql stable as $$
  select * from adhesion.tarif
  where categorie = p_categorie
    and periodicite = p_periodicite
    and validite @> p_jour
    and (association_id = p_association or association_id is null)
    and (type_fiche = p_type or type_fiche is null)
  order by type_fiche nulls last, association_id nulls last  -- le plus précis l'emporte
  limit 1
$$;
