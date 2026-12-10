<?php

/**
 * Cas légitimes écartés des invariants de App\Services\DataInvariants (forme et règles : App\Services\InvariantExceptions).
 * Relecture du 23/11/2026 (chantier « invariants-gares-nuit », rapport
 * storage/app/reports/agents/aprem-2111/invariants-gares-nuit.md). Une entrée par invariant et par slug ; la donnée est juste
 * ou ne peut pas être tranchée, c'est la règle qui ne la comprend pas.
 *
 * Pas de tiret long dans les textes (consigne éditoriale).
 *
 * @return list<array{invariant: string, slug: string, reason: string, source_url: string, reviewed_at: string}>
 */
$wp = fn (string $title, int $oldid) => 'https://fr.wikipedia.org/w/index.php?title='.rawurlencode(str_replace(' ', '_', $title)).'&oldid='.$oldid;
$day = '2026-11-23';
$before = 'stations.opened_before_lines';
$offSection = 'stations.ohm_opened_off_section';
$ohmBefore = 'stations.ohm_opened_before_lines';
$day2 = '2026-12-10';

$sceaux = $wp('Ligne de Sceaux', 240177929);
$sceauxReason = 'la ligne de Sceaux est inaugurée le 7 juin 1846 et ouverte au public le 23 juin (article de la ligne) ; les articles des gares donnent l\'une ou l\'autre de ces deux dates : inauguration distincte de l\'ouverture au public';

