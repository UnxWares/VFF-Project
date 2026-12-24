<script>
    import { tick } from 'svelte';
    import { Link, useForm } from '@inertiajs/svelte';
    import Layout from '$components/Layout.svelte';
    import AuthCard from '$components/AuthCard.svelte';
    import Field from '$components/ui/Field.svelte';
    import { cleanCode, cleanRecoveryCode, isRecoveryCode, isTotpCode } from '$lib/twoFactor.js';
    import { focusFirstError } from './authForm.js';
    import { i18n } from '$lib/i18n.js';

    /**
     * Second temps de la connexion (TwoFactorChallengeController) : code à 6 chiffres de
     * l'application d'authentification, ou code de secours ; case « ne plus demander de code sur cet
     * appareil » (`trusted_device_days` jours au plus). Le mot de passe a déjà été vérifié.
     */
    /** @type {{ trusted_device_days?: number }} */
    let { trusted_device_days = 30 } = $props();

    const form = useForm({ code: '', recovery_code: '', trust_device: false });
    let recovery = $state(false);

    /** @type {'code' | 'recovery_code'} */
    let field = $derived(recovery ? 'recovery_code' : 'code');

    async function toggle() {
        recovery = !recovery;
        form.clearErrors();
        form.reset('code', 'recovery_code');
        await tick();
        document.getElementById(recovery ? 'recovery-code' : 'code')?.focus();
    }

    function submit(e) {
        e.preventDefault();
        form.clearErrors();
        const value = recovery ? form.recovery_code : form.code;
        const valid = recovery ? isRecoveryCode(value) : isTotpCode(value);
        if (!valid) {
            form.setError(
                field,
                value.trim()
                    ? $i18n.t(
                          recovery
                              ? 'two_factor.errors.invalid_recovery'
                              : 'two_factor.errors.code_format',
                      )
                    : $i18n.t('two_factor.errors.code_required'),
            );
            focusFirstError([recovery ? 'recovery-code' : 'code']);
            return;
        }
        form.transform((data) =>
            recovery
                ? {
                      recovery_code: cleanRecoveryCode(data.recovery_code),
                      trust_device: data.trust_device,
                  }
                : { code: cleanCode(data.code), trust_device: data.trust_device },
        ).post('/two-factor-challenge', {
            onError: () => focusFirstError([recovery ? 'recovery-code' : 'code']),
            onFinish: () => form.reset('code', 'recovery_code'),
        });
    }
</script>

<svelte:head>
    <title>{$i18n.t('two_factor.challenge.title')} - VFF</title>
</svelte:head>

<Layout compactHeader>
    <main>
        <AuthCard
            title={$i18n.t('two_factor.challenge.title')}
            subtitle={$i18n.t(
                recovery
                    ? 'two_factor.challenge.subtitle_recovery'
                    : 'two_factor.challenge.subtitle',
            )}
        >
            <form class="auth-form" onsubmit={submit} novalidate>
                {#if recovery}
                    <Field
                        id="recovery-code"
                        label={$i18n.t('two_factor.challenge.recovery_label')}
                        hint={$i18n.t('two_factor.challenge.recovery_hint')}
                        error={form.errors.recovery_code}
                        required
                    >
                        {#snippet children(attrs)}
                            <!-- svelte-ignore a11y_autofocus -->
                            <input
                                {...attrs}
                                name="recovery_code"
                                class="vff-input code-input"
                                type="text"
                                autocomplete="off"
                                autocapitalize="none"
                                spellcheck="false"
                                maxlength="32"
                                required
                                autofocus
                                bind:value={form.recovery_code}
                            />
                        {/snippet}
                    </Field>
                {:else}
                    <Field
                        id="code"
                        label={$i18n.t('two_factor.code_label')}
                        hint={$i18n.t('two_factor.code_hint')}
                        error={form.errors.code}
                        required
                    >
                        {#snippet children(attrs)}
                            <!-- svelte-ignore a11y_autofocus -->
                            <input
                                {...attrs}
                                name="code"
                                class="vff-input code-input"
                                type="text"
                                inputmode="numeric"
                                autocomplete="one-time-code"
                                pattern="[0-9 ]*"
                                maxlength="8"
                                required
                                autofocus
                                bind:value={form.code}
                            />
                        {/snippet}
                    </Field>
                {/if}

                <div class="vff-field">
                    <label class="vff-check">
                        <input
                            type="checkbox"
                            name="trust_device"
                            aria-describedby="trust-hint"
                            bind:checked={form.trust_device}
                        />
                        <span
                            >{$i18n.t('two_factor.challenge.trust_device', {
                                days: trusted_device_days,
                            })}</span
                        >
                    </label>
                    <p class="vff-hint" id="trust-hint">
                        {$i18n.t('two_factor.challenge.trust_hint')}
                    </p>
                </div>

                <div class="auth-actions">
                    <button type="submit" class="vff-btn primary block" disabled={form.processing}>
                        {$i18n.t('two_factor.challenge.submit')}
                    </button>
                </div>

                <div class="auth-links">
                    <button type="button" class="switch" onclick={toggle}>
                        {$i18n.t(
                            recovery
                                ? 'two_factor.challenge.use_code'
                                : 'two_factor.challenge.use_recovery',
                        )}
                    </button>
                    <Link href="/login">{$i18n.t('two_factor.challenge.cancel')}</Link>
                </div>

                <p class="lost">
                    {$i18n.t('two_factor.challenge.lost', { email: 'contact@vff-project.org' })}
                </p>
            </form>
        </AuthCard>
    </main>
</Layout>

<style>
    .code-input {
        font-family:
            'SF Mono', 'Cascadia Code', 'JetBrains Mono', Consolas, 'Liberation Mono', monospace;
        font-size: 1.375rem;
        letter-spacing: 0.12em;
    }
    /* Bouton qui change le champ : il a l'apparence des liens voisins (.auth-links). */
    .switch {
        min-height: 44px;
        padding: 4px 0;
        border: 0;
        background: none;
        color: var(--vff-link);
        font: inherit;
        font-weight: 600;
        text-align: left;
        text-decoration: underline;
        text-underline-offset: 0.18em;
        cursor: pointer;
    }
    .switch:hover {
        text-decoration-thickness: 2px;
    }
    .lost {
        margin: 0;
        font-size: var(--vff-fs-sm);
        line-height: 1.5;
        color: var(--vff-text-muted);
        overflow-wrap: anywhere;
    }
</style>
