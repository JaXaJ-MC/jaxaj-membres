-- Une organisation (la mère, un chapitre) peut dépendre d'une fiche de club ou d'association, pas
-- seulement d'une autre organisation : parent_id vise l'entité. La garde contre les boucles suit
-- l'arbre à travers les deux tables.
alter table annuaire.organisation drop constraint if exists organisation_parent_id_fkey;
alter table annuaire.organisation add constraint organisation_parent_id_fkey
  foreign key (parent_id) references annuaire.entite (id);

-- « Dépend de », pour une fiche structure (depend_de) comme pour une organisation (parent_id) : l'arbre
-- traverse les deux tables. Pas de boucle : on ne dépend pas, même de loin, d'une de ses descendantes.
create or replace function annuaire.parent_de(p_id uuid) returns uuid
language sql stable as $$
  select coalesce((select depend_de from annuaire.personne where id = p_id),
                  (select parent_id from annuaire.organisation where id = p_id))
$$;

create or replace function annuaire.refuser_boucle_depend_de() returns trigger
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
drop trigger if exists depend_de_sans_boucle on annuaire.personne;
create trigger depend_de_sans_boucle before insert or update of depend_de on annuaire.personne
  for each row execute function annuaire.refuser_boucle_depend_de();

create or replace function annuaire.refuser_boucle_parent_organisation() returns trigger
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
drop trigger if exists parent_sans_boucle on annuaire.organisation;
create trigger parent_sans_boucle before insert or update of parent_id on annuaire.organisation
  for each row execute function annuaire.refuser_boucle_parent_organisation();