return [
    // ── Gares ouvertes avant leur ligne : inauguration distincte de l'ouverture au public, ou gare d'une ligne plus ancienne ──
    ['invariant' => $before, 'slug' => 'chalons-en-champagne', 'source_url' => $wp('Gare de Châlons-en-Champagne', 241435050), 'reviewed_at' => $day,
        'reason' => 'la section Épernay - Châlons est inaugurée le 6 novembre 1849 (général Cavaignac) ; « quatre jours plus tard la liaison entre Châlons et Paris devient quotidienne », le 10 novembre, date de l\'événement de la ligne'],
    ['invariant' => $before, 'slug' => 'arcueil-cachan', 'source_url' => $sceaux, 'reviewed_at' => $day, 'reason' => $sceauxReason],
    ['invariant' => $before, 'slug' => 'denfert-rochereau', 'source_url' => $sceaux, 'reviewed_at' => $day, 'reason' => $sceauxReason],
    ['invariant' => $before, 'slug' => 'aimargues', 'source_url' => $wp('Gare d\'Aimargues', 229439135), 'reviewed_at' => $day,
        'reason' => 'la gare est mise en service le 27 janvier 1868 avec la ligne d\'Arles à Lunel, rattachée sans PK (ligne de Lunel à Aimargues) ; la ligne de Saint-Césaire à Aigues-Mortes, seule ligne à PK, ouvre le 19 mai 1873 en tronc commun avec elle'],
    ['invariant' => $before, 'slug' => 'balbigny', 'source_url' => $wp('Gare de Balbigny', 230262798), 'reviewed_at' => $day,
        'reason' => 'la gare est ouverte aux voyageurs « lors de la première circulation sur la ligne le 15 mars 1833 » (ligne d\'Andrézieux à Roanne, antérieure à la section de la ligne de Moret à Lyon-Perrache du 24 novembre 1857 qui la porte aujourd\'hui)'],
    ['invariant' => $before, 'slug' => 'feurs', 'source_url' => $wp('Gare de Feurs', 230262903), 'reviewed_at' => $day,
        'reason' => 'mise en service du 15 mars 1833 (infobox de l\'article), première circulation de la ligne d\'Andrézieux à Roanne, antérieure à la section de la ligne de Moret à Lyon-Perrache du 24 novembre 1857 qui la porte aujourd\'hui'],

    // ── Gares dont la date OpenHistoricalMap est juste mais postérieure à la section de leur PK : halte ou gare nouvelle ──
    ['invariant' => $offSection, 'slug' => 'les-ramassiers', 'source_url' => $wp('Gare des Ramassiers', 234282927), 'reviewed_at' => $day,
        'reason' => 'halte de la ligne de Saint-Agne à Auch « mise en service en 2003 par la SNCF » : créée vingt-six ans après la section de 1877'],
    ['invariant' => $offSection, 'slug' => 'st-martin-du-touch', 'source_url' => $wp('Gare de Saint-Martin-du-Touch', 240370477), 'reviewed_at' => $day,
        'reason' => 'halte de la ligne de Saint-Agne à Auch « mise en service en 2003 par la SNCF » : créée vingt-six ans après la section de 1877'],
    ['invariant' => $offSection, 'slug' => 'le-toec', 'source_url' => $wp('Gare de Saint-Martin-du-Touch', 240370477), 'reviewed_at' => $day,
        'reason' => 'halte de la même ligne de Saint-Agne à Auch, ouverte avec les haltes de Saint-Martin-du-Touch et des Ramassiers en 2003 (pas d\'article propre : Wikidata, 2003) ; la section est de 1877'],
    ['invariant' => $offSection, 'slug' => 'vitrolles-aeroport-marseille-provence', 'source_url' => $wp('Gare de Vitrolles-Aéroport-Marseille-Provence', 240400749), 'reviewed_at' => $day,
        'reason' => '« Ouverte le 14 décembre 2008, elle est inaugurée le 23 janvier 2009 » : nouvelle gare remplaçant l\'ancienne gare de Vitrolles (1847), distincte de celle-ci'],
    ['invariant' => $offSection, 'slug' => 'irigny-yvours', 'source_url' => $wp('Gare d\'Irigny-Yvours', 241247137), 'reviewed_at' => $day,
        'reason' => '« La halte a été mise en service le 9 septembre 2019 » : halte créée sur une section ouverte au XIXe siècle'],
    ['invariant' => $offSection, 'slug' => 'blanzy', 'source_url' => $wp('Gare de Blanzy', 240430075), 'reviewed_at' => $day,
        'reason' => 'halte mise en service en 1897 par le PLM (« halte de Blanzy »), après la section de 1861 de la ligne du Coteau à Montchanin'],
    ['invariant' => $offSection, 'slug' => 'boutheon', 'source_url' => $wp('Gare de Bouthéon', 230262844), 'reviewed_at' => $day,
        'reason' => '« La gare est ouverte le 15 juin 1864 par la Compagnie des chemins de fer de Paris à Lyon et à la Méditerranée » : date juste, la section projetée par PK est antérieure'],
    ['invariant' => $offSection, 'slug' => 'alai', 'source_url' => $wp('Gare d\'Alaï', 236508689), 'reviewed_at' => $day,
        'reason' => '« Ouverte en 1992 » : halte créée sur la ligne de Paray-le-Monial à Givors-Canal, dont la section est de 1910'],
    ['invariant' => $offSection, 'slug' => 'croix-wasquehal', 'source_url' => $wp('Gare de Croix-Wasquehal', 239140331), 'reviewed_at' => $day,
        'reason' => 'gare de marchandises inaugurée le 1er mai 1873, « précédant de quelques mois l\'ouverture de la halte des voyageurs » : gare postérieure à la section de la ligne de Fives à Mouscron (1842)'],

    // ── Chantier invariants-gares du 10/12/2026 (rapport storage/app/reports/agents/jour-1012/invariants-gares.md) : gares dont la date,
    // sourcée par leur article, précède celle de l'événement de section retenu à leur PK. Faits seulement ; les cas non tranchés le disent. ──
    ['invariant' => $before, 'slug' => 'cambrai', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Cambrai&oldid=239527105', 'reviewed_at' => $day2,
        'reason' => '(d) la première station de Cambrai (aujourd\'hui Cambrai-Annexe) est mise en service le 15 juillet 1858 avec la ligne de Busigny à Somain (250000), que VFF ne rattache pas à la gare ; la ligne rattachée (259000) n\'a que la section Épehy - Cambrai du 16 novembre 1876 (OpenHistoricalMap)'],
    ['invariant' => $before, 'slug' => 'tourville', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Tourville&oldid=231688830', 'reviewed_at' => $day2,
        'reason' => '(d) la première gare de Tourville est mise en service le 9 mai 1843 avec la ligne de Paris à Rouen (Paris-Saint-Lazare au Havre, 340000), que VFF ne rattache pas à la gare ; la ligne rattachée (372000) n\'a que la section Serquigny - Oissel du 24 juillet 1865'],
    ['invariant' => $before, 'slug' => 'belle-isle-begard', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Belle-Isle_-_B%C3%A9gard&oldid=235030722', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la gare est mise en service le 19 avril 1865, lors de l\'ouverture du tronçon de Guingamp à Brest (article de la gare, oldid 235030722) ; l\'article de la gare de Brest date l\'inauguration de la première gare le 25 avril 1865 (OpenHistoricalMap : 26 avril). Date de la gare conservée'],
    ['invariant' => $before, 'slug' => 'plounerin', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Ploun%C3%A9rin&oldid=241417266', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la gare est mise en service le 19 avril 1865 (infobox de l\'article, oldid 241417266) ; l\'article de la gare de Brest date l\'inauguration de la première gare le 25 avril 1865 (OpenHistoricalMap : 26 avril). Date de la gare conservée'],
    ['invariant' => $before, 'slug' => 'vendome-villiers-sur-loir', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Vend%C3%B4me_-_Villiers-sur-Loir_TGV&oldid=237321482', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la gare est mise en service le 25 septembre 1990 (infobox de l\'article, oldid 237321482) ; la branche Sud-Ouest de la LGV Atlantique, de Courtalain à Saint-Pierre-des-Corps, est mise en service le 30 septembre 1990 (article de la ligne) : probable inauguration du 25 septembre. Date de la gare conservée'],
    ['invariant' => $before, 'slug' => 'ossun', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_d%27Ossun&oldid=235030562', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la gare est mise en service le 9 avril 1866 (infobox de l\'article, oldid 235030562) ; l\'article de la gare de Lourdes date l\'ouverture de la section de Tarbes à Lourdes le 20 avril 1866. Date de la gare conservée'],
    ['invariant' => $before, 'slug' => 'antibes', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_d%27Antibes&oldid=239894400', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la gare est mise en service le 1er avril 1863 (infobox de l\'article, oldid 239894400) ; l\'article de la ligne de Marseille à Vintimille (d\'après Palau) date l\'ouverture de Les Arcs à Cagnes le 10 avril 1863. Date de la gare conservée'],
    ['invariant' => $before, 'slug' => 'boucoiran', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Boucoiran&oldid=228596236', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la section d\'Alès à Nîmes est mise en service le 1er août 1840 (article de la gare, oldid 228596236) ; l\'article de la ligne d\'Alès à Beaucaire, qui cite le recueil de 1873, date le 19 août 1840 cette section. Date de la gare conservée'],
    ['invariant' => $before, 'slug' => 'st-genies-de-malgoires', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Saint-Geni%C3%A8s-de-Malgoir%C3%A8s&oldid=228595863', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la section d\'Alès à Nîmes est mise en service le 1er août 1840 (article de la gare, oldid 228595863) ; l\'article de la ligne d\'Alès à Beaucaire, qui cite le recueil de 1873, date le 19 août 1840 cette section. Date de la gare conservée'],
    ['invariant' => $before, 'slug' => 'fons-st-mamert', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Fons_-_Saint-Mamert&oldid=228595681', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la section d\'Alès à Nîmes est mise en service le 1er août 1840 (article de la gare, oldid 228595681) ; l\'article de la ligne d\'Alès à Beaucaire, qui cite le recueil de 1873, date le 19 août 1840 cette section. Date de la gare conservée'],
    ['invariant' => $before, 'slug' => 'bolquere-eyne', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Bolqu%C3%A8re_-_Eyne&oldid=238954824', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la gare est mise en service le 18 juillet 1910 (infobox de l\'article), date de l\'inauguration de Villefranche à Mont-Louis ; la section de Mont-Louis à Bourg-Madame, où elle se trouve, est inaugurée le 20 mai 1911 (article de la ligne de Cerdagne). Date de la gare conservée, probablement celle de la section précédente'],
    ['invariant' => $before, 'slug' => 'belleville-villette', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Belleville-Villette&oldid=235030726', 'reviewed_at' => $day2,
        'reason' => '(d) la gare est mise en service le 15 juillet 1856 pour le trafic de marchandises (article de la ligne de Petite Ceinture, oldid 241167819) ; les voyageurs de la Petite Ceinture débutent le 14 juillet 1862 : la section au fret de 1856 n\'a pas d\'événement daté au jour'],
    ['invariant' => $before, 'slug' => 'croix-dhins', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Croix-d%27Hins&oldid=240588260', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : « Elle ouvrit le 7 mai 1841 » (article de la gare, oldid 240588260) ; l\'article de la ligne de Bordeaux à Irun date du 7 juillet 1841 l\'ouverture de la ligne de Bordeaux-Ségur à La Teste. Date de la gare conservée (choix du chantier du 22/11/2026)'],
    ['invariant' => $before, 'slug' => 'cazoules', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Cazoul%C3%A8s&oldid=223772959', 'reviewed_at' => $day2,
        'reason' => '(d) la gare est mise en service le 30 août 1884 avec la section de Souillac (Cazoulès) à Sarlat, d\'une autre ligne (628000, rattachée sans événement d\'ouverture daté) ; la ligne 590000 n\'a que les sections Souillac - Cazoulès (16 juin 1889) et Cazoulès - Cahors (1er juillet 1891)'],
    ['invariant' => $before, 'slug' => 'st-just-sur-loire', 'source_url' => $wp('Ligne de Saint-Étienne à Andrézieux', 239572220), 'reviewed_at' => $day2,
        'reason' => '(c) date d\'OpenHistoricalMap (2 mai 1827), sans source propre ; la section de Saint-Étienne - Andrézieux, ouverte le 30 juin 1827 (OpenHistoricalMap), puis le premier service voyageurs du 1er mars 1832 (article de la ligne de Saint-Étienne à Andrézieux, oldid 239572220) ne la confirment pas. Date conservée faute de source, à sourcer'],
    ['invariant' => $before, 'slug' => 'aleria', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_d%27Al%C3%A9ria&oldid=198061548', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la gare est mise en service le 1er février 1888 (infobox de l\'article) ; l\'article de la ligne de la côte orientale date de la même journée la section jusqu\'à Tallone et du 17 juin 1888 celle jusqu\'à Ghisonaccia, où se trouve Aléria. Date de la gare conservée'],
    ['invariant' => $before, 'slug' => 'travo', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_du_Pont_de_Travo&oldid=227657085', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : date de l\'infobox de l\'article (1er février 1888, jour de la section jusqu\'à Tallone) ; la gare se trouve sur la section de Ghisonaccia à Sari-Solenzara, ouverte le 15 septembre 1930 (article de la ligne de la côte orientale). Probablement une date recopiée : à vérifier'],
    ['invariant' => $before, 'slug' => 'vouvant-cezais', 'source_url' => $wp('Gare de Vouvant - Cezais', 235035002), 'reviewed_at' => $day2,
        'reason' => '(d) la gare est mise en service le 18 mai 1890 par l\'Administration des chemins de fer de l\'État sur la ligne de Breuil-Barret à Velluire (528000, rattachée sans événement d\'ouverture daté) ; la ligne 526000 (Vouvant - Cezais à Chantonnay) ouvre le 28 mai 1900'],
    ['invariant' => $before, 'slug' => 'montpellier-chaptal', 'source_url' => $wp('Gare de Montpellier-Chaptal', 236145316), 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la gare est mise en service le 19 juillet 1877 par la Compagnie des chemins de fer d\'intérêt local de l\'Hérault (article de la gare, oldid 236145316) ; la section de Montpellier à Saint-Georges-d\'Orques est datée du 1er juillet 1892 (article de la ligne, d\'après la chronologie). Date de la gare conservée'],
    ['invariant' => $before, 'slug' => 'dozule-putot', 'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Dozul%C3%A9_-_Putot&oldid=229799378', 'reviewed_at' => $day2,
        'reason' => '(c) deux dates sourcées qui se contredisent, non tranchées : la gare est mise en service le 15 juillet 1878 (infobox de l\'article) ; la section de Mézidon à Dives est datée du 15 juin 1879 (article de la ligne : ouverte en trois étapes). Date de la gare conservée'],
    // ── Dates OpenHistoricalMap d'ouverture de gare : justes ou non tranchées ──
    ['invariant' => $ohmBefore, 'slug' => 'st-just-sur-loire', 'source_url' => $wp('Ligne de Saint-Étienne à Andrézieux', 239572220), 'reviewed_at' => $day2,
        'reason' => '(c) date d\'OpenHistoricalMap (2 mai 1827), sans source propre ; la section de Saint-Étienne - Andrézieux, ouverte le 30 juin 1827 (OpenHistoricalMap), puis le premier service voyageurs du 1er mars 1832 (article de la ligne de Saint-Étienne à Andrézieux, oldid 239572220) ne la confirment pas. Date conservée faute de source, à sourcer'],
    ['invariant' => $offSection, 'slug' => 'st-just-sur-loire', 'source_url' => $wp('Ligne de Saint-Étienne à Andrézieux', 239572220), 'reviewed_at' => $day2,
        'reason' => '(c) date d\'OpenHistoricalMap (2 mai 1827), sans source propre ; la section de Saint-Étienne - Andrézieux, ouverte le 30 juin 1827 (OpenHistoricalMap), puis le premier service voyageurs du 1er mars 1832 (article de la ligne de Saint-Étienne à Andrézieux, oldid 239572220) ne la confirment pas. Date conservée faute de source, à sourcer'],
    ['invariant' => $offSection, 'slug' => 'gallieni-canceropole', 'source_url' => $wp('Gare de Gallieni-Cancéropôle', 235031835), 'reviewed_at' => $day2,
        'reason' => 'halte de la ligne de Saint-Agne à Auch « mise en service le 13 décembre 2009 » (quais métalliques construits à partir de septembre 2009) : créée cent trente-deux ans après la section de 1877'],
    ['invariant' => $offSection, 'slug' => 'yerres', 'source_url' => $wp('Gare d\'Yerres', 231371972), 'reviewed_at' => $day2,
        'reason' => 'mise en service en 1951 (infobox de l\'article, d\'après Collardey, Les trains de banlieue) : gare créée un siècle après la section de 1849 de la ligne de Paris-Lyon à Marseille-Saint-Charles ; l\'article ne donne que l\'année'],
    ['invariant' => $offSection, 'slug' => 'arret-la-bachasse', 'source_url' => 'https://www.openhistoricalmap.org/node/2127322388', 'reviewed_at' => $day2,
        'reason' => '(c) arrêt ouvert le 6 août 1905 et fermé en 1934 d\'après OpenHistoricalMap, sans source propre ni article : arrêt créé après la section de 1830 à 1857 de la ligne de Moret à Lyon-Perrache, non confirmé ; date conservée faute de source, à sourcer'],
    ['invariant' => $offSection, 'slug' => 'lentilly-charpenay', 'source_url' => $wp('Gare de Lentilly - Charpenay', 241156076), 'reviewed_at' => $day2,
        'reason' => 'halte du tram-train de l\'Ouest lyonnais sur la ligne de Lyon-Saint-Paul à Montbrison (section de 1876) ; la date d\'OpenHistoricalMap (13 décembre 2009, comme Gallieni-Cancéropôle) n\'est confirmée ni par l\'article de la gare (mise en service non renseignée) ni par une autre source : conservée faute de mieux, à sourcer'],

    // ── Lignes dont la perte de kilomètres n'est pas un événement oublié ──
    ['invariant' => 'lines.km_drop_without_event', 'slug' => 'ligne-militaire-de-coucy-les-eppes', 'reviewed_at' => $day,
        'source_url' => 'https://vff-project.org/lines/ligne-militaire-de-coucy-les-eppes',
        'reason' => 'ligne militaire hors réseau national datée de son seul début (1953, nom du tracé) et sans fin connue : l\'ère 2030, état du jour, ne garde que les portions confirmées en service (0,4 km sur 2,2)'],
    ['invariant' => 'lines.km_drop_without_event', 'slug' => 'ligne-militaire-du-champ-de-tir-de-kergroix', 'reviewed_at' => $day,
        'source_url' => 'https://vff-project.org/lines/ligne-militaire-du-champ-de-tir-de-kergroix',
        'reason' => 'ligne militaire hors réseau national datée de son seul début (1916, OpenHistoricalMap) et sans fin connue : l\'ère 2030, état du jour, ne garde que les portions confirmées en service (0,8 km sur 3,7)'],
    ['invariant' => 'lines.km_drop_without_event', 'slug' => 'lignes-minieres-du-bassin-minier-du-nord-secteur-de-vimy', 'reviewed_at' => $day,
        'source_url' => 'https://vff-project.org/lines/lignes-minieres-du-bassin-minier-du-nord-secteur-de-vimy',
        'reason' => 'ligne minière hors réseau national datée de son seul début (1866, OpenHistoricalMap) et sans fin connue : aucune portion confirmée en service en 2030'],
    ['invariant' => 'lines.km_drop_without_event', 'slug' => 'voie-industrielle-de-bouee-a-cordemais', 'reviewed_at' => $day,
        'source_url' => 'https://vff-project.org/lines/voie-industrielle-de-bouee-a-cordemais',
        'reason' => 'voie industrielle hors réseau national datée de ses seuls débuts (1970 et 1982, OpenHistoricalMap) et sans fin connue : aucune portion confirmée en service en 2030'],
    // ── Gares déplacées : la fiche porte la position de la gare actuelle, le tracé de l'ère suit l'ancien emplacement
    // (traces-tronques, 23/11/2026, rapport storage/app/reports/agents/aprem-2111/traces-tronques.md) ──
    ['invariant' => 'stations.active_without_track', 'slug' => 'ste-marie-aux-mines', 'source_url' => $wp('Gare de Sainte-Marie-aux-Mines', 238409554), 'reviewed_at' => $day,
        'reason' => '« La gare de 1864 a été remplacée en 1937 par une gare à un nouvel emplacement dans l\'axe du tunnel » : aux ères 1870 à 1930, le tracé (ancienne gare en impasse, face à l\'avenue Robert Zeller) passe à 188 m de la position, celle de la gare de 1937'],
    ['invariant' => 'stations.active_without_track', 'slug' => 'strasbourg-neudorf', 'source_url' => $wp('Gare de Strasbourg-Neudorf', 240408199), 'reviewed_at' => $day,
        'reason' => 'la « station » de 1861 est « installée entre la route de l\'hôpital et la route de Colmar » ; « la voie ferrée est déplacée vers le sud de Neudorf au début du XXe siècle » et la gare voyageurs actuelle est de 1905 : à l\'ère 1870, le tracé de l\'ancienne voie passe à 269 m de la position de la gare de 1905'],
];
