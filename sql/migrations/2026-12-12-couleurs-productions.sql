-- JaXaJ Productions : l'inverse du Club, blanc avec du texte et un liseré noirs (charte), tant qu'on n'en a pas choisi d'autres.
-- Rejouable.
update annuaire.organisation set couleurs = '{#FFFFFF}', couleur_texte = '#000000', couleur_liseret = '#000000'
 where nom = 'JaXaJ Productions' and couleurs = '{}';
