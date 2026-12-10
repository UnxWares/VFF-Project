<?php

namespace Tests\Unit\Static;

use PHPUnit\Framework\TestCase;

/**
 * Le nginx.conf de Debian pose déjà « gzip on; » et « server_tokens off; » dans le contexte http, et nginx refuse la
 * même directive deux fois dans un contexte (« "gzip" directive is duplicate », constaté à la répétition générale du
 * déploiement). Le site de VFF, inclus dans http par conf.d/, les pose donc dans ses blocs server.
 */
class NginxDebianDefaultsTest extends TestCase
{
    public function test_site_does_not_repeat_the_debian_http_level_directives(): void
    {
        $conf = (string) file_get_contents(dirname(__DIR__, 3).'/deploy/nginx/vff-project.org.conf');
        $http = explode("\nserver {", $conf)[0];
        $this->assertDoesNotMatchRegularExpression('/^\s*gzip\s+on;/m', $http);
        $this->assertDoesNotMatchRegularExpression('/^\s*server_tokens\s/m', $http);
    }

    public function test_every_server_block_hides_the_version_and_the_site_compresses(): void
    {
        $conf = (string) file_get_contents(dirname(__DIR__, 3).'/deploy/nginx/vff-project.org.conf');
        $this->assertSame(3, preg_match_all('/^\s*server_tokens off;/m', $conf));
        $this->assertSame(1, preg_match_all('/^\s*gzip on;/m', $conf));
    }
}
