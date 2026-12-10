<?php

namespace Tests\Unit\Static;

use PHPUnit\Framework\TestCase;

/**
 * Configuration nginx de référence : cache disque des tuiles versionnées de la carte (deploy/nginx/, section « Cache
 * des tuiles de la carte » de docs/DEPLOIEMENT-NGINX.md). Seules les adresses qui portent la version des données
 * sont gardées, une entrée par compression, sans les compteurs de débit d'un visiteur ; les autres réponses de PHP
 * ne sont jamais gardées.
 */
class NginxTileCacheTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/'.$path);
    }

    public function test_versioned_map_addresses_go_through_the_tile_cache(): void
    {
        $conf = self::read('deploy/nginx/vff-project.org.conf');
        $this->assertMatchesRegularExpression('/^fastcgi_cache_path \S+ levels=1:2 keys_zone=vff_tuiles:\S+ max_size=\S+ inactive=\S+/m', $conf);

        preg_match_all('/location ~ "([^"]+)" \{\s*include \/etc\/nginx\/snippets\/vff-php-tuiles\.conf;\s*\}/', $conf, $m);
        $this->assertCount(2, $m[1]);
        $routes = array_map(fn (string $re): string => '#'.$re.'#', $m[1]);
        $matches = fn (string $path): bool => array_filter($routes, fn (string $re): bool => preg_match($re, $path) === 1) !== [];
        foreach ([
            '/api/v1/eras/2030/tiles/8/129/88.mvt',
            '/api/v1/eras/1930/compare/2030/tiles/8/129/88.mvt',
            '/api/v1/eras/stacked/tiles/5/16/11.mvt',
            '/api/v1/eras/1930/stations.geojson',
        ] as $path) {
            $this->assertTrue($matches($path), $path);
        }
        foreach (['/api/v1/eras/2030/lines.geojson', '/api/v1/eras/2030/in-view', '/api/v1/eras/2030/signalling/tiles/8/1/1.mvt', '/maps'] as $path) {
            $this->assertFalse($matches($path), $path);
        }
    }

    public function test_only_versioned_addresses_are_kept_one_entry_per_compression(): void
    {
        $conf = self::read('deploy/nginx/vff-project.org.conf');
        $snippet = self::read('deploy/nginx/snippets/vff-php-tuiles.conf');

        $this->assertMatchesRegularExpression('/map \$arg_v \$vff_tuile_sans_version \{\s*""\s+1;\s*default\s+0;\s*\}/', $conf);
        $this->assertMatchesRegularExpression('/map \$http_accept_encoding \$vff_tuile_gzip \{\s*~\*gzip\s+gz;\s*default\s+brut;\s*\}/', $conf);
        $this->assertStringContainsString('fastcgi_cache vff_tuiles;', $snippet);
        $this->assertStringContainsString('fastcgi_cache_key "$request_method|$host|$request_uri|$vff_tuile_gzip";', $snippet);
        $this->assertStringContainsString('fastcgi_cache_bypass $vff_tuile_sans_version;', $snippet);
        $this->assertStringContainsString('fastcgi_no_cache $vff_tuile_sans_version;', $snippet);
        $this->assertStringContainsString('fastcgi_cache_lock on;', $snippet);
        // PHP ne répond jamais 304 à nginx (un 304 gardé n'aurait pas de corps) ; nginx répond 304 lui-même.
        $this->assertStringContainsString('fastcgi_param HTTP_IF_NONE_MATCH "";', $snippet);
        $this->assertStringContainsString('fastcgi_param HTTP_IF_MODIFIED_SINCE "";', $snippet);
        // Les compteurs de débit seraient ceux d'un autre visiteur.
        $this->assertStringContainsString('fastcgi_hide_header X-RateLimit-Remaining;', $snippet);
        // Ce cache ne ferme pas la passe vers PHP-FPM du reste du site.
        $this->assertStringContainsString('fastcgi_pass  vff_php;', $snippet);
        $this->assertStringContainsString('fastcgi_cache off;', self::read('deploy/nginx/snippets/vff-php.conf'));
    }

    public function test_the_production_script_installs_the_snippet_and_the_cache_folder(): void
    {
        $script = self::read('deploy/bin/mise-en-production.sh');

        $this->assertMatchesRegularExpression('/for f in [^;]*\bvff-php-tuiles\.conf\b/', $script);
        $this->assertMatchesRegularExpression('/for d in [^;]*\/var\/cache\/nginx\b/', $script);
    }
}
