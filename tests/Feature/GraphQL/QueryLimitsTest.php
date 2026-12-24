<?php

namespace Tests\Feature\GraphQL;

use App\GraphQL\Complexity\QueryCost;
use GraphQL\Type\Introspection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Nuwave\Lighthouse\Events\BuildExtensionsResponse;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Limites de complexité et de profondeur de POST /graphql (config/lighthouse.php, barème
 * App\GraphQL\Complexity\QueryCost) : les requêtes des tests et de la doc passent avec de la marge,
 * les requêtes abusives sont refusées avant toute requête SQL, avec un message qui dit quoi changer.
 */
class QueryLimitsTest extends TestCase
{
    use MakesGraphQLRequests;
    use RefreshDatabase;

    /** Coût calculé par Lighthouse pour la dernière requête (null : règle désactivée). */
    private ?int $complexity = null;

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(BuildExtensionsResponse::class, function (BuildExtensionsResponse $event): void {
            $this->complexity = $event->queryComplexity;
        });
    }

    public function test_limits_are_set(): void
    {
        $this->assertSame(5000, config('lighthouse.security.max_query_complexity'));
        $this->assertSame(15, config('lighthouse.security.max_query_depth'));
    }

    /**
     * Requêtes légitimes, avec leur coût mesuré : exemples de /docs/api et requêtes les plus coûteuses
     * des tests (la plus chère : 3 401, les lignes vertes d'une page de 100 lignes).
     *
     * @return array<string, array{string, int}>
     */
    public static function legitimateQueries(): array
    {
        return [
            'exemple de /docs/api' => ['{ line(slug: "rfn-405000") { name code events { type event_date } } }', 24],
            'exemple curl de /docs/api' => ['{ line(slug: "rfn-405000") { name code } }', 3],
            'lignes vertes de 100 lignes' => ['{ lines(first: 100) { data { slug greenway_length_m greenways { name ways { osm_way_id } } } } }', 3401],
            '100 événements et 5 images chacun' => ['{ lineEvents(first: 100) { edges { node { id type event_date media(first: 5) { edges { node { title thumb_url } } } } } } }', 2601],
            'annuaire de 100 lignes' => ['{ lineDirectory(first: 100) { data { slug name regions departements } facets { networks { code count } traffics { code count } departments { code count } } } }', 1501],
            'page par défaut (20 lignes)' => ['{ lines { data { slug name } } }', 61],
            'fiche, profil et audit d’une ligne' => ['{ line(slug: "rfn-405000") { sheet { names { name } } profile { stations { name } } audit { segments { worst_grade } } } }', 806],
        ];
    }

    #[DataProvider('legitimateQueries')]
    public function test_legitimate_queries_pass_with_their_measured_cost(string $query, int $cost): void
    {
        $this->graphQL($query)->assertGraphQLErrorFree();

        $this->assertSame($cost, $this->complexity);
        $this->assertLessThan(config('lighthouse.security.max_query_complexity'), $cost);
    }

    public function test_full_introspection_passes(): void
    {
        $this->graphQL(Introspection::getIntrospectionQuery([
            'directiveIsRepeatable' => true,
            'schemaDescription' => true,
            'inputValueDeprecation' => true,
        ]))->assertGraphQLErrorFree();
    }

    /**
     * Requêtes abusives et coût que donne leur refus.
     *
     * Depuis graphql-php 15.43.2 (avis GHSA-49ch-qr58-h58v), le calcul n'appelle plus le barème d'un champ dont les
     * sous-champs dépassent déjà la limite : il remonte le coût de ces sous-champs, qui suffit à refuser la requête. Le
     * nombre du refus est alors une borne basse du coût complet : pour les listes multipliées, 11 113 (le coût de `edges`,
     * séries → lignes → séries → lignes → séries) au lieu de 1 + 100 × 11 113 = 1 111 301 avant la mise à jour du
     * 24/12/2026. Le barème lui-même ne change pas : une requête acceptée garde exactement son coût, et le coût d'une
     * requête qui ne dépasse la limite qu'au dernier niveau reste exact (tests des listes imbriquées ci-dessous).
     *
     * @return array<string, array{string, int}>
     */
    public static function abusiveQueries(): array
    {
        return [
            '100 fiches de ligne' => ['{ lines(first: 100) { data { sheet(geometry: true) { names { name } } } } }', 25301],
            '100 audits et profils (revue de nuit du 21/11)' => ['{ lines(first: 100) { data { audit { segments { evidence } } profile { samples { pk_m altitude_m } } } } }', 57301],
            'listes multipliées (séries, lignes, séries…)' => ['{ materials(first: 100) { edges { node { lines { materials { lines { materials { name } } } } } } } }', 11113],
            'tracés de 100 lignes, toutes ères' => ['{ lines(first: 100) { data { segments { geojson } } } }', 10201],
        ];
    }

    #[DataProvider('abusiveQueries')]
    public function test_abusive_queries_are_refused_before_any_sql_query(string $query, int $cost): void
    {
        DB::enableQueryLog();

        $response = $this->graphQL($query);

        $this->assertSame([], array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql) => preg_match('/from "(lines|materials|line_segments|line_profiles)"/', $sql) === 1,
        ));
        $response->assertJsonPath('data', null);
        $this->assertSame(['code' => 'query_too_complex', 'complexity' => $cost, 'max_complexity' => 5000], $this->extensions($this->limitError($response)));
    }

    /**
     * Barème des listes imbriquées, gardé contre une mise à jour de graphql-php ou de Lighthouse : chaque relation sans
     * pagination compte ses sous-champs pour 10 éléments (QueryCost::LIST_SIZE), une page de séries les multiplie par
     * `first`, et le coût est exact jusqu'à la limite comprise. Lignes d'une série : 1 + 10 × 1 = 11 ; séries de ces
     * lignes : 1 + 10 × 11 = 111 ; lignes de ces séries : 1 111 ; `node` et `edges` ajoutent 1 chacun.
     *
     * @return array<string, array{string, int}>
     */
    public static function nestedListQueries(): array
    {
        return [
            'lignes de 3 séries' => ['{ materials(first: 3) { edges { node { lines { name } } } } }', 1 + 3 * (11 + 2)],
            'séries des lignes de 3 séries' => ['{ materials(first: 3) { edges { node { lines { materials { name } } } } } }', 1 + 3 * (111 + 2)],
            'lignes des séries des lignes de 3 séries' => ['{ materials(first: 3) { edges { node { lines { materials { lines { name } } } } } } }', 1 + 3 * (1111 + 2)],
            'même requête pour 4 séries, au plus près de la limite' => ['{ materials(first: 4) { edges { node { lines { materials { lines { name } } } } } } }', 1 + 4 * (1111 + 2)],
        ];
    }

    #[DataProvider('nestedListQueries')]
    public function test_nested_lists_multiply_their_children_up_to_the_limit(string $query, int $cost): void
    {
        $this->graphQL($query)->assertGraphQLErrorFree();

        $this->assertSame($cost, $this->complexity);
        $this->assertLessThanOrEqual(config('lighthouse.security.max_query_complexity'), $cost);
    }

    /**
     * Juste au-dessus de la limite, le dernier niveau est encore compté en entier : 5 séries valent 1 + 5 × 1 113 = 5 566
     * points. Avec un niveau de séries de plus, les sous-champs de `materials` dépassent la limite à eux seuls (11 113) :
     * la requête est refusée avec ce coût dès `first: 1`, sans qu'aucune requête SQL ne parte.
     */
    public function test_nested_lists_just_over_the_limit_and_one_level_deeper_are_refused(): void
    {
        $over = $this->graphQL('{ materials(first: 5) { edges { node { lines { materials { lines { name } } } } } } }');
        $this->assertSame(['code' => 'query_too_complex', 'complexity' => 1 + 5 * (1111 + 2), 'max_complexity' => 5000], $this->extensions($this->limitError($over)));

        DB::enableQueryLog();
        $deeper = $this->graphQL('{ materials(first: 1) { edges { node { lines { materials { lines { materials { name } } } } } } } }');
        $this->assertSame(['code' => 'query_too_complex', 'complexity' => 11111 + 2, 'max_complexity' => 5000], $this->extensions($this->limitError($deeper)));
        $this->assertSame([], array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql) => preg_match('/from "(lines|materials)"/', $sql) === 1,
        ));
    }

    /**
     * Requêtes persistées (`lighthouse.persisted_queries`, empreinte SHA-256 dans `extensions.persistedQuery`) : rejouée
     * par son empreinte seule, une requête passe par les mêmes limites ; une empreinte qui n'est pas un SHA-256 en
     * hexadécimal est refusée comme une empreinte inconnue.
     */
    public function test_persisted_queries_are_held_to_the_same_limits(): void
    {
        $persisted = fn (string $hash): array => ['extensions' => ['persistedQuery' => ['version' => 1, 'sha256Hash' => $hash]]];
        $abusive = '{ lines(first: 100) { data { sheet { names { name } } } } }';
        $legitimate = '{ lines(first: 2) { data { slug name } } }';

        $this->postGraphQL($persisted(hash('sha256', $abusive)))->assertJsonPath('errors.0.extensions.code', 'PERSISTED_QUERY_NOT_FOUND');

        $this->graphQL($legitimate)->assertGraphQLErrorFree();
        $this->postGraphQL($persisted(hash('sha256', $legitimate)))->assertGraphQLErrorFree();
        $this->assertSame(1 + 2 * 3, $this->complexity);

        $this->limitError($this->graphQL($abusive));
        $replayed = $this->postGraphQL($persisted(hash('sha256', $abusive)));
        $replayed->assertJsonPath('data', null);
        $this->assertSame(['code' => 'query_too_complex', 'complexity' => 25301, 'max_complexity' => 5000], $this->extensions($this->limitError($replayed)));

        $this->postGraphQL($persisted('../'.hash('sha256', $legitimate)))->assertJsonPath('errors.0.extensions.code', 'PERSISTED_QUERY_NOT_FOUND');
    }

    public function test_the_refusal_says_what_to_change_in_english_by_default(): void
    {
        $error = $this->limitError($this->graphQL('{ lines(first: 100) { data { sheet { names { name } } } } }'));

        $this->assertSame(
            'Query too expensive: 25301 points, the limit is 5000. Ask for fewer items per page (first), drop nested lists or heavy fields (sheet, profile, audit, route), or split the query into several.',
            $error['message'],
        );
    }

    public function test_the_refusal_follows_accept_language(): void
    {
        $query = ['query' => '{ lines(first: 100) { data { sheet { names { name } } } } }'];

        $fr = $this->limitError($this->postJson('/graphql', $query, ['Accept-Language' => 'fr-FR,fr;q=0.9']));
        $this->assertStringStartsWith('Requête trop coûteuse : 25301 points pour 5000 au plus.', $fr['message']);

        $de = $this->limitError($this->postJson('/graphql', $query, ['Accept-Language' => 'de']));
        $this->assertStringStartsWith('Abfrage zu aufwendig: 25301 Punkte, erlaubt sind höchstens 5000.', $de['message']);
    }

    public function test_too_deep_queries_get_their_own_code_and_message(): void
    {
        // Chaîne sans liste (média → ligne → média…) : profondeur 16 pour un coût modeste.
        $query = '{ mediaItem(id: 1) { '.str_repeat('event { media(first: 1) { edges { node { ', 4).'id'.str_repeat(' } } } }', 4).' } }';

        $errors = $this->graphQL($query)->json('errors');

        $this->assertCount(1, $errors);
        $this->assertSame(['code' => 'query_too_deep', 'depth' => 16, 'max_depth' => 15], $this->extensions($errors[0]));
        $this->assertSame('Query nested too deeply: 16 levels below the root, the limit is 15. Split it into several queries.', $errors[0]['message']);
    }

    /** Le coût des pages d'audit suit `limit` (50 par défaut), sans dépasser le plafond à 200. */
    public function test_audit_page_cost_follows_limit(): void
    {
        $this->graphQL('{ line(slug: "rfn-405000") { audit { segments(limit: 10) { worst_grade } } } }')->assertGraphQLErrorFree();
        $ten = $this->complexity;
        $this->graphQL('{ line(slug: "rfn-405000") { audit { segments(limit: 200) { worst_grade } } } }')->assertGraphQLErrorFree();
        $this->assertSame($ten + 190, $this->complexity);

        $this->graphQL('{ segmentAudits { items { segment_id } } }')->assertGraphQLErrorFree();
        $this->assertSame(1 + 2 * 50, $this->complexity);
        $this->graphQL('{ segmentAudits(limit: 7) { total items { segment_id } } }')->assertGraphQLErrorFree();
        $this->assertSame(1 + 3 * 7, $this->complexity);
        $this->graphQL('{ stationAudits(limit: 200) { items { slug name placement_grade checks } } }')->assertGraphQLErrorFree();
        $this->assertSame(1 + 5 * 200, $this->complexity);

        // Tous les champs d'une page de 200 tronçons restent sous le plafond de 5 000.
        $this->graphQL('{ segmentAudits(limit: 200) { era_year total limit offset items { line_slug line_code line_name segment_id status traffic_type trace_source length_m grades { classification placement accuracy trace } worst_grade score reasons audited_at } } }')->assertGraphQLErrorFree();
        $this->assertLessThan(config('lighthouse.security.max_query_complexity'), $this->complexity);
        $this->assertSame(1 + 22 * 200, $this->complexity);
    }

    public function test_other_validation_errors_are_left_untouched(): void
    {
        $this->graphQL('{ lines { data { unknown_field } } }')
            ->assertGraphQLErrorMessage('Cannot query field "unknown_field" on type "Line".');

        // Le coût n'est calculé que pour un document valide : une requête trop coûteuse qui a une autre erreur de
        // validation ne reçoit que celle-ci, et elle n'est pas exécutée non plus.
        $errors = (array) $this->graphQL('{ lines(first: 100) { data { unknown_field sheet { names { name } } } } }')->json('errors');
        $this->assertSame(['Cannot query field "unknown_field" on type "Line".'], array_column($errors, 'message'));
    }

    public function test_cost_model(): void
    {
        $cost = new QueryCost;

        $this->assertSame(1 + 3 * QueryCost::LIST_SIZE, $cost->list(3, []));
        $this->assertSame(1 + 3 * 7, $cost->paginated(3, ['first' => 7]));
        $this->assertSame(1 + 3 * QueryCost::LIST_SIZE, $cost->paginated(3, []));
        $this->assertSame(QueryCost::COMPUTED + 3, $cost->computed(3, []));
        $this->assertSame(QueryCost::HEAVY + 3, $cost->heavy(3, []));
        // Pages d'audit : le coût suit `limit` (50 par défaut), borné à 200 comme la validation.
        $this->assertSame(1 + 3 * 50, $cost->limited(3, []));
        $this->assertSame(1 + 3 * 7, $cost->limited(3, ['limit' => 7]));
        $this->assertSame(1 + 3 * 200, $cost->limited(3, ['limit' => 200]));
        $this->assertSame(1 + 3 * 200, $cost->limited(3, ['limit' => 100000]));
    }

    /**
     * Toute relation sans pagination ou paginée par Lighthouse sans barème déclare son coût : sans cela,
     * une nouvelle relation compterait pour un seul élément et rouvrirait les listes multipliées.
     */
    public function test_every_relation_list_of_the_schema_declares_its_cost(): void
    {
        $lines = file(base_path('graphql/schema.graphql'), FILE_IGNORE_NEW_LINES) ?: [];
        $missing = array_filter(
            $lines,
            fn (string $line) => preg_match('/\s@(hasMany|belongsToMany|morphMany|hasManyThrough|morphToMany|all)\b/', $line) === 1
                && ! str_contains($line, '@complexity('),
        );

        $this->assertSame([], array_values($missing));
    }

    /**
     * Extensions d'une erreur, sans `file` et `line` que le mode debug des tests ajoute.
     *
     * @param  array{extensions: array<string, mixed>}  $error
     * @return array<string, mixed>
     */
    private function extensions(array $error): array
    {
        return array_diff_key($error['extensions'], ['file' => true, 'line' => true]);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array{message: string, extensions: array<string, mixed>}
     */
    private function limitError(TestResponse $response): array
    {
        /** @var list<array{message: string, extensions: array<string, mixed>}> $all */
        $all = (array) $response->json('errors');
        $errors = array_values(array_filter($all, fn (array $error) => ($error['extensions']['code'] ?? null) === 'query_too_complex'));
        $this->assertCount(1, $errors, (string) $response->getContent());

        return $errors[0];
    }
}
