-- Liseré facultatif des couleurs d'un organisateur : une couleur de contour (les Hells Angels : fond blanc, texte
-- rouge, liseré rouge). Rejouable.
alter table annuaire.organisation add column if not exists couleur_liseret text;
alter table annuaire.personne add column if not exists couleur_liseret text;
alter table annuaire.organisation drop constraint if exists organisation_liseret_check;
alter table annuaire.organisation add constraint organisation_liseret_check check (couleur_liseret is null or couleur_liseret ~ '^#[0-9A-F]{6}$');
alter table annuaire.personne drop constraint if exists personne_liseret_check;
alter table annuaire.personne add constraint personne_liseret_check check (couleur_liseret is null or couleur_liseret ~ '^#[0-9A-F]{6}$');
