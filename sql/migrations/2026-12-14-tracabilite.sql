-- Qui a créé et modifié : les fiches de personnes, les adhésions et les paiements portent l'auteur (la personne du compte
-- connecté) de leur création et de leur dernière modification. L'auteur vient du réglage de session `app.utilisateur`,
-- posé par l'API à chaque requête ; sans lui (ligne de commande, reprise de données), il reste vide. Rejouable.
alter table annuaire.personne add column if not exists cree_par uuid references annuaire.personne (id) on delete set null;
alter table annuaire.personne add column if not exists modifie_par uuid references annuaire.personne (id) on delete set null;
alter table adhesion.adhesion add column if not exists cree_par uuid references annuaire.personne (id) on delete set null;
alter table adhesion.adhesion add column if not exists modifie_par uuid references annuaire.personne (id) on delete set null;
alter table adhesion.paiement add column if not exists cree_par uuid references annuaire.personne (id) on delete set null;
alter table adhesion.paiement add column if not exists modifie_par uuid references annuaire.personne (id) on delete set null;
alter table adhesion.paiement add column if not exists modifie_le timestamptz not null default now();

-- La personne qui agit, si sa fiche existe (un jeton d'une personne inconnue n'est pas une erreur : pas d'auteur).
create or replace function annuaire.utilisateur_courant() returns uuid
language sql stable as $$
  select p.id from annuaire.personne p where p.id = nullif(current_setting('app.utilisateur', true), '')::uuid
$$;

create or replace function annuaire.maj_auteur() returns trigger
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

drop trigger if exists auteur on annuaire.personne;
create trigger auteur before insert or update on annuaire.personne for each row execute function annuaire.maj_auteur();
drop trigger if exists auteur on adhesion.adhesion;
create trigger auteur before insert or update on adhesion.adhesion for each row execute function annuaire.maj_auteur();
drop trigger if exists auteur on adhesion.paiement;
create trigger auteur before insert or update on adhesion.paiement for each row execute function annuaire.maj_auteur();
drop trigger if exists maj on adhesion.paiement;
create trigger maj before update on adhesion.paiement for each row execute function annuaire.maj_modifie_le();
