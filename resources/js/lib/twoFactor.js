// Double authentification : contrôles avant l'envoi et fichier des codes de secours
// (Pages/Auth/TwoFactor.svelte, Pages/Auth/TwoFactorChallenge.svelte). Les règles qui comptent
// restent celles du serveur (App\Services\Auth\TwoFactor\Totp et RecoveryCodes).

/** Signes des codes de secours (sans i, l, o, 0 ni 1), comme RecoveryCodes::ALPHABET. */
export const RECOVERY_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

/** Longueur d'un code de secours, tirets et espaces retirés (RecoveryCodes::LENGTH). */
export const RECOVERY_LENGTH = 10;

const RECOVERY = new RegExp(`^[${RECOVERY_ALPHABET}]{${RECOVERY_LENGTH}}$`);

/**
 * Code de l'application tel qu'il sera envoyé : espaces retirés (certaines applications affichent
 * « 123 456 »).
 * @param {string} value
 */
export function cleanCode(value) {
    return String(value ?? '').replace(/\s+/g, '');
}

/**
 * Le code de l'application a-t-il la forme attendue (6 chiffres) ?
 * @param {string} value
 */
export function isTotpCode(value) {
    return /^\d{6}$/.test(cleanCode(value));
}

/**
 * Code de secours ramené à sa forme enregistrée (minuscules, sans espace ni tiret).
 * @param {string} value
 */
export function cleanRecoveryCode(value) {
    return String(value ?? '')
        .toLowerCase()
        .replace(/[\s-]+/g, '');
}

/**
 * Le code de secours a-t-il la forme attendue (10 signes de l'alphabet) ?
 * @param {string} value
 */
export function isRecoveryCode(value) {
    return RECOVERY.test(cleanRecoveryCode(value));
}

/**
 * Champ unique « code de l'application ou code de secours » (désactivation) : la clé à envoyer
 * selon la forme saisie, ou null si elle ne ressemble à aucun des deux.
 * @param {string} value
 * @returns {{ code: string }|{ recovery_code: string }|null}
 */
export function secondFactorPayload(value) {
    if (isTotpCode(value)) return { code: cleanCode(value) };
    if (isRecoveryCode(value)) return { recovery_code: cleanRecoveryCode(value) };
    return null;
}

/**
 * Contenu du fichier texte des codes de secours : une ligne de titre, une ligne vide, un code par
 * ligne, fin de ligne finale.
 * @param {string[]} codes
 * @param {string} title
 */
export function recoveryCodesText(codes, title) {
    return [title, '', ...codes].join('\n') + '\n';
}

/** Stockage local : invitation à activer la double authentification fermée (profil des relecteurs). */
export const INVITE_DISMISSED_KEY = 'vff:two-factor-invite:v1';

/**
 * L'invitation a-t-elle été fermée dans ce navigateur ? Faux sans stockage (rendu serveur, mode privé
 * strict) : l'invitation reste alors affichée.
 * @param {Pick<Storage, 'getItem'>|null|undefined} storage
 */
export function inviteDismissed(storage) {
    try {
        return storage?.getItem(INVITE_DISMISSED_KEY) === '1';
    } catch {
        return false;
    }
}

/**
 * Ferme l'invitation pour ce navigateur (rien n'est envoyé au serveur).
 * @param {Pick<Storage, 'setItem'>|null|undefined} storage
 */
export function dismissInvite(storage) {
    try {
        storage?.setItem(INVITE_DISMISSED_KEY, '1');
    } catch {
        // Stockage refusé (mode privé strict) : l'invitation se refermera seulement pour cette page.
    }
}
