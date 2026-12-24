import { describe, expect, it } from 'vitest';
import {
    INVITE_DISMISSED_KEY,
    RECOVERY_ALPHABET,
    cleanCode,
    cleanRecoveryCode,
    dismissInvite,
    inviteDismissed,
    isRecoveryCode,
    isTotpCode,
    recoveryCodesText,
    secondFactorPayload,
} from '../../resources/js/lib/twoFactor.js';

describe('code de l’application', () => {
    it('accepte 6 chiffres, avec ou sans espace', () => {
        expect(isTotpCode('123456')).toBe(true);
        expect(isTotpCode('123 456')).toBe(true);
        expect(cleanCode(' 123 456 ')).toBe('123456');
    });

    it('refuse une autre longueur ou des lettres', () => {
        expect(isTotpCode('12345')).toBe(false);
        expect(isTotpCode('1234567')).toBe(false);
        expect(isTotpCode('12a456')).toBe(false);
        expect(isTotpCode('')).toBe(false);
    });
});

describe('code de secours', () => {
    it('accepte la forme affichée, majuscules et espaces compris', () => {
        expect(isRecoveryCode('k7m2p-x9qrt')).toBe(true);
        expect(isRecoveryCode('K7M2P X9QRT')).toBe(true);
        expect(cleanRecoveryCode('K7M2P-X9QRT')).toBe('k7m2px9qrt');
    });

    it('refuse les signes ambigus absents de l’alphabet du serveur', () => {
        for (const sign of ['i', 'l', 'o', '0', '1']) {
            expect(RECOVERY_ALPHABET).not.toContain(sign);
            expect(isRecoveryCode(`k7m2p-x9qr${sign}`)).toBe(false);
        }
    });

    it('refuse une autre longueur', () => {
        expect(isRecoveryCode('k7m2p-x9qr')).toBe(false);
        expect(isRecoveryCode('k7m2p-x9qrtt')).toBe(false);
    });
});

describe('champ « code ou code de secours »', () => {
    it('envoie la bonne clé selon la forme saisie', () => {
        expect(secondFactorPayload('123 456')).toEqual({ code: '123456' });
        expect(secondFactorPayload('K7M2P-X9QRT')).toEqual({ recovery_code: 'k7m2px9qrt' });
        expect(secondFactorPayload('n’importe quoi')).toBeNull();
    });
});

describe('fichier des codes de secours', () => {
    it('met un titre, une ligne vide puis un code par ligne', () => {
        expect(recoveryCodesText(['aaaaa-bbbbb', 'ccccc-ddddd'], 'Codes')).toBe(
            'Codes\n\naaaaa-bbbbb\nccccc-ddddd\n',
        );
    });
});

describe('invitation des relecteurs', () => {
    it('se souvient de sa fermeture dans le stockage local', () => {
        const values = new Map();
        const storage = {
            getItem: (k) => values.get(k) ?? null,
            setItem: (k, v) => values.set(k, v),
        };
        expect(inviteDismissed(storage)).toBe(false);
        dismissInvite(storage);
        expect(values.get(INVITE_DISMISSED_KEY)).toBe('1');
        expect(inviteDismissed(storage)).toBe(true);
    });

    it('reste affichée sans stockage ou si le stockage refuse', () => {
        const refusing = {
            getItem: () => {
                throw new Error('refusé');
            },
            setItem: () => {
                throw new Error('refusé');
            },
        };
        expect(inviteDismissed(undefined)).toBe(false);
        expect(inviteDismissed(refusing)).toBe(false);
        expect(() => dismissInvite(refusing)).not.toThrow();
    });
});
