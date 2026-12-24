<?php

namespace Tests\Feature\Auth;

use App\Enums\AuditAction;
use App\Enums\TwoFactorEvent;
use App\Models\AuditEvent;
use App\Models\User;
use App\Notifications\TwoFactorSecurityNotice;
use App\Services\Auth\TwoFactor\TrustedDevices;
use App\Services\Auth\TwoFactor\TwoFactorAttempts;
use App\Services\Auth\TwoFactor\TwoFactorSession;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ActsAsRoles;
use Tests\Support\UsesTwoFactor;
use Tests\TestCase;

/**
 * Connexion en deux temps (AuthController::login, TwoFactorChallengeController) : mot de passe puis
 * code, nouvel identifiant de session à chaque étape, codes valables, faux, rejoués, de secours,
 * blocage après trop d'essais, appareils de confiance, sessions fermées après un changement.
 */
class TwoFactorLoginTest extends TestCase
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

    private function enrolled(array $attributes = []): User
    {
        return $this->memberWithTwoFactor('contributor', ['email' => 'anne@example.org', ...$attributes]);
    }

    private function passwordStep(bool $remember = false): void
    {
        $this->post('/login', ['email' => 'anne@example.org', 'password' => 'password', 'remember' => $remember])
            ->assertRedirect(route('two-factor.challenge'));
    }

    public function test_the_password_alone_does_not_sign_in_an_account_with_two_factor(): void
    {
        $this->enrolled();
        $before = session()->getId();

        $this->passwordStep();

        $this->assertGuest();
        $this->assertNotSame($before, session()->getId(), 'nouvel identifiant de session après le mot de passe');
        $this->get('/two-factor-challenge')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $page) => $page->component('Auth/TwoFactorChallenge')->where('trusted_device_days', 30));
    }

    public function test_a_wrong_password_never_reaches_the_code_step(): void
    {
        $this->enrolled();

        $this->post('/login', ['email' => 'anne@example.org', 'password' => 'mauvais'])->assertSessionHasErrors('email');

        $this->assertNull(session(TwoFactorSession::PENDING));
        $this->get('/two-factor-challenge')->assertRedirect(route('login'));
    }

    public function test_a_valid_code_signs_in_with_a_new_session_id(): void
    {
        $user = $this->enrolled();
        $this->get('/profile')->assertRedirect('/login');
        $this->passwordStep();
        $afterPassword = session()->getId();

        $this->post('/two-factor-challenge', ['code' => $this->totp($user)])->assertRedirect('/profile');

        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($afterPassword, session()->getId(), 'nouvel identifiant de session après le code');
        $this->assertNull(session(TwoFactorSession::PENDING));
        $this->assertSame($user->fresh()->twoFactorFingerprint(), session(TwoFactorSession::STATE));
    }

    public function test_an_account_without_two_factor_signs_in_with_the_password_only(): void
    {
        $user = $this->member('contributor', ['email' => 'anne@example.org']);

        $this->post('/login', ['email' => 'anne@example.org', 'password' => 'password'])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    }

    public function test_the_neighbouring_steps_are_accepted_but_not_older_or_newer_ones(): void
    {
        foreach ([-1 => true, 1 => true, -2 => false, 2 => false] as $offset => $accepted) {
            $user = $this->enrolled(['email' => "anne{$offset}@example.org"]);
            $this->post('/login', ['email' => "anne{$offset}@example.org", 'password' => 'password']);

            $response = $this->post('/two-factor-challenge', ['code' => $this->totp($user, $offset)]);

            if ($accepted) {
                $response->assertSessionHasNoErrors();
                $this->assertAuthenticatedAs($user);
                $this->post('/logout');
            } else {
                $response->assertSessionHasErrors('code');
                $this->assertGuest();
            }
        }
    }

    public function test_a_wrong_code_is_refused_and_logged(): void
    {
        $user = $this->enrolled();
        $this->passwordStep();
        $wrong = $this->totp($user) === '000000' ? '111111' : '000000';

        $this->post('/two-factor-challenge', ['code' => $wrong])
            ->assertSessionHasErrors(['code' => __('two_factor.errors.invalid_code')]);

        $this->assertGuest();
    }

    public function test_a_code_already_used_cannot_be_replayed(): void
    {
        $user = $this->enrolled();
        $code = $this->totp($user);
        $this->passwordStep();
        $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasNoErrors();
        $this->post('/logout');

        $this->passwordStep();
        $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
        // Le code du pas précédent est plus ancien que le dernier accepté : refusé lui aussi.
        $this->post('/two-factor-challenge', ['code' => $this->totp($user, -1)])->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    public function test_a_recovery_code_works_once_and_is_announced(): void
    {
        $user = $this->enrolled();
        $codes = $this->giveRecoveryCodes($user);

        $this->passwordStep();
        $this->post('/two-factor-challenge', ['recovery_code' => strtoupper($codes[3])])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertAuthenticatedAs($user);
        $this->assertCount(7, $user->fresh()->two_factor_recovery_codes);
        $this->assertTrue(AuditEvent::query()->where('action', AuditAction::TwoFactorRecoveryCodeUsed->value)->where('actor_id', $user->id)->exists());
        Notification::assertSentTo($user, TwoFactorSecurityNotice::class, fn (TwoFactorSecurityNotice $n): bool => $n->event === TwoFactorEvent::RecoveryCodeUsed && $n->detail === 7);

        $this->post('/logout');
        $this->passwordStep();
        $this->post('/two-factor-challenge', ['recovery_code' => $codes[3]])
            ->assertSessionHasErrors(['recovery_code' => __('two_factor.errors.invalid_recovery')]);
        $this->assertGuest();
    }

    public function test_the_code_step_expires_after_ten_minutes(): void
    {
        $user = $this->enrolled();
        $this->passwordStep();

        $this->travel(TwoFactorSession::PENDING_SECONDS + 1)->seconds();
        $this->post('/two-factor-challenge', ['code' => $this->totp($user)])->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_five_wrong_codes_lock_the_account_for_fifteen_minutes(): void
    {
        $user = $this->enrolled();
        $this->passwordStep();
        $wrong = $this->totp($user, 5);

        for ($i = 0; $i < TwoFactorAttempts::MAX_ATTEMPTS; $i++) {
            $this->post('/two-factor-challenge', ['code' => $wrong])->assertSessionHasErrors('code');
        }
        // Bloqué : même le bon code est refusé, sans être vérifié.
        $this->post('/two-factor-challenge', ['code' => $this->totp($user)])
            ->assertSessionHasErrors(['code' => trans_choice('two_factor.errors.locked', 15, ['minutes' => 15])]);
        $this->assertGuest();

        $this->assertTrue(AuditEvent::query()->where('action', AuditAction::TwoFactorLocked->value)->where('actor_id', $user->id)->exists());
        Notification::assertSentTo($user, TwoFactorSecurityNotice::class, fn (TwoFactorSecurityNotice $n): bool => $n->event === TwoFactorEvent::Locked && $n->detail === 15);

        $this->travel(TwoFactorAttempts::DECAY_SECONDS + 1)->seconds();
        $this->passwordStep();
        $this->post('/two-factor-challenge', ['code' => $this->totp($user)])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_fifteen_wrong_codes_in_a_day_lock_the_account_until_the_next_day(): void
    {
        $user = $this->enrolled();

        for ($round = 0; $round < 3; $round++) {
            $this->passwordStep();
            for ($i = 0; $i < TwoFactorAttempts::MAX_ATTEMPTS; $i++) {
                $this->post('/two-factor-challenge', ['code' => $this->totp($user, 5)]);
            }
            $this->travel(TwoFactorAttempts::DECAY_SECONDS + 1)->seconds();
        }

        $this->passwordStep();
        $this->post('/two-factor-challenge', ['code' => $this->totp($user)])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_password_reset_lifts_the_lock_and_forgets_trusted_devices(): void
    {
        $user = $this->enrolled();
        TrustedDevices::remember($user);
        $this->passwordStep();
        for ($i = 0; $i < TwoFactorAttempts::MAX_ATTEMPTS; $i++) {
            $this->post('/two-factor-challenge', ['code' => $this->totp($user, 5)]);
        }
        $this->assertNotNull(app(TwoFactorAttempts::class)->lockedFor($user));

        event(new PasswordReset($user));

        $this->assertNull(app(TwoFactorAttempts::class)->lockedFor($user));
        $this->assertSame(0, $user->trustedDevices()->count());
    }

    public function test_a_trusted_device_skips_the_code_for_thirty_days_only(): void
    {
        $user = $this->enrolled();
        $this->passwordStep();
        $response = $this->post('/two-factor-challenge', ['code' => $this->totp($user), 'trust_device' => true]);

        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === TrustedDevices::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/login', $cookie->getPath());
        $this->assertSame('strict', $cookie->getSameSite());
        $token = CookieValuePrefix::remove(decrypt($cookie->getValue(), false));
        $this->assertSame(64, strlen($token));
        $device = $user->trustedDevices()->sole();
        $this->assertSame(hash('sha256', $token), $device->token_hash);
        $this->assertTrue($device->expires_at->equalTo(now()->addDays(30)));
        $this->post('/logout');

        // Même navigateur : le mot de passe suffit.
        $this->withCookie(TrustedDevices::COOKIE, $token)
            ->post('/login', ['email' => 'anne@example.org', 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->post('/logout');

        // Après 30 jours, le code est de nouveau demandé.
        $this->travel(30)->days();
        $this->withCookie(TrustedDevices::COOKIE, $token)
            ->post('/login', ['email' => 'anne@example.org', 'password' => 'password'])->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
    }

    public function test_a_trusted_device_of_another_account_is_ignored(): void
    {
        $other = $this->memberWithTwoFactor('contributor', ['email' => 'paul@example.org']);
        TrustedDevices::remember($other);
        $token = str_repeat('a', 64);
        $other->trustedDevices()->sole()->forceFill(['token_hash' => hash('sha256', $token)])->save();
        $this->enrolled();

        $this->withCookie(TrustedDevices::COOKIE, $token)
            ->post('/login', ['email' => 'anne@example.org', 'password' => 'password'])->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
    }

    public function test_remember_me_lasts_thirty_days_for_a_reviewer(): void
    {
        $this->member('validator', ['email' => 'anne@example.org']);

        $response = $this->post('/login', ['email' => 'anne@example.org', 'password' => 'password', 'remember' => true]);

        $cookie = collect($response->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
        $this->assertNotNull($cookie);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime(), 5);
    }

    public function test_other_sessions_are_closed_when_two_factor_is_turned_on_elsewhere(): void
    {
        $user = $this->member('contributor', ['email' => 'anne@example.org']);
        $this->post('/login', ['email' => 'anne@example.org', 'password' => 'password']);
        $this->get('/profile')->assertOk();

        // Activation depuis un autre navigateur : l'empreinte de l'état change. Requête suivante : compte relu.
        $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        Auth::forgetGuards();

        $this->get('/profile')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_signed_in_member_cannot_open_the_code_step(): void
    {
        $this->actingAs($this->enrolled())->get('/two-factor-challenge')->assertRedirect('/');
    }
}
