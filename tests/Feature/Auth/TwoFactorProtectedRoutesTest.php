<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireTwoFactor;
use App\Services\NetworkGraph\GraphDiagnostics;
use App\Services\NetworkGraph\GraphFeatureDetails;
use App\Services\NetworkGraph\GraphTiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActsAsRoles;
use Tests\Support\UsesTwoFactor;
use Tests\TestCase;

/**
 * Chaque route de relecture et d'administration (/validate…) est protégée par RequireTwoFactor : quand
 * le réglage auth.two_factor.required_roles impose la double authentification aux relecteurs, un
 * validateur ou un administrateur qui ne l'a pas activée est renvoyé vers son activation, quelle que
 * soit la route, avant même la liaison des modèles. La liste ci-dessous doit suivre les routes : une
 * route /validate ajoutée sans y figurer fait échouer test_every_validate_route_is_listed_here.
 */
class TwoFactorProtectedRoutesTest extends TestCase
{
    use ActsAsRoles;
    use RefreshDatabase;
    use UsesTwoFactor;

    /** @return array<string, array{0: string, 1: string}> nom de route => [méthode, adresse] */
    public static function protectedRoutes(): array
    {
        $check = GraphDiagnostics::CHECKS[0];
        $kind = GraphFeatureDetails::KINDS[0];
        $layer = GraphTiles::LAYERS[0];

        return [
            'validate.index' => ['GET', '/validate'],
            'validate.approve' => ['POST', '/validate/1/approve'],
            'validate.reject' => ['POST', '/validate/1/reject'],
            'validate.remove' => ['DELETE', '/validate/1'],
            'validate.reports.index' => ['GET', '/validate/reports'],
            'validate.reports.show' => ['GET', '/validate/reports/1'],
            'validate.reports.update' => ['PATCH', '/validate/reports/1'],
            'validate.accounts.index' => ['GET', '/validate/accounts'],
            'validate.accounts.suspend' => ['POST', '/validate/accounts/1/suspension'],
            'validate.accounts.lift' => ['DELETE', '/validate/accounts/1/suspension'],
            'validate.graph.index' => ['GET', '/validate/graph'],
            'validate.graph.diagnostics' => ['GET', '/validate/graph/2030/diagnostics'],
            'validate.graph.check' => ['GET', "/validate/graph/2030/diagnostics/{$check}"],
            'validate.graph.export' => ['GET', "/validate/graph/2030/diagnostics/{$check}.csv"],
            'validate.graph.tiles' => ['GET', "/validate/graph/2030/tiles/{$layer}/5/16/11.mvt"],
            'validate.graph.feature' => ['GET', "/validate/graph/2030/features/{$kind}/1"],
            'validate.audit.segments.index' => ['GET', '/validate/audit/segments'],
            'validate.audit.segments.export' => ['GET', '/validate/audit/segments/export.csv'],
            'validate.audit.stations.index' => ['GET', '/validate/audit/stations'],
            'validate.audit.stations.export' => ['GET', '/validate/audit/stations/export.csv'],
            'validate.audit.stations.show' => ['GET', '/validate/audit/stations/1'],
        ];
    }

    public function test_every_validate_route_is_listed_here_and_carries_the_middleware(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => $route->uri() === 'validate' || str_starts_with($route->uri(), 'validate/'));

        $this->assertEqualsCanonicalizing(array_keys(self::protectedRoutes()), $routes->map(fn (Route $r): ?string => $r->getName())->values()->all());
        foreach ($routes as $route) {
            $this->assertContains(RequireTwoFactor::class, app('router')->gatherRouteMiddleware($route), (string) $route->getName());
        }
    }

    #[DataProvider('protectedRoutes')]
    public function test_a_reviewer_without_two_factor_is_sent_to_its_activation_when_it_is_required(string $method, string $uri): void
    {
        $this->requireTwoFactorForReviewers();

        foreach (['validator', 'admin'] as $role) {
            $this->actingAs($this->member($role))->call($method, $uri)->assertRedirect(route('two-factor.show'));
        }
    }

    #[DataProvider('protectedRoutes')]
    public function test_the_route_is_not_blocked_when_two_factor_is_not_required(string $method, string $uri): void
    {
        $response = $this->actingAs($this->member('admin'))->call($method, $uri);

        $this->assertNotSame(route('two-factor.show'), $response->headers->get('Location'));
    }
}
