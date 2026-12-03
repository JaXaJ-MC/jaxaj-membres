-- Lien « membre de » : une personne fait partie d'un groupe (artiste) ou d'une structure (club, association),
-- sans que sa fiche change : on garde la fiche individuelle, venue avant ou à côté du collectif. Début, fin et
-- rôle sont facultatifs. Distinct de la famille, de « dépend de » (structures entre elles), des groupes (alliances)
-- et des adhésions JaXaJ.
create table if not exists annuaire.lien_membre (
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
create index if not exists lien_membre_collectif on annuaire.lien_membre (collectif_id);
