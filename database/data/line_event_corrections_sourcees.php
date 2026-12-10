<?php

/**
 * Corrections SOURCÉES du chantier « données à sourcer » (2026-10-20) : chutes de km sans
 * événement (invariant lines.km_drop_without_event), dates en conflit (705000), fausses dates
 * appliquées à toute une ligne (4171).
 *
 * Recherches et citations vérifiées : storage/app/reports/agents/donnees-sourcees/research-{A,B,C}.json
 * (pages lues gardées dans work-A, work-B, work-C). Même format que line_event_corrections.php :
 * permalien Wikipédia (oldid) ou URL exacte de la fiche, citation exacte, raison. Pas de tiret long.
 *
 * @return list<array<string, mixed>>
 */
$massifCentral179 = 'http://www.massifcentralferroviaire.com/fiches/fichesec.php?VARsectionsID=179';

return [

    // 705000 Montluçon - Moulins, section Commentry - Moulins : fin des voyageurs en 1972, pas en 1969.
    // « En 1969 … reporté sur la route » (livre de 2005 cité par l'article) est contredit par l'article
    // lui-même (« plus de trafic voyageurs entre Commentry et Moulins depuis 1972 »), par lignes-oubliees
    // (06/03/1972), par les articles des gares de Chavenon et de Souvigny (6 mars 1972) et par Raildusud
    // (« suppression du service ferroviaire voyageurs entre Moulins et Montluçon en 1972 »). Le 06/03/1972
    // de lignes-oubliees reste en base.
    [
        'line' => '705000',
        'action' => 'neutralize',
        'match' => ['source' => 'wikipedia', 'type' => 'closure_passenger', 'date' => '1969-01-01'],
        'label' => 'Report partiel des voyageurs sur la route',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Chavenon&oldid=229434482',
        'quote' => 'fermée au service des voyageurs le 6 mars 1972 par la SNCF lorsqu\'elle ferme à ce trafic la section de la gare de Commentry à celle de Moulins',
        'reason' => 'la fin du service voyageurs Commentry - Moulins est du 6 mars 1972 (quatre sources concordantes) ; 1969 n\'est qu\'un report sur la route cité d\'un livre',
    ],

    // 4171 Voiron - Saint-Béron : l'infobox « fermeture2 = 1953 » ne vise que le court tronçon résiduel
    // Saint-Béron - usine électro-métallurgique (non localisable) ; appliquée à toute la ligne, elle est
    // fausse : fin de tout trafic le 30/09/1936 (déjà en base), déclassement en 1939.
    [
        'line' => '4171',
        'action' => 'neutralize',
        'match' => ['source' => 'wikipedia-reseaux', 'type' => 'closure', 'date' => '1953-01-01'],
        'label' => 'Fermeture du court tronçon de Saint-Béron à une usine',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Chemin_de_fer_de_Voiron_%C3%A0_Saint-B%C3%A9ron&oldid=236510781',
        'quote' => 'Le déclassement de la ligne intervient en 1939, sauf un court tronçon entre Saint-Béron et une usine électro-métallurgique, qui fermera en 1953.',
        'reason' => 'la date de 1953 ne vaut que pour le tronçon résiduel côté Saint-Béron, pas pour la ligne fermée le 30/09/1936',
    ],

    // 136000 Saint-Louis - Huningue : la ligne se prolongeait au-delà de Huningue par le pont du Rhin
    // jusqu'à Weil am Rhein ; le pont est démonté en 1937 (année seule), fin de tout trafic sur ce tronçon.
    // Saint-Louis - Huningue reste ouverte au fret (voyageurs fermés le 31/12/1945, déjà en base).
    [
        'line' => '136000',
        'action' => 'add',
        'type' => 'closure',
        'date' => '1937-01-01',
        'precision' => 'year',
        'from' => 'Huningue',
        'to' => 'Weil am Rhein',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Saint-Louis_%C3%A0_Huningue&oldid=238408286',
        'quote' => 'Le trafic voyageurs et marchandises étant faible, le pont sur le Rhin est démonté en 1937',
        'reason' => 'fin de tout trafic au-delà de Huningue (vers le Rhin et Weil am Rhein) avec la dépose du pont',
    ],
    [
        'line' => '136000',
        'action' => 'add',
        'type' => 'dismantling',
        'date' => '1937-01-01',
        'precision' => 'year',
        'from' => 'Huningue',
        'to' => 'Weil am Rhein',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Saint-Louis_%C3%A0_Huningue&oldid=238408286',
        'quote' => 'Le trafic voyageurs et marchandises étant faible, le pont sur le Rhin est démonté en 1937',
        'reason' => 'dépose du pont sur le Rhin, qui coupe la ligne vers Weil am Rhein',
    ],

    // Vertaizon - Billom (ligne 4154, sans code RFN) : voyageurs fermés le 12/12/1960, fret le 12/12/2002
    // (« 2004 selon d'autres sources », gardé 2002, date au jour de l'inventaire) ; vélorail des Volcans
    // entre Chignat et Espirat depuis le 17/04/2013. Inventaire Massif Central Ferroviaire, section 179.
    [
        'line' => '4154',
        'action' => 'add',
        'type' => 'closure_passenger',
        'date' => '1960-12-12',
        'precision' => 'day',
        'source_url' => $massifCentral179,
        'quote' => '12/12/1960 | Fermeture au trafic voyageurs',
        'reason' => 'fin du service voyageurs de Vertaizon à Billom',
    ],
    [
        'line' => '4154',
        'action' => 'add',
        'type' => 'closure',
        'date' => '2002-12-12',
        'precision' => 'day',
        'source_url' => $massifCentral179,
        'quote' => '12/12/2002 | Fermeture au trafic marchandises | 2004 | selon d\'autres sources.',
        'reason' => 'fin du fret, dernier trafic commercial de la ligne (2004 selon d\'autres sources)',
    ],
    [
        'line' => '4154',
        'action' => 'add',
        'type' => 'heritage_start',
        'heritage_kind' => 'velorail',
        'date' => '2013-04-17',
        'precision' => 'day',
        'from' => 'Chignat',
        'to' => 'Espirat',
        'source_url' => $massifCentral179,
        'quote' => '17/04/2013 | A noter | Mise en service d\'une exploitation de vélorails entre Chignat et Espirat.',
        'reason' => 'début du vélorail des Volcans entre Chignat et Espirat',
    ],

    // Ligne militaire de Ban-Gâvres à Pointe-Saint-Germain (2799) : réseau du polygone (voie métrique)
    // « fermé dans les années 1930 » (OHM : 1930) ; la ligne Todt Magouër - Plouhinec (voie normale,
    // 1940) cesse à la Libération (OHM : end_date 1945). Une portion portant l'ouverture de 1940 sans sa
    // fin restait « en service » jusqu'en 2020 : fin de toute exploitation de la ligne en 1945.
    [
        'line' => '2799',
        'action' => 'add',
        'type' => 'closure',
        'date' => '1945-01-01',
        'precision' => 'year',
        'source_url' => 'https://www.openhistoricalmap.org/way/200655461',
        'quote' => 'name=Ligne Magouër-Plouhinec, gauge=1435, usage=industrial, railway=disused, end_date=1945, start_date=1940',
        'reason' => 'fin de la ligne Todt à la Libération, dernière exploitation du réseau (voir aussi archeoferroviaire, http://archeoferroviaire.free.fr/v31/spip.php?article536)',
    ],

    // 176000 Bouzonville - Guerstling (section frontière vers Niedaltdorf) : voyageurs supprimés en 1945.
    [
        'line' => '176000',
        'action' => 'add',
        'type' => 'closure_passenger',
        'date' => '1945-01-01',
        'precision' => 'year',
        // Niedaltdorf (Sarre) n'est pas sur le tracé de la ligne française : portion arrêtée à la
        // frontière (Guerstling), section française du service supprimé.
        'from' => 'Bouzonville',
        'to' => 'Guerstling',
        'source_url' => 'https://de.wikipedia.org/w/index.php?title=Niedtalbahn&oldid=269057972',
        'quote' => 'Der Personenverkehr zwischen Bouzonville und Niedaltdorf wurde nach Ende des Zweiten Weltkrieges 1945 eingestellt.',
        'reason' => 'fin du service voyageurs transfrontalier entre Bouzonville et Niedaltdorf, ici sa section française Bouzonville - Guerstling',
    ],

    // 456000 Sillé-le-Guillaume - Juigné : voyageurs fermés le 15 mai 1938 (Centre des archives historiques de
    // la SNCF, cité par le forum Rail Bretagne - Pays de la Loire) ; ligne encore au fascicule de 1957 (fret).
    // Fin du fret et dépose non datées : la chute de km 2020 - 2030 reste à dater (revue humaine).
    [
        'line' => '456000',
        'action' => 'add',
        'type' => 'closure_passenger',
        'date' => '1938-05-15',
        'precision' => 'day',
        'source_url' => 'https://railbreopdl.forumactif.org/t845-sille-le-guillaume-loue-brulon-juigne-sur-sarthe-sable-sur-sarthe',
        'quote' => 'Fermeture au service voyageurs : le 15 mai 1938. Source : Centre des Archives Historiques de la SNCF.',
        'reason' => 'fin du service voyageurs de toute la ligne (coordination des transports de 1938)',
    ],

    // Wintersdorf - Rastatt (3332, en Allemagne) : voyageurs supprimés le 7 octobre 1950.
    [
        'line' => '3332',
        'action' => 'add',
        'type' => 'closure_passenger',
        'date' => '1950-10-07',
        'precision' => 'day',
        'source_url' => 'https://de.wikipedia.org/w/index.php?title=Rheinbr%C3%BCcke_Wintersdorf&oldid=268379264',
        'quote' => 'Am 7. Oktober 1950 wurde der Reisezugverkehr zwischen Rastatt und Wintersdorf eingestellt.',
        'reason' => 'fin du service voyageurs entre Rastatt et Wintersdorf',
    ],

    // 713000 Le Palais - Eygurande-Merlines : « Le tunnel de La Saulière (86 m) [...] a été supprimé en 1964 par le creusement d'une
    // tranchée ouverte » est une phrase d'infrastructure, lue à tort comme l'ouverture de la portion Barsanges - Ambrugeat
    // (chantier « datation-gares », 23/11/2026).
    [
        'line' => '713000',
        'action' => 'neutralize',
        'match' => ['source' => 'wikipedia', 'type' => 'opening', 'date' => '1964-01-01'],
        'label' => 'Suppression du tunnel de La Saulière',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_du_Palais_%C3%A0_Eygurande_-_Merlines&oldid=238876015',
        'quote' => 'Le tunnel de La Saulière (86 m), en très mauvais état, situé entre les gares de Barsanges et Ambrugeat a été supprimé en 1964 par le creusement d\'une tranchée ouverte.',
        'reason' => 'la suppression d\'un tunnel n\'est pas l\'ouverture de la portion Barsanges - Ambrugeat (section Eymoutiers - Meymac ouverte le 8 octobre 1883, même article)',
    ],

    // 559000 Pont-de-Braye - Blois : « Le tronçon de Troo à Sougé (6 km) est inauguré en juin 2026 » est la réouverture
    // touristique d'un tronçon de la ligne ouverte le 20 novembre 1881, pas une ouverture : elle datait Troo de 2026.
    [
        'line' => '559000',
        'action' => 'neutralize',
        'match' => ['source' => 'wikipedia', 'type' => 'opening', 'date' => '2026-06-01'],
        'label' => 'Réouverture touristique du tronçon Troo - Sougé',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Pont-de-Braye_%C3%A0_Blois&oldid=239961138',
        'quote' => 'Le tronçon de Troo à Sougé (6 km) est inauguré en juin 2026.',
        'reason' => 'réouverture d\'un tronçon de la ligne ouverte le 20 novembre 1881 (même article) : la gare de Troo date de 1881',
    ],

    // Gares fréquentées en 2020 absentes de l'ère 2020 (chantier « gares-2020 », 23/11/2026, rapport
    // storage/app/reports/agents/aprem-2111/gares-2020.md).

    // 544000 Saintes - Royan : la fermeture aux voyageurs du 15/05/1939 est celle de la ligne Pons - Saujon - La Tremblade ;
    // lue pour toute la ligne, elle mettait Saintes - Royan au fret seul de 1940 à 2020 (Royan, Saujon : 158 081 et 29 426
    // voyageurs SNCF en 2020, desserte TER).
    [
        'line' => '544000',
        'action' => 'neutralize',
        'match' => ['source' => 'wikipedia', 'type' => 'closure_passenger', 'date' => '1939-05-15'],
        'label' => 'Fermeture aux voyageurs de la ligne Pons - Saujon - La Tremblade',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Saintes_%C3%A0_Royan&oldid=241024740',
        'quote' => 'La crise économique de l\'entre-deux-guerres a pour conséquence la fermeture au trafic voyageurs de la ligne reliant Pons, Saujon et La Tremblade, le 15 mai 1939.',
        'reason' => 'fermeture d\'une autre ligne (Pons - Saujon - La Tremblade) ; Saintes - Royan garde ses voyageurs (TER Nouvelle-Aquitaine, même article)',
    ],

    // 944000 Cannes-la-Bocca - Grasse : la réouverture de 2005 porte sur toute la ligne, mais la fermeture de la section
    // Cannes-la-Bocca - Ranguin du 26/11/1995, plus précise, l'emportait sur elle : section au fret seul de 2000 à 2020
    // (haltes du Bosquet et de La Frayère, 52 529 et 45 627 voyageurs SNCF en 2020). Réouverture posée sur la section.
    [
        'line' => '944000',
        'action' => 'add',
        'type' => 'reopening_passenger',
        'date' => '2005-03-26',
        'precision' => 'day',
        'from' => 'Cannes-la-Bocca',
        'to' => 'Ranguin',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Cannes-la-Bocca_%C3%A0_Grasse&oldid=237782258',
        'quote' => 'Dix ans plus tard, en 2005, elle est rouverte à ce trafic, cette fois sur la totalité de son parcours',
        'reason' => 'réouverture aux voyageurs de toute la ligne le 26/03/2005 (même article), section Cannes-la-Bocca - Ranguin comprise',
    ],

    // 960000 Tangentielle Nord : aucune date, la ligne manquait à toutes les ères historiques (gares du T11 Express absentes de
    // l'ère 2020). Premier tronçon Épinay-sur-Seine - Le Bourget ouvert le 01/07/2017.
    [
        'line' => '960000',
        'action' => 'add',
        'type' => 'opening',
        'date' => '2017-07-01',
        'precision' => 'day',
        'from' => 'Épinay-sur-Seine',
        'to' => 'Le Bourget',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Gare_de_Dugny_-_La_Courneuve&oldid=236142240',
        'quote' => 'ouverte en même temps que le premier tronçon de la ligne 11 du tramway d\'Île-de-France, le 1er juillet 2017',
        'reason' => 'mise en service du tram-train T11 Express sur la Tangentielle Nord (premier tronçon, d\'Épinay-sur-Seine au Bourget)',
    ],

    // 909903 Déviation de la ligne de Grenoble à Montmélian (« bifurcation de Veynes », Grenoble - Échirolles - Gières) :
    // aucune date, la déviation manquait à toutes les ères historiques ; aux ères 1970 à 2020, la ligne de Grenoble à
    // Montmélian passait encore par son ancien tracé urbain (troué de 310 m à Saint-Martin-d'Hères), si bien que le graphe
    // de ces ères n'avait aucun chemin Grenoble - Gières et qu'Annecy - Grenoble passait par Saint-André-le-Gaz. Mise en
    // service le 28 octobre 1967 pour les Jeux olympiques d'hiver ; l'ancien tracé perd alors ses trains (embranchement de
    // la Capuche), voie 1 déposée tout de suite, voie 2 jusqu'à Saint-Martin-d'Hères en 1975 et jusqu'à Gières en 1983.
    [
        'line' => '909903',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1967-10-28',
        'precision' => 'day',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Grenoble_%C3%A0_Montm%C3%A9lian&oldid=239895345',
        'quote' => 'Ouverture de la bifurcation de Grenoble et de la gare provisoire de Grenoble-Olympique : 28 octobre 1967',
        'reason' => 'mise en service de la déviation de 8 km entre la sortie de Grenoble et Gières (ligne 909903, « bifurcation de Veynes »), construite pour les Jeux olympiques d\'hiver de 1968',
    ],
    // Électrification de Grenoble à Gières (septembre 1991, déjà posée sur 909000 par line_event_corrections_electrification_missing.php) :
    // depuis 1967, de Grenoble à Gières, les trains passent par la déviation, qui porte donc cette caténaire.
    [
        'line' => '909903',
        'action' => 'add',
        'type' => 'electrification',
        'date' => '1991-09-01',
        'precision' => 'month',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_Lyon_-_Grenoble&oldid=240861730',
        'quote' => 'En septembre 1991, mise en service de l\'électrification en courant 25 kV 50 Hz de la section de ligne Grenoble - Gières permettant l\'amorce en gare de Gières-Campus de quelques trains pour Rives.',
        'reason' => 'mise en service de l\'électrification de Grenoble à Gières en 25 kV 50 Hz, en septembre 1991 : la section Grenoble - Gières est alors la déviation de 1967',
    ],
    [
        'line' => '909000',
        'action' => 'add',
        'type' => 'closure_passenger',
        'date' => '1967-10-28',
        'precision' => 'day',
        'from' => 'Grenoble',
        'to' => 'Grenoble Universités-Gières',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Grenoble_%C3%A0_Montm%C3%A9lian&oldid=239895345',
        'quote' => 'une déviation de 8 km est mise en place peu après la gare de Grenoble jusqu\'à la gare de Gières [...] L\'ancienne ligne est devenue l\'embranchement de la Capuche.',
        'reason' => 'les trains passent par la déviation (909903) dès son ouverture le 28 octobre 1967 ; l\'ancien tracé à travers Grenoble devient un embranchement de desserte',
    ],
    [
        'line' => '909000',
        'action' => 'add',
        'type' => 'closure',
        'date' => '1983-01-01',
        'precision' => 'year',
        'from' => 'Grenoble',
        'to' => 'Grenoble Universités-Gières',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Grenoble_%C3%A0_Montm%C3%A9lian&oldid=239895345',
        'quote' => 'Dépose immédiate de la voie 1, sur l\'ancien itinéraire, la voie 2 sera démontée début 1975, jusqu\'à Saint-Martin-d\'Hères, puis en 1983, pour le tronçon final, entre cette commune et Gières',
        'reason' => 'dernière voie de l\'ancien tracé déposée jusqu\'à Gières en 1983 : plus aucune circulation de Grenoble à Gières par la ville (sans cette date, le moteur prenait la fermeture pour travaux de 2012 de Gières - Montmélian)',
    ],
    // 4161 Vienne - Voiron (tramway des CEN, voie métrique) : voyageurs fermés en 1933 (déjà en base), tout trafic en 1936.
    // Sans cette date, la portion restait « en service » (fret) jusqu'en 2020, puis disparaissait en 2030
    // (lines.km_drop_without_event, chantier invariants-traces du 10/12/2026).
    [
        'line' => '4161',
        'action' => 'add',
        'type' => 'closure',
        'date' => '1936-01-01',
        'precision' => 'year',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_tramway_de_Vienne_%C3%A0_Charavines_et_Voiron&oldid=241314273',
        'quote' => 'Elle est fermée au trafic voyageurs en 1933 et à tout-trafic en 1936',
        'reason' => 'fin de tout trafic sur toute la ligne en 1936, trois ans après les voyageurs',
    ],

    // Raccordements et courtes lignes jamais datés (10/12/2026, trous-graphe-2511.md point 2) : présents seulement sur la
    // carte actuelle. Ouverture lue dans une source libre (Wikidata, Wikipédia avec permalien) ; les autres prennent une
    // ouverture DÉDUITE par le moteur (BuildEraSegments::junctionOpening), jamais écrite ici. Recherche et réponses
    // brutes : brouillons-agents-2311/moteur-2030-raccords/recherche/. Écartés : La Mure (4019) et Labouheyre - Sabres
    // (3729), dont une ouverture seule ferait vivre jusqu'en 2020 des voies fermées ou interrompues (chronologie entière
    // à poser) ; Gagny nord et sud (991301, 991302), l'article ne datant que « le raccordement de Gagny ».
    [
        'line' => '583000',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1939-02-01',
        'precision' => 'day',
        'source_url' => 'https://www.wikidata.org/wiki/Q130979043',
        'quote' => 'date d\'ouverture officielle (P1619) : +1939-02-01T00:00:00Z, précision au jour ; code de ligne SNCF (P1671) : 583000',
        'reason' => 'ouverture de la ligne de Bassens au Bec-d\'Ambès ; l\'élément porte le code SNCF de la ligne et sa longueur (19,4 km)',
    ],
    [
        'line' => '752305',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1996-06-02',
        'precision' => 'day',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=LGV_Interconnexion_Est&oldid=239542099',
        'quote' => '2 juin 1996 : mise en service du débouché sur Paris (bifurcation de Créteil et raccordement de Valenton).',
        'reason' => 'mise en service du raccordement de Valenton de la LGV Interconnexion Est (pas celui de la Grande Ceinture, 990316)',
    ],
    [
        'line' => '534311',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1982-01-01',
        'precision' => 'year',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Nantes-%C3%89tat_%C3%A0_La_Roche-sur-Yon_par_Sainte-Pazanne&oldid=241345071',
        'quote' => 'Afin de supprimer le rebroussement de Commequiers, un raccordement est construit en 1982, légèrement en amont de la gare',
        'reason' => 'raccordement de Commequiers construit en 1982 pour supprimer le rebroussement (année seule)',
    ],
    [
        'line' => '005343',
        'action' => 'add',
        'type' => 'opening',
        'date' => '2007-06-10',
        'precision' => 'day',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Baudrecourt_(Moselle)&oldid=241568939',
        'quote' => 'C\'est d\'ailleurs la construction du raccordement portant le nom de la commune, utilisé du 10 juin 2007 au 2 juillet 2016',
        'reason' => 'premier jour d\'utilisation du raccordement de Baudrecourt entre la LGV Est européenne et la ligne de Réding à Metz-Ville (SNCF Réseau le dit encore exploité)',
    ],
    [
        'line' => '272321',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1884-11-20',
        'precision' => 'day',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_la_Grande_Ceinture_de_Paris&oldid=242038551',
        'quote' => 'Le raccordement, long de 1000 mètres, avec la ligne de Paris-Nord à Lille près de la gare de Pierrefitte - Stains, est ouvert le 20 novembre 1884',
        'reason' => 'seul raccordement de la Grande Ceinture avec la ligne de Paris-Nord à Lille à Pierrefitte : celui-ci (272321)',
    ],
    [
        'line' => '991300',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1930-12-02',
        'precision' => 'day',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Bobigny_%C3%A0_Sucy_-_Bonneuil&oldid=239269412',
        'quote' => 'La totalité de la ligne a été mise en service le 7 septembre 1928 et le 2 décembre 1930 pour le raccordement de Gagny',
        'reason' => 'mise en service du raccordement de Gagny vers la ligne de Paris-Est à Strasbourg (tronc commun ; ses branches nord et sud prennent l\'ouverture déduite)',
    ],
    [
        'line' => '810315',
        'action' => 'add',
        'type' => 'opening',
        'date' => '2013-03-25',
        'precision' => 'day',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Saint-Germain-des-Foss%C3%A9s_%C3%A0_N%C3%AEmes-Courbessac&oldid=240237870',
        'quote' => 'Le viaduc a été mis en service le 25 mars 2013 et inauguré le 11 avril',
        'reason' => 'viaduc de Courbessac, raccordement direct de la ligne d\'Alès à la gare de Nîmes (chronologie de la ligne, rubrique des raccordements)',
    ],
    [
        'line' => '3569',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1909-05-29',
        'precision' => 'day',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Chemin_de_fer_du_Montenvers&oldid=242067593',
        'quote' => 'La ligne est enfin inaugurée en totalité le 29 mai 1909',
        'reason' => 'ouverture du chemin de fer du Montenvers de Chamonix au Montenvers, exploité depuis',
    ],
    // Tramway du Mont-Blanc, ouvert par sections (même article).
    [
        'line' => '4024',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1909-07-28',
        'precision' => 'day',
        'from' => 'St-Gervais-les-Bains-Le Fayet',
        'to' => 'Col de Voza',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Tramway_du_Mont-Blanc&oldid=241668260',
        'quote' => 'ce premier tronçon est inauguré le 25 juillet 1909, puis il ouvre au public le 28 juillet. (1909 : l\'ouverture du Fayet au Col de Voza)',
        'reason' => 'ouverture au public du premier tronçon du tramway du Mont-Blanc, du Fayet au col de Voza',
    ],
    [
        'line' => '4024',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1911-06-01',
        'precision' => 'month',
        'from' => 'Col de Voza',
        'to' => 'Col-du-Mont-Lachat',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Tramway_du_Mont-Blanc&oldid=241668260',
        'quote' => 'En juin 1911, l\'exploitation est portée jusqu\'au mont Lachat, alors que la construction se poursuit au-delà.',
        'reason' => 'prolongement de l\'exploitation du col de Voza au mont Lachat',
    ],
    [
        'line' => '4024',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1913-08-01',
        'precision' => 'day',
        'from' => 'Col-du-Mont-Lachat',
        'to' => 'Nid-d\'Aigle',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Tramway_du_Mont-Blanc&oldid=241668260',
        'quote' => 'Finalement, la voie est ouverte jusqu\'au point extrême d\'avancement des travaux le 1er août 1913. (1913-14 : un terminus « provisoire » au Nid d\'Aigle)',
        'reason' => 'ouverture du dernier tronçon, du mont Lachat au terminus du Nid d\'Aigle',
    ],
    [
        'line' => '4028',
        'action' => 'add',
        'type' => 'opening',
        'date' => '1924-01-01',
        'precision' => 'year',
        'source_url' => 'https://fr.wikipedia.org/w/index.php?title=Chemin_de_fer_de_la_Rhune&oldid=240155679',
        'quote' => 'mise en service = 1924',
        'reason' => 'mise en service du chemin de fer de la Rhune (inaugurations le 25 avril et le 30 juin 1924, même article)',
    ],
];
