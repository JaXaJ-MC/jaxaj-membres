-- Groupes (alliances, réseaux) : un regroupement de clubs, d'associations et de chapitres, qui sert
-- de filtre (« tous les événements des clubs Jokers »). Ce n'est pas une organisation et il n'est pas
-- dans l'arbre « dépend de » : ses membres ne dépendent pas de lui. L'appartenance a des dates
-- facultatives (début ou fin vides = inconnu).
create table if not exists annuaire.groupe (
  id          uuid primary key default gen_random_uuid(),
  nom         text not null unique,
  commentaire text,
  cree_le     timestamptz not null default now()
);

create table if not exists annuaire.appartenance (
  id        uuid primary key default gen_random_uuid(),
  groupe_id uuid not null references annuaire.groupe (id) on delete cascade,
  entite_id uuid not null references annuaire.entite (id) on delete cascade,
  periode   daterange not null default '(,)',
  cree_le   timestamptz not null default now(),
  check (not isempty(periode)),
  exclude using gist (groupe_id with =, entite_id with =, periode with &&)
);
create index if not exists appartenance_entite on annuaire.appartenance (entite_id);

-- L'alliance des clubs Jokers : JaXaJ MC et ses chapitres en font partie.
insert into annuaire.groupe (nom, commentaire)
select 'Clubs Jokers', 'Alliance de MC. Chaque chapitre ou pays organise à tour de rôle, chaque année, un événement de l''alliance.'
where not exists (select 1 from annuaire.groupe where nom = 'Clubs Jokers');
insert into annuaire.appartenance (groupe_id, entite_id)
select g.id, o.id
from annuaire.groupe g
join annuaire.organisation o on o.nom in ('JaXaJ MC', 'JaXaJ MC Béarn', 'JaXaJ MC Euskadi')
where g.nom = 'Clubs Jokers'
  and not exists (select 1 from annuaire.appartenance a where a.groupe_id = g.id and a.entite_id = o.id);
