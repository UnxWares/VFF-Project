import { describe, expect, it } from 'vitest';
import { compareVersionFor, eraVersionsOf, versionFor, versionParam } from '$lib/eraVersions.js';

const ERAS = [
    { year: 1930, tiles_version: 'a1930', stations_version: 's1930' },
    { year: 2030, tiles_version: 'a2030', stations_version: 's2030' },
    { year: 1830, has_data: false },
];

describe('versions des données par époque', () => {
    it('lit les versions des ères de la page', () => {
        expect(eraVersionsOf(ERAS)).toEqual({
            1930: { tiles: 'a1930', stations: 's1930' },
            2030: { tiles: 'a2030', stations: 's2030' },
            1830: { tiles: null, stations: null },
        });
        expect(eraVersionsOf(null)).toEqual({});
    });

    it('prend la version de l’époque, sinon la version globale de la page', () => {
        const versions = eraVersionsOf(ERAS);
        expect(versionFor(versions, 1930, 'tiles', 'g')).toBe('a1930');
        expect(versionFor(versions, 1930, 'stations', 'g')).toBe('s1930');
        expect(versionFor(versions, 1830, 'tiles', 'g')).toBe('g');
        expect(versionFor(null, 2030, 'tiles', 'g')).toBe('g');
        expect(versionFor(null, 2030, 'tiles', null)).toBeNull();
    });

    it('joint les versions de deux époques dans l’ordre chronologique pour la comparaison', () => {
        const versions = eraVersionsOf(ERAS);
        expect(compareVersionFor(versions, 1930, 2030, 'g')).toBe('a1930.a2030');
        expect(compareVersionFor(versions, 2030, 1930, 'g')).toBe('a1930.a2030');
        expect(compareVersionFor(versions, 1830, 2030, 'g')).toBe('g');
    });

    it('écrit le paramètre de l’adresse seulement s’il y a une version', () => {
        expect(versionParam('a1930')).toBe('?v=a1930');
        expect(versionParam('a1930', '&')).toBe('&v=a1930');
        expect(versionParam(null)).toBe('');
    });
});
