<?php

/**
 * Ouvertures de gares au jour corrigées d'après l'article de la gare ou de la ligne, relevées par le contrôle
 * des invariants stations.opened_before_lines et stations.ohm_opened_before_lines (chantier « invariants-gares-nuit »,
 * 23/11/2026, rapport storage/app/reports/agents/aprem-2111/invariants-gares-nuit.md). Mêmes entrées que
 * gares_dates_articles.php (action « add », type « opening », source « correction »), incluses par
 * gares_corrections.php. Gares dont la date vient d'OpenStreetMap, d'OpenHistoricalMap ou de Wikidata (pas d'une
 * entrée de gares_dates_articles.php) : les autres corrections du chantier modifient directement ces entrées.
 *
 * Pas de tiret long dans les textes (consigne éditoriale).
 *
 * @return list<array<string, mixed>>
 */
$wp = fn (string $title, int $oldid) => 'https://fr.wikipedia.org/w/index.php?title='.rawurlencode(str_replace(' ', '_', $title)).'&oldid='.$oldid;

return array_map(fn (array $g) => [
    'station' => ['name' => $g[0], 'wikidata' => $g[1]],
    'action' => 'add',
    'type' => 'opening',
    'date' => $g[4],
    'precision' => 'day',
    'source_url' => $wp($g[2], $g[3]),
    'quote' => $g[5],
    'reason' => $g[6],
], [
    ['Andrézieux', 'Q3095632', 'Gare d\'Andrézieux', 230262788, '1864-06-15', 'Mise en service : 15 juin 1864',
        'gare actuelle (PLM) ; l\'objet OpenHistoricalMap « Gare d\'Andrézieux » (2 mai 1827, essais de la première ligne de Saint-Étienne à Andrézieux) est l\'ancienne gare de cette ligne, remplacée en 1864 : la date de 1827 précédait de trente-sept ans la section où tombe la gare'],
    ['Cergy-St-Christophe', 'Q1617169', 'Gare de Cergy-Saint-Christophe', 236159249, '1985-09-29', 'La gare de Cergy-Saint-Christophe est mise en service le 29 septembre 1985 par la Société nationale des chemins de fer français (SNCF), lorsqu\'elle ouvre à l\'exploitation le premier prolongement de la ligne de la bifurcation de Neuville à Cergy-Préfecture.',
        'le 22 septembre 1985 d\'OpenStreetMap n\'a pas de source ; l\'article de la gare (infobox et texte) donne le 29'],
    ['Noyon', 'Q1826892', 'Gare de Noyon', 241488734, '1849-02-25', 'Celle-ci fut inaugurée le 25 février 1849, par le prince-président Louis-Napoléon Bonaparte.',
        'la date de Wikidata (25 février 1848) porte une année fausse : la gare provisoire est établie en 1849 (première locomotive à Noyon le 30 janvier 1849), la section Compiègne - Noyon ouvre en février 1849'],
    ['Amélie-les-Bains', 'Q82925388', 'Gare d\'Amélie-les-Bains', 231707538, '1898-06-26', 'La gare d\'Amélie-les-Bains est mise en service le 26 juin 1898 par la Compagnie du Midi, lorsqu\'elle ouvre à l\'exploitation la dernière section de la ligne d\'Elne à Arles-sur-Tech, entre Céret et Arles-sur-Tech.',
        'la date de Wikidata (18 août 1889) est l\'ouverture d\'Elne à Céret : la gare est sur la dernière section, Céret - Arles-sur-Tech, ouverte le 26 juin 1898 (chronologie de la ligne)'],
    // Chantier invariants-gares (23/11/2026, rapport storage/app/reports/agents/aprem-2111/invariants-gares.md) : gares
    // relevées après les ouvertures de sections datées au jour (line_event_corrections_sections_dates.php).
    ['Chamonix-Mont-Blanc', 'Q2250995', 'Ligne de Saint-Gervais-les-Bains-Le Fayet à Vallorcine (frontière)', 240212251, '1901-07-25',
        'la section Le Fayet - Chamonix est inaugurée le 12 juillet 1901. Elle ouvre au public le 25 juillet ; un grand succès commercial s\'ensuit.',
        'ouverture au public de la section du Fayet à Chamonix, dont la gare est le terminus ; le 12 juillet 1901 de l\'infobox de l\'article de la gare (oldid 232825289) est l\'inauguration (« La gare d\'origine, inaugurée le 12 juillet 1901 »), comme pour la gare des Houches, mise en service le 25 juillet 1901'],
    ['Nuits-sous-Ravières', 'Q2360723', 'Ligne de Paris-Lyon à Marseille-Saint-Charles', 241214704, '1851-06-22',
        'L\'inauguration de la section de ligne de Tonnerre à Dijon eut lieu le 1 juin 1851 et l\'ouverture au public le 22 juin 1851.',
        'la gare est sur la section de Tonnerre à Dijon (PK 224,8) ; l\'article de la gare (oldid 240915301) : « La section de Tonnerre à Dijon de la ligne de Paris à Lyon est mise en service par la compagnie éponyme en juin 1851 ». Remplace l\'année 1849 de Wikidata (ouverture de Paris à Tonnerre, avant la gare)'],
    // Chantier invariants-gares du 10/12/2026 (rapport storage/app/reports/agents/jour-1012/invariants-gares.md) : la date de la gare
    // contredisait celle de l'article de sa ligne ; la meilleure source l'emporte (article de la ligne, qui cite le Journal officiel,
    // Palau ou les rapports du conseil général, et accord des gares voisines de la même section).
    ['Monthermé', 'Q3097079', 'Ligne de Soissons à Givet', 238979443, '1862-04-28', 'De Nouzonville à Givet, le 28 avril 1862.',
        'l\'article de la gare (le 16 avril 1862) reprend la date de la section de Soissons à Reims ; la section de Nouzonville à Givet, qui porte la gare, ouvre le 28 avril 1862'],
    ['Deville', 'Q3096359', 'Ligne de Soissons à Givet', 238979443, '1862-04-28', 'De Nouzonville à Givet, le 28 avril 1862.',
        'l\'article de la gare (le 16 avril 1862) reprend la date de la section de Soissons à Reims ; la section de Nouzonville à Givet, qui porte la gare, ouvre le 28 avril 1862'],
    ['Revin', 'Q3097401', 'Ligne de Soissons à Givet', 238979443, '1862-04-28', 'De Nouzonville à Givet, le 28 avril 1862.',
        'l\'article de la gare (le 16 avril 1862) reprend la date de la section de Soissons à Reims ; la section de Nouzonville à Givet, qui porte la gare, ouvre le 28 avril 1862'],
    ['Niederbronn-les-Bains', 'Q1105334', 'Ligne de Haguenau à Hargarten - Falck', 240341960, '1864-12-19',
        'La section Haguenau - Niederbronn-les-Bains a été mise en service le 19 décembre 1864',
        'l\'article de la gare (le 19 septembre 1864) est seul de la section : les gares voisines (Mertzwiller, Mietesheim, Gundershoffen, Reichshoffen-Usines, Reichshoffen-Ville) et l\'article de la ligne, qui cite les rapports du conseil général, donnent le 19 décembre 1864'],
    ['Vézelise', 'Q3098048', 'Ligne de Jarville-la-Malgrange à Mirecourt', 235342174, '1872-11-18',
        'Cette section a été ouverte à l\'exploitation le 18 novembre 1872',
        'l\'article de la gare (le 11 novembre 1872) contredit celui de la ligne, qui cite les rapports du conseil général de Meurthe-et-Moselle (année 1873) : mise en service de Nancy à Vézelise le 18 novembre 1872'],
    ['Curchy-Dreslincourt', 'Q2240322', 'Gare de Ham (Somme)', 236978543, '1867-07-01',
        'Elle met en service la section d\'Amiens à Tergnier via la gare de Ham',
        'la date de Wikidata (1er juin 1867, sans article de la gare daté) précède d\'un mois la mise en service de la section d\'Amiens à Tergnier (1er juillet 1867, article de la gare de Ham)'],
]);
