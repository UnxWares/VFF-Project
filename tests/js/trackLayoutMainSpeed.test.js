// Bande des vitesses (lib/trackLayout.js, 10/12/2026) : elle montre la vitesse des voies principales (`main_kmh`), les
// autres vitesses restent dans le tableau.
import { describe, expect, it } from 'vitest';
import { bandSpeeds, flattenRanges, normalize, routeRows, valueAt } from '$lib/trackLayout.js';

describe('trackLayout : vitesse de la bande', () => {
    // Paris-Austerlitz au RINF : V1 et V2 à 30 km/h, MVI, ST et V2TER à 90 km/h dans la même section.
    const data = normalize({
        pk: { start_m: 0, end_m: 800 },
        operational_points: [{ id: 'a', name: 'Paris-Austerlitz', pk_m: 0 }],
        strip: {
            speeds: [
                {
                    pk_from_m: 0,
                    pk_to_m: 800,
                    kmh: 90,
                    main_kmh: 30,
                    tracks: ['MVI', 'ST'],
                    source: 'rinf',
                },
                {
                    pk_from_m: 800,
                    pk_to_m: 900,
                    kmh: 60,
                    main_kmh: null,
                    tracks: ['V3'],
                    source: 'rinf',
                },
                { pk_from_m: 900, pk_to_m: 1000, kmh: 100, source: 'osm' },
            ],
        },
    });

    it('prend la vitesse des voies principales, sinon la plus forte', () => {
        expect(bandSpeeds(data.strip.speeds).map((r) => r.kmh)).toEqual([30, 60, 100]);
        const band = flattenRanges(bandSpeeds(data.strip.speeds));
        expect(valueAt(band, 400).kmh).toBe(30);
    });

    it('garde la vitesse la plus forte dans le tableau', () => {
        const row = routeRows(data).find((r) => r.kind === 'speed');
        expect(row.kmh).toBe(90);
        expect(routeRows(data).find((r) => r.kind === 'op').kmh).toBe(30);
    });
});
