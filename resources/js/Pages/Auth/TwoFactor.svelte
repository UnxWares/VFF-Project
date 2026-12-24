<script>
    import { Link, useForm, page, router } from '@inertiajs/svelte';
    import Layout from '$components/Layout.svelte';
    import PageHero from '$components/PageHero.svelte';
    import Field from '$components/ui/Field.svelte';
    import Notice from '$components/ui/Notice.svelte';
    import PasswordField from './PasswordField.svelte';
    import { focusFirstError } from './authForm.js';
    import {
        cleanCode,
        isTotpCode,
        recoveryCodesText,
        secondFactorPayload,
    } from '$lib/twoFactor.js';
    import { i18n } from '$lib/i18n.js';

    /**
     * Page « Double authentification » (TwoFactorController) : état, activation en deux temps (mot de
     * passe, puis QR code ou clé et premier code), codes de secours montrés une seule fois,
     * renouvellement des codes, appareils de confiance, désactivation confirmée dans une fenêtre
     * modale native. `required` : le réglage auth.two_factor.required_roles l'impose au rôle du compte.
     *
     * @type {{ two_factor: {
     *   enabled: boolean, confirmed_at: string|null, required: boolean,
     *   recovery_codes_left: number, recovery_codes_total: number,
     *   trusted_devices: number, trusted_device_days: number,
     *   setup: { qr: { size: number, path: string }, secret: string, issuer: string, account: string }|null,
     *   recovery_codes: string[]|null, return_to: string|null
     * } }}
     */
    let { two_factor } = $props();

    let flash = $derived(page.props.flash?.success ?? null);
    let flashError = $derived(page.props.flash?.error ?? null);
    let since = $derived(
        two_factor.confirmed_at
            ? new Date(two_factor.confirmed_at).toLocaleDateString($i18n.language, {
                  day: 'numeric',
                  month: 'long',
                  year: 'numeric',
              })
            : null,
    );
    let qrSize = $derived(two_factor.setup ? two_factor.setup.qr.size + 8 : 0);

    const enableForm = useForm({ password: '' });
    const confirmForm = useForm({ code: '' });
    const regenerateForm = useForm({ password: '', code: '' });
    const disableForm = useForm({ password: '', second_factor: '' });
    /** Erreur du second facteur : saisi dans `second_factor`, rendu par le serveur sous la clé envoyée. */
    const disableFactorError = $derived.by(() => {
        const errors = /** @type {Record<string, string | undefined>} */ (disableForm.errors);
        return errors.second_factor ?? errors.code ?? errors.recovery_code;
    });
    let disableDialog = $state();
    let copyStatus = $state('');

    const ERROR_FIELDS = {
        enable: ['enable-password'],
        confirm: ['setup-code'],
        regenerate: ['regenerate-password', 'regenerate-code'],
        disable: ['disable-password', 'disable-code'],
    };

    /** Message d'un code mal formé : vide ou pas au format. */
    function codeError(value) {
        return $i18n.t(
            String(value ?? '').trim()
                ? 'two_factor.errors.code_format'
                : 'two_factor.errors.code_required',
        );
    }

    function startSetup(e) {
        e.preventDefault();
        enableForm.clearErrors();
        if (!enableForm.password) {
            enableForm.setError('password', $i18n.t('two_factor.errors.password_required'));
            focusFirstError(ERROR_FIELDS.enable);
            return;
        }
        enableForm.post('/profile/two-factor', {
            preserveScroll: true,
            onError: () => focusFirstError(ERROR_FIELDS.enable),
            onFinish: () => enableForm.reset('password'),
        });
    }

    function confirmSetup(e) {
        e.preventDefault();
        confirmForm.clearErrors();
        if (!isTotpCode(confirmForm.code)) {
            confirmForm.setError('code', codeError(confirmForm.code));
            focusFirstError(ERROR_FIELDS.confirm);
            return;
        }
        confirmForm
            .transform((data) => ({ code: cleanCode(data.code) }))
            .post('/profile/two-factor/confirm', {
                preserveScroll: true,
                onError: () => focusFirstError(ERROR_FIELDS.confirm),
                onFinish: () => confirmForm.reset('code'),
            });
    }

    function cancelSetup() {
        router.delete('/profile/two-factor/setup', { preserveScroll: true });
    }

    function regenerate(e) {
        e.preventDefault();
        regenerateForm.clearErrors();
        /** @type {Record<string, string>} */
        const errors = {};
        if (!regenerateForm.password) {
            errors.password = $i18n.t('two_factor.errors.password_required');
        }
        if (!isTotpCode(regenerateForm.code)) {
            errors.code = codeError(regenerateForm.code);
        }
        if (Object.keys(errors).length > 0) {
            regenerateForm.setError(errors);
            focusFirstError(ERROR_FIELDS.regenerate);
            return;
        }
        regenerateForm
            .transform((data) => ({ password: data.password, code: cleanCode(data.code) }))
            .post('/profile/two-factor/recovery-codes', {
                preserveScroll: true,
                onError: () => focusFirstError(ERROR_FIELDS.regenerate),
                onFinish: () => regenerateForm.reset(),
            });
    }

    function openDisable() {
        disableForm.reset();
        disableForm.clearErrors();
        disableDialog.showModal();
    }

    function confirmDisable(e) {
        e.preventDefault();
        disableForm.clearErrors();
        /** @type {Record<string, string>} */
        const errors = {};
        if (!disableForm.password) {
            errors.password = $i18n.t('two_factor.errors.password_required');
        }
        const factor = secondFactorPayload(disableForm.second_factor);
        if (factor === null) {
            errors.second_factor = codeError(disableForm.second_factor);
        }
        if (Object.keys(errors).length > 0) {
            disableForm.setError(errors);
            focusFirstError(ERROR_FIELDS.disable);
            return;
        }
        disableForm
            .transform((data) => ({ password: data.password, ...factor }))
            .delete('/profile/two-factor', {
                preserveScroll: true,
                onSuccess: () => disableDialog.close(),
                onError: () => focusFirstError(ERROR_FIELDS.disable),
                onFinish: () => disableForm.reset(),
            });
    }

    function forgetDevices() {
        router.delete('/profile/two-factor/devices', { preserveScroll: true });
    }

    async function copy(text, message) {
        copyStatus = '';
        try {
            await navigator.clipboard.writeText(text);
            copyStatus = message;
        } catch {
            copyStatus = '';
        }
    }

    function download() {
        const text = recoveryCodesText(
            two_factor.recovery_codes ?? [],
            $i18n.t('two_factor.codes.file_title', {
                account: page.props.auth?.user?.email ?? '',
            }),
        );
        const url = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = 'vff-recovery-codes.txt';
        document.body.append(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    }
</script>

<svelte:head>
    <title>{$i18n.t('two_factor.title')} - VFF</title>
</svelte:head>

<Layout compactHeader>
    <main>
        <PageHero title={$i18n.t('two_factor.title')} subtitle={$i18n.t('two_factor.subtitle')} />

        <div class="vff-container two-factor-page">
            <div class="messages" aria-live="polite">
                {#if flash}
                    <Notice tone="success" live="off">{flash}</Notice>
                {/if}
                {#if flashError}
                    <Notice tone="warning" live="off">{flashError}</Notice>
                {/if}
            </div>

            {#if two_factor.required && !two_factor.enabled}
                <Notice tone="warning" live="off" title={$i18n.t('two_factor.required.title')}>
                    <p>{$i18n.t('two_factor.required.text')}</p>
                </Notice>
            {/if}

            <section class="vff-panel" aria-labelledby="status-title">
                <h2 id="status-title" class="status-title">
                    {$i18n.t('two_factor.status.label')}
                    <span class="vff-badge {two_factor.enabled ? 'success' : 'muted'}"
                        >{$i18n.t(
                            two_factor.enabled ? 'two_factor.status.on' : 'two_factor.status.off',
                        )}</span
                    >
                </h2>
                {#if two_factor.enabled && since}
                    <p>
                        <time datetime={two_factor.confirmed_at}
                            >{$i18n.t('two_factor.status.since', { date: since })}</time
                        >
                    </p>
                {:else if !two_factor.required}
                    <p>{$i18n.t('two_factor.required.optional')}</p>
                {/if}
                {#if !two_factor.enabled}
                    <p class="muted">{$i18n.t('two_factor.apps')}</p>
                {/if}
            </section>

            {#if two_factor.recovery_codes}
                <section class="vff-panel" aria-labelledby="codes-title">
                    <h2 id="codes-title">{$i18n.t('two_factor.codes.title')}</h2>
                    <p>{$i18n.t('two_factor.codes.intro')}</p>
                    <ol class="code-list" aria-label={$i18n.t('two_factor.codes.list_label')}>
                        {#each two_factor.recovery_codes as code (code)}
                            <li><code>{code}</code></li>
                        {/each}
                    </ol>
                    <div class="actions">
                        <button
                            type="button"
                            class="vff-btn secondary"
                            onclick={() =>
                                copy(
                                    (two_factor.recovery_codes ?? []).join('\n'),
                                    $i18n.t('two_factor.codes.copied'),
                                )}
                        >
                            <i class="bi bi-clipboard" aria-hidden="true"></i>
                            {$i18n.t('two_factor.codes.copy')}
                        </button>
                        <button type="button" class="vff-btn secondary" onclick={download}>
                            <i class="bi bi-download" aria-hidden="true"></i>
                            {$i18n.t('two_factor.codes.download')}
                        </button>
                        {#if two_factor.return_to}
                            <Link class="vff-btn primary" href={two_factor.return_to}
                                >{$i18n.t('two_factor.codes.continue')}</Link
                            >
                        {/if}
                    </div>
                    <p class="copy-status" role="status">{copyStatus}</p>
                </section>
            {/if}

            {#if !two_factor.enabled && two_factor.setup}
                <section class="vff-panel" aria-labelledby="setup-title">
                    <h2 id="setup-title">{$i18n.t('two_factor.setup.title')}</h2>
                    <p>{$i18n.t('two_factor.setup.scan')}</p>
                    <div class="qr-wrap">
                        <svg
                            class="qr"
                            viewBox="-4 -4 {qrSize} {qrSize}"
                            width="232"
                            height="232"
                            role="img"
                            aria-label={$i18n.t('two_factor.setup.qr_label', {
                                account: two_factor.setup.account,
                                issuer: two_factor.setup.issuer,
                            })}
                        >
                            <rect x="-4" y="-4" width={qrSize} height={qrSize} fill="#fff" />
                            <path
                                d={two_factor.setup.qr.path}
                                fill="#000"
                                shape-rendering="crispEdges"
                            />
                        </svg>
                    </div>
                    <p>{$i18n.t('two_factor.setup.manual')}</p>
                    <div class="secret-row">
                        <p class="secret">
                            <span class="vff-sr-only"
                                >{$i18n.t('two_factor.setup.secret_label')} :</span
                            >
                            <code>{two_factor.setup.secret}</code>
                        </p>
                        <button
                            type="button"
                            class="vff-btn secondary"
                            onclick={() =>
                                copy(
                                    two_factor.setup?.secret.replaceAll(' ', '') ?? '',
                                    $i18n.t('two_factor.setup.copied'),
                                )}
                        >
                            <i class="bi bi-clipboard" aria-hidden="true"></i>
                            {$i18n.t('two_factor.setup.copy')}
                        </button>
                    </div>
                    <p class="copy-status" role="status">{copyStatus}</p>
                    <p class="muted">{$i18n.t('two_factor.setup.secret_warning')}</p>

                    <form class="form" onsubmit={confirmSetup} novalidate>
                        <p>{$i18n.t('two_factor.setup.enter_code')}</p>
                        <Field
                            id="setup-code"
                            label={$i18n.t('two_factor.code_label')}
                            hint={$i18n.t('two_factor.code_hint')}
                            error={confirmForm.errors.code}
                            required
                        >
                            {#snippet children(attrs)}
                                <input
                                    {...attrs}
                                    name="code"
                                    class="vff-input code-input"
                                    type="text"
                                    inputmode="numeric"
                                    autocomplete="one-time-code"
                                    maxlength="8"
                                    required
                                    bind:value={confirmForm.code}
                                />
                            {/snippet}
                        </Field>
                        <div class="actions">
                            <button
                                type="submit"
                                class="vff-btn primary"
                                disabled={confirmForm.processing}
                            >
                                {$i18n.t('two_factor.setup.confirm')}
                            </button>
                            <button type="button" class="vff-btn secondary" onclick={cancelSetup}>
                                {$i18n.t('two_factor.setup.cancel')}
                            </button>
                        </div>
                    </form>
                </section>
            {:else if !two_factor.enabled}
                <section class="vff-panel" aria-labelledby="enable-title">
                    <h2 id="enable-title">{$i18n.t('two_factor.enable.title')}</h2>
                    <form class="form" onsubmit={startSetup} novalidate>
                        <PasswordField
                            id="enable-password"
                            name="password"
                            label={$i18n.t('two_factor.password_label')}
                            hint={$i18n.t('two_factor.password_hint')}
                            error={enableForm.errors.password}
                            bind:value={enableForm.password}
                        />
                        <div class="actions">
                            <button
                                type="submit"
                                class="vff-btn primary"
                                disabled={enableForm.processing}
                            >
                                {$i18n.t('two_factor.enable.submit')}
                            </button>
                        </div>
                    </form>
                </section>
            {:else}
                <section class="vff-panel" aria-labelledby="regenerate-title">
                    <h2 id="regenerate-title">{$i18n.t('two_factor.regenerate.title')}</h2>
                    <p>
                        {$i18n.t('two_factor.codes.remaining', {
                            count: two_factor.recovery_codes_left,
                            total: two_factor.recovery_codes_total,
                        })}
                    </p>
                    {#if two_factor.recovery_codes_left <= 2}
                        <Notice tone="warning" live="off">{$i18n.t('two_factor.codes.low')}</Notice>
                    {/if}
                    <form class="form" onsubmit={regenerate} novalidate>
                        <p class="muted">{$i18n.t('two_factor.regenerate.intro')}</p>
                        <PasswordField
                            id="regenerate-password"
                            name="password"
                            label={$i18n.t('two_factor.password_label')}
                            error={regenerateForm.errors.password}
                            bind:value={regenerateForm.password}
                        />
                        <Field
                            id="regenerate-code"
                            label={$i18n.t('two_factor.code_label')}
                            hint={$i18n.t('two_factor.code_hint')}
                            error={regenerateForm.errors.code}
                            required
                        >
                            {#snippet children(attrs)}
                                <input
                                    {...attrs}
                                    name="code"
                                    class="vff-input code-input"
                                    type="text"
                                    inputmode="numeric"
                                    autocomplete="one-time-code"
                                    maxlength="8"
                                    required
                                    bind:value={regenerateForm.code}
                                />
                            {/snippet}
                        </Field>
                        <div class="actions">
                            <button
                                type="submit"
                                class="vff-btn secondary"
                                disabled={regenerateForm.processing}
                            >
                                {$i18n.t('two_factor.regenerate.submit')}
                            </button>
                        </div>
                    </form>
                </section>

                <section class="vff-panel" aria-labelledby="devices-title">
                    <h2 id="devices-title">{$i18n.t('two_factor.devices.title')}</h2>
                    {#if two_factor.trusted_devices > 0}
                        <p>
                            {$i18n.t('two_factor.devices.count', {
                                count: two_factor.trusted_devices,
                                days: two_factor.trusted_device_days,
                            })}
                        </p>
                        <div class="actions">
                            <button type="button" class="vff-btn secondary" onclick={forgetDevices}>
                                {$i18n.t('two_factor.devices.forget')}
                            </button>
                        </div>
                    {:else}
                        <p>{$i18n.t('two_factor.devices.none')}</p>
                    {/if}
                </section>

                <section class="vff-panel" aria-labelledby="disable-title">
                    <h2 id="disable-title">{$i18n.t('two_factor.disable.title')}</h2>
                    <p>{$i18n.t('two_factor.disable.intro')}</p>
                    {#if two_factor.required}
                        <p>{$i18n.t('two_factor.disable.intro_required')}</p>
                    {/if}
                    <div class="actions">
                        <button type="button" class="vff-btn danger" onclick={openDisable}>
                            {$i18n.t('two_factor.disable.submit')}
                        </button>
                    </div>
                </section>
            {/if}
        </div>

        <dialog
            bind:this={disableDialog}
            class="disable-dialog"
            aria-labelledby="disable-dialog-title"
            aria-describedby="disable-dialog-text"
        >
            <form class="form" onsubmit={confirmDisable} novalidate>
                <h2 id="disable-dialog-title">{$i18n.t('two_factor.disable.confirm_title')}</h2>
                <p id="disable-dialog-text">
                    {$i18n.t('two_factor.disable.intro')}
                    {#if two_factor.required}{$i18n.t('two_factor.disable.intro_required')}{/if}
                </p>
                <PasswordField
                    id="disable-password"
                    name="password"
                    label={$i18n.t('two_factor.password_label')}
                    error={disableForm.errors.password}
                    bind:value={disableForm.password}
                />
                <Field
                    id="disable-code"
                    label={$i18n.t('two_factor.code_or_recovery_label')}
                    error={disableFactorError}
                    required
                >
                    {#snippet children(attrs)}
                        <input
                            {...attrs}
                            name="second_factor"
                            class="vff-input code-input"
                            type="text"
                            autocomplete="one-time-code"
                            autocapitalize="none"
                            spellcheck="false"
                            maxlength="32"
                            required
                            bind:value={disableForm.second_factor}
                        />
                    {/snippet}
                </Field>
                <div class="dialog-actions">
                    <button
                        type="button"
                        class="vff-btn secondary"
                        onclick={() => disableDialog.close()}
                    >
                        {$i18n.t('two_factor.disable.cancel')}
                    </button>
                    <button type="submit" class="vff-btn danger" disabled={disableForm.processing}>
                        {$i18n.t('two_factor.disable.submit')}
                    </button>
                </div>
            </form>
        </dialog>
    </main>
</Layout>

<style>
    .two-factor-page {
        display: flex;
        flex-direction: column;
        gap: var(--vff-block-space);
        max-width: calc(720px + 2 * var(--vff-gutter));
        padding-block: var(--vff-section-space);
    }
    .messages {
        display: flex;
        flex-direction: column;
        gap: var(--vff-space-3);
    }
    .messages:empty {
        display: none;
    }
    .two-factor-page :global(.vff-notice p) {
        margin: 0;
    }
    section {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: var(--vff-space-3);
        min-width: 0;
    }
    h2 {
        margin: 0;
        font-family: var(--vff-font-display);
        font-size: var(--vff-fs-h3);
        line-height: var(--vff-lh-heading);
    }
    .status-title {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: var(--vff-space-3);
    }
    section p {
        max-width: var(--vff-measure);
        margin: 0;
        font-size: var(--vff-fs-body);
        line-height: var(--vff-lh-body);
    }
    .muted {
        color: var(--vff-text-muted);
    }
    .form {
        display: flex;
        flex-direction: column;
        gap: 20px;
        width: 100%;
        max-width: 440px;
    }
    .actions {
        display: flex;
        flex-wrap: wrap;
        gap: var(--vff-space-3);
    }
    .code-input,
    .secret code,
    .code-list code {
        font-family:
            'SF Mono', 'Cascadia Code', 'JetBrains Mono', Consolas, 'Liberation Mono', monospace;
    }
    .code-input {
        font-size: 1.25rem;
        letter-spacing: 0.1em;
    }

    /* QR code : modules noirs sur fond blanc dans les deux thèmes (les lecteurs ont besoin du contraste). */
    .qr-wrap {
        padding: var(--vff-space-3);
        border: 1px solid var(--vff-border-strong);
        border-radius: var(--vff-radius-md);
        background-color: #fff;
        line-height: 0;
    }
    .qr {
        display: block;
        width: min(232px, 66vw);
        height: auto;
    }
    .secret-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: var(--vff-space-3);
        max-width: 100%;
    }
    .secret {
        min-width: 0;
    }
    .secret code {
        display: inline-block;
        max-width: 100%;
        padding: 6px 12px;
        border-radius: var(--vff-radius-sm);
        background-color: var(--vff-bg-muted);
        font-size: var(--vff-fs-body);
        letter-spacing: 0.06em;
        overflow-wrap: anywhere;
    }
    .copy-status:empty {
        display: none;
    }

    .code-list {
        display: grid;
        grid-template-columns: repeat(2, max-content);
        gap: var(--vff-space-2) 40px;
        margin: 0;
        padding: 16px 24px 16px 48px;
        border-radius: var(--vff-radius-md);
        background-color: var(--vff-bg-muted);
        font-size: var(--vff-fs-body);
    }
    .code-list code {
        font-size: var(--vff-fs-body);
        letter-spacing: 0.05em;
    }

    /* Fenêtre de confirmation de la désactivation (même allure que la suppression du compte). */
    .disable-dialog {
        width: min(520px, calc(100vw - 32px));
        max-width: none;
        max-height: calc(100dvh - 32px);
        padding: 0;
        border: 1px solid var(--vff-border-strong);
        border-radius: var(--vff-radius-lg);
        background-color: var(--vff-bg-elevated);
        box-shadow: var(--vff-shadow-popover);
        color: var(--vff-text);
    }
    .disable-dialog:modal {
        overscroll-behavior: contain;
    }
    .disable-dialog::backdrop {
        background-color: rgb(0 0 0 / 0.55);
    }
    .disable-dialog .form {
        max-width: none;
        padding: 28px;
    }
    .disable-dialog h2 {
        text-wrap: balance;
    }
    .disable-dialog p {
        margin: 0;
        font-size: var(--vff-fs-md);
        line-height: 1.5;
    }
    .dialog-actions {
        display: flex;
        flex-wrap: wrap;
        justify-content: flex-end;
        gap: var(--vff-space-3);
    }

    @media (max-width: 600px) {
        .actions :global(.vff-btn),
        .dialog-actions :global(.vff-btn) {
            width: 100%;
        }
        .code-list {
            grid-template-columns: max-content;
        }
        .disable-dialog .form {
            padding: 20px 16px;
        }
    }
</style>
