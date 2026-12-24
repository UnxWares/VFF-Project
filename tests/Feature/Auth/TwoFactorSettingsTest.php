<?php

namespace Tests\Feature\Auth;

use App\Enums\AuditAction;
use App\Enums\TwoFactorEvent;
use App\Models\AuditEvent;
use App\Models\User;
use App\Notifications\TwoFactorSecurityNotice;
use App\Services\Auth\TwoFactor\RecoveryCodes;
use App\Services\Auth\TwoFactor\TrustedDevices;
use App\Services\Auth\TwoFactor\TwoFactorSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ActsAsRoles;
use Tests\Support\UsesTwoFactor;
use Tests\TestCase;

/**
 * Page « Double authentification » du profil (TwoFactorController) : activation sur mot de passe puis
 * premier code, secret chiffré, codes de secours hachés et montrés une fois, renouvellement, désactivation
 * sur mot de passe et code, appareils de confiance, courriels et journal d'audit, export des données.
 */
class TwoFactorSettingsTest extends TestCase
{
    use ActsAsRoles;
    use RefreshDatabase;
    use UsesTwoFactor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTwoFactorClock();
        Notification::fake();
    }

    /** Activation commencée dans la session du test : rend le secret en attente. */
    private function startSetup(User $user): string
    {
        $this->actingAs($user)->post('/profile/two-factor', ['password' => 'password'])->assertRedirect(route('two-factor.show'));

        return (string) $user->fresh()->two_factor_secret;
    }

    public function test_the_page_shows_the_state_without_any_secret(): void
    {
        $this->actingAs($this->member('contributor'))->get('/profile/two-factor')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $page) => $page->component('Auth/TwoFactor')
                ->where('two_factor.enabled', false)
                ->where('two_factor.required', false)
                ->where('two_factor.setup', null)
                ->where('two_factor.recovery_codes', null));
    }

    public function test_guests_cannot_open_the_page(): void
    {
        $this->get('/profile/two-factor')->assertRedirect('/login');
        $this->post('/profile/two-factor', ['password' => 'password'])->assertRedirect('/login');
    }

    public function test_starting_requires_the_current_password(): void
    {
        $user = $this->member('contributor');

        $this->actingAs($user)->post('/profile/two-factor', ['password' => 'mauvais'])
            ->assertSessionHasErrors(['password' => __('two_factor.errors.password_wrong')]);

        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_the_secret_is_stored_encrypted_and_shown_only_to_the_session_that_started(): void
    {
        $user = $this->member('contributor', ['email' => 'anne@example.org']);
        $secret = $this->startSetup($user);

        $this->assertSame(32, strlen($secret));
        $raw = (string) DB::table('users')->where('id', $user->id)->value('two_factor_secret');
        $this->assertStringNotContainsString($secret, $raw);
        $this->assertSame($secret, decrypt($raw, false));
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());

        $this->get('/profile/two-factor')->assertInertia(fn (Assert $page) => $page
            ->where('two_factor.enabled', false)
            ->where('two_factor.setup.secret', trim(chunk_split($secret, 4, ' ')))
            ->where('two_factor.setup.account', 'anne@example.org')
            ->has('two_factor.setup.qr.path')
            ->where('two_factor.setup.qr.size', fn (int $size): bool => $size >= 21));

        // Une autre session du même compte ne voit pas le secret en attente.
        session()->forget(TwoFactorSession::SETUP);
        $this->get('/profile/two-factor')->assertInertia(fn (Assert $page) => $page->where('two_factor.setup', null));
    }

    public function test_a_wrong_first_code_does_not_turn_it_on(): void
    {
        $user = $this->member('contributor');
        $this->startSetup($user);

        $this->post('/profile/two-factor/confirm', ['code' => $this->totp($user, 4)])->assertSessionHasErrors('code');

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
        Notification::assertNothingSent();
    }

    public function test_the_first_code_turns_it_on_with_eight_hashed_recovery_codes_shown_once(): void
    {
        $user = $this->member('contributor');
        $rememberToken = $user->remember_token;
        $this->startSetup($user);
        $sessionBefore = session()->getId();

        $this->post('/profile/two-factor/confirm', ['code' => $this->totp($user)])
            ->assertRedirect(route('two-factor.show'))
            ->assertSessionHas('success', __('two_factor.flash.enabled'));

        $fresh = $user->fresh();
        $this->assertTrue($fresh->hasTwoFactorEnabled());
        $this->assertNotSame($rememberToken, $fresh->remember_token, 'cookies « se souvenir de moi » posés avant : invalidés');
        $this->assertNotSame($sessionBefore, session()->getId());
        $this->assertSame($fresh->twoFactorFingerprint(), session(TwoFactorSession::STATE));

        $codes = session('two_factor_recovery_codes');
        $this->assertCount(RecoveryCodes::COUNT, $codes);
        $this->assertCount(RecoveryCodes::COUNT, $fresh->two_factor_recovery_codes);
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[a-z2-9]{5}-[a-z2-9]{5}$/', $code);
            $this->assertNotContains($code, $fresh->two_factor_recovery_codes);
        }
        $raw = (string) DB::table('users')->where('id', $user->id)->value('two_factor_recovery_codes');
        foreach ($codes as $code) {
            $this->assertStringNotContainsString(str_replace('-', '', $code), $raw);
        }

        $this->get('/profile/two-factor')->assertInertia(fn (Assert $page) => $page
            ->where('two_factor.enabled', true)
            ->where('two_factor.recovery_codes', $codes)
            ->where('two_factor.recovery_codes_left', 8));
        // Montrés une seule fois.
        $this->get('/profile/two-factor')->assertInertia(fn (Assert $page) => $page->where('two_factor.recovery_codes', null));

        $this->assertTrue(AuditEvent::query()->where('action', AuditAction::TwoFactorEnabled->value)->where('actor_id', $user->id)->exists());
        Notification::assertSentTo($user, TwoFactorSecurityNotice::class, fn (TwoFactorSecurityNotice $n): bool => $n->event === TwoFactorEvent::Enabled);
    }

    public function test_the_security_mail_is_written_in_the_member_language(): void
    {
        $user = $this->member('contributor', ['locale_preference' => 'de', 'name' => 'Anna']);
        // Langue appliquée par Laravel à l'envoi (User::preferredLocale) : posée ici à la main.
        app()->setLocale($user->preferredLocale());
        $mail = (new TwoFactorSecurityNotice(TwoFactorEvent::RecoveryCodeUsed, now()->toImmutable(), 3))->toMail($user);

        $this->assertSame(__('two_factor.mail.recovery_code_used.subject', [], 'de'), $mail->subject);
        $this->assertStringContainsString('noch 3 Wiederherstellungscodes', implode(' ', $mail->introLines));
        $this->assertSame(route('two-factor.show'), $mail->actionUrl);
    }

    public function test_cancelling_the_setup_forgets_the_pending_secret(): void
    {
        $user = $this->member('contributor');
        $this->startSetup($user);

        $this->delete('/profile/two-factor/setup')->assertRedirect(route('two-factor.show'));

        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_renewing_the_recovery_codes_needs_the_password_and_a_code(): void
    {
        $user = $this->memberWithTwoFactor('contributor');
        $old = $this->giveRecoveryCodes($user);
        $this->actingAs($user);

        $this->post('/profile/two-factor/recovery-codes', ['password' => 'mauvais', 'code' => $this->totp($user)])->assertSessionHasErrors('password');
        $this->post('/profile/two-factor/recovery-codes', ['password' => 'password', 'code' => $this->totp($user, 4)])->assertSessionHasErrors('code');
        // Un code de secours ne suffit pas pour renouveler les codes.
        $this->post('/profile/two-factor/recovery-codes', ['password' => 'password', 'code' => $old[0]])->assertSessionHasErrors('code');

        $this->post('/profile/two-factor/recovery-codes', ['password' => 'password', 'code' => $this->totp($user)])
            ->assertSessionHas('success', __('two_factor.flash.regenerated'));

        $new = session('two_factor_recovery_codes');
        $this->assertCount(8, $new);
        $this->assertEmpty(array_intersect($old, $new));
        $this->assertFalse(RecoveryCodes::consume($user->fresh(), $old[0]), 'anciens codes : plus valables');
        $this->assertTrue(RecoveryCodes::consume($user->fresh(), $new[0]));
        Notification::assertSentTo($user, TwoFactorSecurityNotice::class, fn (TwoFactorSecurityNotice $n): bool => $n->event === TwoFactorEvent::RecoveryCodesRegenerated);
    }

    public function test_turning_it_off_needs_the_password_and_a_code(): void
    {
        $user = $this->memberWithTwoFactor('contributor');
        TrustedDevices::remember($user);
        $this->actingAs($user);
        session([TwoFactorSession::STATE => $user->twoFactorFingerprint()]);

        $this->delete('/profile/two-factor', ['password' => 'password'])->assertSessionHasErrors('code');
        $this->delete('/profile/two-factor', ['password' => 'mauvais', 'code' => $this->totp($user)])->assertSessionHasErrors('password');
        $this->delete('/profile/two-factor', ['password' => 'password', 'code' => $this->totp($user, 4)])->assertSessionHasErrors('code');
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());

        $this->delete('/profile/two-factor', ['password' => 'password', 'code' => $this->totp($user)])
            ->assertRedirect(route('two-factor.show'))
            ->assertSessionHas('success', __('two_factor.flash.disabled'));

        $fresh = $user->fresh();
        $this->assertFalse($fresh->hasTwoFactorEnabled());
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertSame(0, $fresh->trustedDevices()->count());
        $this->assertTrue(AuditEvent::query()->where('action', AuditAction::TwoFactorDisabled->value)->where('actor_id', $user->id)->exists());
        Notification::assertSentTo($user, TwoFactorSecurityNotice::class, fn (TwoFactorSecurityNotice $n): bool => $n->event === TwoFactorEvent::Disabled);
    }

    public function test_a_recovery_code_can_turn_it_off(): void
    {
        $user = $this->memberWithTwoFactor('contributor');
        $codes = $this->giveRecoveryCodes($user);

        $this->actingAs($user)->delete('/profile/two-factor', ['password' => 'password', 'recovery_code' => $codes[0]])
            ->assertSessionHasNoErrors();

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_forgetting_trusted_devices(): void
    {
        $user = $this->memberWithTwoFactor('contributor');
        TrustedDevices::remember($user);
        TrustedDevices::remember($user);

        $this->actingAs($user)->get('/profile/two-factor')->assertInertia(fn (Assert $page) => $page->where('two_factor.trusted_devices', 2));
        $this->delete('/profile/two-factor/devices')->assertRedirect(route('two-factor.show'));

        $this->assertSame(0, $user->trustedDevices()->count());
    }

    public function test_the_secret_and_codes_never_leave_the_server(): void
    {
        $user = $this->memberWithTwoFactor('contributor');
        $this->giveRecoveryCodes($user);
        TrustedDevices::remember($user);

        $array = $user->fresh()->toArray();
        foreach (['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step', 'password', 'remember_token'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $array);
        }

        $export = $this->actingAs($user)->get('/profile/data')->assertOk()->json();
        $this->assertSame(4, $export['version']);
        $this->assertNotNull($export['two_factor']['enabled_at']);
        $this->assertSame(8, $export['two_factor']['recovery_codes_remaining']);
        $this->assertCount(1, $export['two_factor']['trusted_devices']);
        $this->assertStringNotContainsString((string) $user->fresh()->two_factor_secret, json_encode($export));
        $this->assertStringNotContainsString('token_hash', json_encode($export));
    }

    public function test_the_team_can_reset_a_lost_two_factor_from_the_console(): void
    {
        $user = $this->memberWithTwoFactor('validator');
        TrustedDevices::remember($user);

        $this->artisan('vff:two-factor-reset', ['account' => $user->email])
            ->expectsConfirmation(sprintf('Retirer la double authentification du compte n° %d (« %s », rôle : %s) ? Identité vérifiée hors du site ?', $user->id, $user->name, 'validator'), 'yes')
            ->assertSuccessful();

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
        $this->assertSame(0, $user->trustedDevices()->count());
        $this->assertSame($user->id, AuditEvent::query()->where('action', AuditAction::TwoFactorReset->value)->sole()->context['account_id']);
        Notification::assertSentTo($user, TwoFactorSecurityNotice::class, fn (TwoFactorSecurityNotice $n): bool => $n->event === TwoFactorEvent::ResetByTeam);
    }

    public function test_the_console_reset_refuses_to_run_without_a_terminal(): void
    {
        $user = $this->memberWithTwoFactor('validator');

        $this->artisan('vff:two-factor-reset', ['account' => $user->email, '--no-interaction' => true])->assertFailed();

        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
    }
}
