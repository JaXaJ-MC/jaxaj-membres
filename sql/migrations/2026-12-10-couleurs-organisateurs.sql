-- Couleurs d'une organisation ou d'une fiche de structure : la première est la couleur principale, les suivantes
-- des bandes (le Béarn : jaune, avec des bandes rouge et bleue), plus la couleur du texte posé dessus. Elles
-- identifient l'organisateur partout (calendrier, listes, étiquettes) ; sans couleur propre, une structure prend celle
-- dont elle dépend. Rejouable.
create or replace function annuaire.couleurs_valides(p_couleurs text[]) returns boolean
language sql immutable as $$
  select cardinality(p_couleurs) <= 4 and not exists (select 1 from unnest(p_couleurs) c where c !~ '^#[0-9A-F]{6}$')
$$;

alter table annuaire.organisation add column if not exists couleurs text[] not null default '{}';
alter table annuaire.organisation add column if not exists couleur_texte text;
alter table annuaire.personne add column if not exists couleurs text[] not null default '{}';
alter table annuaire.personne add column if not exists couleur_texte text;

alter table annuaire.organisation drop constraint if exists organisation_couleurs_check;
alter table annuaire.organisation add constraint organisation_couleurs_check
  check (annuaire.couleurs_valides(couleurs) and (couleur_texte is null or couleur_texte ~ '^#[0-9A-F]{6}$'));
alter table annuaire.personne drop constraint if exists personne_couleurs_check;
alter table annuaire.personne add constraint personne_couleurs_check
  check (annuaire.couleurs_valides(couleurs) and (couleur_texte is null or couleur_texte ~ '^#[0-9A-F]{6}$'));

-- Les couleurs de départ des trois organisations, tant qu'on n'en a pas choisi d'autres.
update annuaire.organisation set couleurs = '{#616161}', couleur_texte = '#FFFFFF' where nom = 'JaXaJ MC' and couleurs = '{}';
update annuaire.organisation set couleurs = '{#FFD700,#FF0000,#0000FF}', couleur_texte = '#000000' where nom = 'JaXaJ MC Béarn' and couleurs = '{}';
update annuaire.organisation set couleurs = '{#DC241F,#FFFFFF,#009543}', couleur_texte = '#FFFFFF' where nom = 'JaXaJ MC Euskadi' and couleurs = '{}';
