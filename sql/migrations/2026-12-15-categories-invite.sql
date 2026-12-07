-- Club ou association invité(e) : la trace de sa venue, sans cotisation (un club ou une association ne paie pas à l'entrée).
-- Une catégorie par volet : celle d'un chapitre (club) et celle de Productions (événementiel). « Association de chapitre »
-- reste ce qu'elle est : les associations membres de la mère (les chapitres). Rejouable.
insert into adhesion.categorie (code, libelle, membre_club, ordre, volet, cotisation) values
  ('invite',           'Club ou association invité(e)', false, 95, 'club',         'aucune'),
  ('invite_evenement', 'Club ou association invité(e)', false, 75, 'evenementiel', 'aucune')
on conflict (code) do nothing;
