-- Tarif propre à un type de fiche (personne, artiste, structure = club ou association). Vide : tous
-- les types. Le tarif du type l'emporte sur celui de tous, puis celui de l'association.
alter table adhesion.tarif add column if not exists type_fiche text
  check (type_fiche in ('personne', 'artiste', 'structure'));

-- La contrainte de non-chevauchement tient compte du type (le nom de l'ancienne était généré).
do $$
declare
  c text;
begin
  for c in select conname from pg_constraint where conrelid = 'adhesion.tarif'::regclass and contype = 'x' loop
    execute format('alter table adhesion.tarif drop constraint %I', c);
  end loop;
end
$$;
alter table adhesion.tarif add constraint tarif_pas_de_chevauchement exclude using gist (
  categorie with =,
  (coalesce(association_id, '00000000-0000-0000-0000-000000000000'::uuid)) with =,
  (coalesce(type_fiche, '')) with =,
  periodicite with =,
  validite with &&
);

drop function if exists adhesion.tarif_applicable(text, text, date, uuid);
create or replace function adhesion.tarif_applicable(p_categorie text, p_periodicite text,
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

-- Historiquement, les clubs et associations ne paient pas d'adhésion : tarif à 0 €, à borner ou
-- remplacer dans l'écran Tarifs le jour où ça change.
insert into adhesion.tarif (categorie, type_fiche, periodicite, montant, validite, decision)
select 'adherent', 'structure', 'annuelle', 0, '[2009-01-01,)', 'Clubs et associations : pas de cotisation (historique)'
where exists (select 1 from adhesion.categorie where code = 'adherent')
  and not exists (select 1 from adhesion.tarif where categorie = 'adherent' and type_fiche = 'structure');
