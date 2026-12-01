# Membres JaXaJ MC

Annuaire, adhésions, cotisations et contrôle d'accès du club JaXaJ MC. Première application de l'outil de gestion du club ; les autres (agenda, événements…) s'appuieront sur ses données.

- `docs/modele.md` : le modèle de données, les choix et les questions ouvertes.
- `docs/regles-metier.md` : volets et catégories, tarifs, calcul des cotisations, adhésion principale, types de fiche, complétude, doublons, rôles.
- `docs/droits.md` : qui voit qui et qui écrit quoi, les capacités à donner une par une.
- `sql/01_schema.sql` : schémas `annuaire` et `adhesion` (PostgreSQL 13 ou plus).
- `sql/02_reference.sql` : associations JaXaJ, catégories de membre, tarifs.
- `sql/migrations/` : évolutions du schéma pour une base existante (voir son README) ; `01_schema.sql` reste toujours complet et à jour.
- `reprise/reprise_free.py` : reprise de l'ancienne base MySQL (Free, 2009-2020). Usage : `reprise_free.py <export.sql> <dossier de sortie>` ; la sortie contient des données personnelles et ne doit jamais être versionnée.

- `api/` : l'API (Symfony 7.4 LTS, API Platform, Doctrine), PHP 8.4, sécurisée par les jetons de l'appli comptes ; voir `api/README.md`. Le schéma SQL reste la référence : Doctrine lit les tables, il ne les crée pas.

Pour créer une base de test : `createdb jaxaj && psql -d jaxaj -f sql/01_schema.sql -f sql/02_reference.sql`.
