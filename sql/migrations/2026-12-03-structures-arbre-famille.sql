-- Clubs et associations (fiches de type « structure ») : un sous-type (club moto, association,
-- autre) et « dépend de », qui forme un arbre (une association dépend d'un MC, un MC d'un MC au-dessus).
-- Lien famille : une personne est de la famille d'un membre, ce qui lui donne le niveau « famille ».
alter table annuaire.personne add column if not exists sous_type text
  check (sous_type in ('club_moto', 'association', 'autre'));
alter table annuaire.personne add column if not exists depend_de uuid references annuaire.entite (id);

alter table annuaire.personne drop constraint if exists personne_structure_check;
alter table annuaire.personne add constraint personne_structure_check
  check ((sous_type is null and depend_de is null) or type = 'structure');
alter table annuaire.personne drop constraint if exists personne_depend_de_soi_check;
alter table annuaire.personne add constraint personne_depend_de_soi_check check (depend_de is distinct from id);

-- Pas de boucle : une structure ne dépend pas, même de loin, d'une de ses descendantes. Seules les
-- fiches « structure » peuvent former une boucle (une organisation ne pointe jamais vers une fiche).
create or replace function annuaire.refuser_boucle_depend_de() returns trigger
language plpgsql as $$
begin
  if new.depend_de is not null and exists (
    with recursive ascendants(id) as (
      select new.depend_de
      union
      select p.depend_de from annuaire.personne p join ascendants a on p.id = a.id where p.depend_de is not null
    )
    select 1 from ascendants where id = new.id
  ) then
    raise exception 'Boucle : une structure ne peut pas dépendre d''une de ses descendantes' using errcode = '23514';
  end if;
  return new;
end
$$;
drop trigger if exists depend_de_sans_boucle on annuaire.personne;
create trigger depend_de_sans_boucle before insert or update of depend_de on annuaire.personne
  for each row execute function annuaire.refuser_boucle_depend_de();

create table if not exists annuaire.lien_famille (
  id          uuid primary key default gen_random_uuid(),
  personne_id uuid not null references annuaire.personne (id) on delete cascade,  -- de la famille de…
  membre_id   uuid not null references annuaire.personne (id) on delete cascade,  -- … ce membre
  nature      text,  -- conjointe, fils, parent… (libre)
  cree_le     timestamptz not null default now(),
  unique (personne_id, membre_id),
  check (personne_id <> membre_id)
);
create index if not exists lien_famille_membre on annuaire.lien_famille (membre_id);
