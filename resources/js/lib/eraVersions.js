/**
 * Versions des données de chaque époque, écrites dans l'adresse des tuiles et du fichier des gares (`?v=`).
 *
 * MapController donne pour chaque ère `tiles_version` (tracés, et comparaison de deux ères) et
 * `stations_version` (gares), calculées par App\Services\MapDataCache::eraVersions. Une époque que rien n'a
 * changé garde la même adresse d'un jour à l'autre : le navigateur garde ses tuiles (réponse immuable quand
 * l'adresse porte la version actuelle). Sans version d'époque (page ancienne, carte intégrée sans props),
 * la version globale de la page sert de repli.
 */

/**
 * @typedef {{ tiles: string | null, stations: string | null }} EraVersion
 */

/**
 * Versions par année, tirées des ères de la page.
 *
 * @param {Array<{ year: number, tiles_version?: string | null, stations_version?: string | null }> | null | undefined} eras
 * @returns {Record<number, EraVersion>}
 */
export function eraVersionsOf(eras) {
    /** @type {Record<number, EraVersion>} */
    const versions = {};
    for (const era of eras ?? []) {
        versions[era.year] = {
            tiles: era.tiles_version ?? null,
            stations: era.stations_version ?? null,
        };
    }
    return versions;
}

/**
 * Version à écrire dans l'adresse d'une ressource de l'époque `year` : la sienne, sinon `fallback`.
 *
 * @param {Record<number, EraVersion> | null | undefined} versions
 * @param {number} year
 * @param {'tiles' | 'stations'} kind
 * @param {string | null | undefined} fallback version globale de la page
 * @returns {string | null}
 */
export function versionFor(versions, year, kind, fallback) {
    return versions?.[year]?.[kind] ?? fallback ?? null;
}

/**
 * Version des tuiles de comparaison de deux époques : celles des deux époques dans l'ordre chronologique,
 * jointes par un point (MapDataCache::compareVersion), sinon `fallback`.
 *
 * @param {Record<number, EraVersion> | null | undefined} versions
 * @param {number} a
 * @param {number} b
 * @param {string | null | undefined} fallback
 * @returns {string | null}
 */
export function compareVersionFor(versions, a, b, fallback) {
    const [from, to] = a <= b ? [a, b] : [b, a];
    const first = versions?.[from]?.tiles;
    const second = versions?.[to]?.tiles;
    return first && second ? `${first}.${second}` : (fallback ?? null);
}

/**
 * Partie de l'adresse qui porte la version : `?v=…` (ou `&v=…` si l'adresse a déjà une requête), vide sans
 * version.
 *
 * @param {string | null} version
 * @param {'?' | '&'} [separator]
 * @returns {string}
 */
export function versionParam(version, separator = '?') {
    return version ? `${separator}v=${encodeURIComponent(version)}` : '';
}
