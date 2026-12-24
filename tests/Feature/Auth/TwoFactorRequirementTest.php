<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Auth\TwoFactor\TwoFactorSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActsAsRoles;
use Tests\Support\UsesTwoFactor;
use Tests\TestCase;

/**
 * Obligation de la double authentification par rôle (réglage auth.two_factor.required_roles,
 * TWO_FACTOR_REQUIRED_ROLES). Décision du 24/12/2026 : coupée par défaut, rôles privilégiés compris ;
 * les deux cas sont vérifiés. Allumée, un validateur ou un administrateur sans double authentification ne
 * relit ni n'administre (pages, politiques, GraphQL) et ne crée pas de jeton d'API ; coupée, il fait tout
 * cela comme avant, et son profil l'invite discrètement à l'activer.
 */
class TwoFactorRequirementTest extends TestCase
{
    use ActsAsRoles;
    use MakesGraphQLRequests;
    use RefreshDatabase;
    use UsesTwoFactor;

    private const VALIDATE = 'mutation ($id: ID!) {
        validateContribution(id: $id, decision: APPROVE) { outcome }
    }';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTwoFactorClock();
        Notification::fake();
    }

    /** @return array<string, array{0: string}> */
    public static function reviewerRoles(): array
    {
        return ['validateur' => ['validator'], 'administrateur' => ['admin']];
    }

    public function test_the_obligation_is_off_by_default(): void
    {
        $this->assertSame([], config('auth.two_factor.required_roles'));
        foreach (UserRole::cases() as $role) {
            $this->assertFalse($role->requiresTwoFactor(), $role->value);
        }
    }

    public function test_the_setting_reads_a_comma_separated_list_of_roles(): void
    {
        config(['auth.two_factor.required_roles' => ['validator', 'admin']]);

        $this->assertTrue(UserRole::Admin->requiresTwoFactor());
        $this->assertTrue(UserRole::Validator->requiresTwoFactor());
        $this->assertFalse(UserRole::Contributor->requiresTwoFactor());
        $this->assertFalse(UserRole::Visitor->requiresTwoFactor());
    }

    #[DataProvider('reviewerRoles')]
    public function test_obligation_off_a_reviewer_without_two_factor_reviews_as_before(string $role): void
    {
        $reviewer = $this->member($role);

        $this->actingAs($reviewer)->get('/validate')->assertOk();
        $this->assertTrue($reviewer->isReviewer());
        $this->assertSame($role === 'admin', $reviewer->isAdmin());
    }

    #[DataProvider('reviewerRoles')]
    public function test_obligation_on_a_reviewer_without_two_factor_is_sent_to_its_activation(string $role): void
    {
        $this->requireTwoFactorForReviewers();
        $reviewer = $this->member($role);

        $this->actingAs($reviewer)->get('/validate/reports?tab=open')
            ->assertRedirect(route('two-factor.show'))
            ->assertSessionHas('error', __('two_factor.required.redirected'));
        $this->assertSame('/validate/reports?tab=open', session(TwoFactorSession::RETURN_TO));
        $this->assertFalse($reviewer->isReviewer());
        $this->assertFalse($reviewer->isAdmin());

        // Requête qui attend du JSON (tuiles, fiche d'un objet du graphe) : refus 403, pas de renvoi.
        $this->getJson('/validate')->assertForbidden();

        $this->get('/profile/two-factor')->assertInertia(fn (Assert $page) => $page->where('two_factor.required', true));
    }

    #[DataProvider('reviewerRoles')]
    public function test_obligation_on_a_reviewer_with_two_factor_reviews(string $role): void
    {
        $this->requireTwoFactorForReviewers();
        $reviewer = $this->memberWithTwoFactor($role);

        $this->actingAs($reviewer)->get('/validate')->assertOk();
        $this->assertTrue($reviewer->isReviewer());
    }

    public function test_obligation_on_administration_policies_need_two_factor(): void
    {
        $this->requireTwoFactorForReviewers();
        $admin = $this->member('admin');
        $target = $this->member('contributor');

        $this->assertFalse(Gate::forUser($admin)->allows('viewAny', User::class));
        $this->assertFalse(Gate::forUser($admin)->allows('suspend', $target));
        $this->assertTrue($admin->isLastAdmin(), 'le rôle seul compte pour le dernier administrateur');

        $protected = $this->memberWithTwoFactor('admin');
        $this->assertTrue(Gate::forUser($protected)->allows('viewAny', User::class));
    }

    public function test_obligation_on_activation_brings_the_reviewer_back_to_the_page_asked_for(): void
    {
        $this->requireTwoFactorForReviewers();
        $reviewer = $this->member('validator');
        $this->actingAs($reviewer)->get('/validate')->assertRedirect(route('two-factor.show'));

        $this->post('/profile/two-factor', ['password' => 'password']);
        $this->post('/profile/two-factor/confirm', ['code' => $this->totp($reviewer)]);

        $this->get('/profile/two-factor')->assertInertia(fn (Assert $page) => $page
            ->where('two_factor.enabled', true)
            ->where('two_factor.return_to', '/validate'));
        $this->get('/validate')->assertOk();
    }

    public function test_the_obligation_does_not_reach_simple_members(): void
    {
        $this->requireTwoFactorForReviewers();

        $this->actingAs($this->member('contributor'))->get('/validate')->assertForbidden();
    }

    public function test_api_tokens_need_two_factor_only_when_the_role_requires_it(): void
    {
        $reviewer = $this->member('validator');

        // Coupée : création possible.
        $this->actingAs($reviewer)->post('/profile/api-tokens', ['token_name' => 'Script'])->assertSessionHasNoErrors();
        $this->assertSame(1, $reviewer->tokens()->count());

        // Allumée : refus, avec le lien vers l'activation dans le profil.
        $this->requireTwoFactorForReviewers();
        $this->post('/profile/api-tokens', ['token_name' => 'Second'])
            ->assertSessionHasErrors(['token_name' => __('api_tokens.errors.two_factor_required')]);
        $this->assertSame(1, $reviewer->tokens()->count());
        $this->get('/profile')->assertInertia(fn (Assert $page) => $page
            ->where('api_access.can_create', false)
            ->where('api_access.two_factor_required', true));

        // Allumée, double authentification active : création possible.
        $protected = $this->memberWithTwoFactor('validator');
        $this->actingAs($protected)->post('/profile/api-tokens', ['token_name' => 'Script'])->assertSessionHasNoErrors();
        $this->assertSame(1, $protected->tokens()->count());
    }

    public function test_graphql_review_needs_two_factor_only_when_the_role_requires_it(): void
    {
        $reviewer = $this->member('validator');
        $token = $reviewer->createToken('Script', ['read', 'contribute'])->plainTextToken;

        // Coupée : la relecture passe le contrôle du rôle (la contribution n'existe pas).
        $this->withToken($token)->graphQL(self::VALIDATE, ['id' => '999999'])
            ->assertJsonPath('errors.0.extensions.code', 'not_found');

        $this->requireTwoFactorForReviewers();
        $this->withToken($token)->graphQL(self::VALIDATE, ['id' => '999999'])
            ->assertJsonPath('data.validateContribution', null)
            ->assertJsonPath('errors.0.extensions.code', 'two_factor_required');
    }

    public function test_reviewers_without_two_factor_are_invited_on_their_profile_when_it_is_optional(): void
    {
        $this->actingAs($this->member('validator'))->get('/profile')->assertInertia(fn (Assert $page) => $page
            ->where('two_factor.enabled', false)
            ->where('two_factor.required', false)
            ->where('two_factor.invite', true));

        $this->actingAs($this->member('contributor'))->get('/profile')
            ->assertInertia(fn (Assert $page) => $page->where('two_factor.invite', false));
        $this->actingAs($this->memberWithTwoFactor('admin'))->get('/profile')
            ->assertInertia(fn (Assert $page) => $page->where('two_factor.invite', false)->where('two_factor.enabled', true));

        // Imposée : plus d'invitation, l'obligation est dite.
        $this->requireTwoFactorForReviewers();
        $this->actingAs($this->member('admin'))->get('/profile')
            ->assertInertia(fn (Assert $page) => $page->where('two_factor.invite', false)->where('two_factor.required', true));
    }

    public function test_the_make_admin_command_recommends_two_factor(): void
    {
        $user = $this->member('contributor', ['email' => 'anne@example.org']);

        $this->artisan('vff:make-admin', ['email' => 'anne@example.org'])
            ->expectsConfirmation(sprintf('Le compte n° %d (« %s », rôle actuel : contributor) deviendra administrateur. Confirmer ?', $user->id, $user->name), 'yes')
            ->expectsOutputToContain('Double authentification recommandée')
            ->assertSuccessful();
    }
}
