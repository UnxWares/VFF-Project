<?php

namespace Tests\Unit\Static;

use PHPUnit\Framework\TestCase;

/**
 * Préchauffage après un démarrage du serveur ou un déploiement (deploy/podman/bin/prechauffer.sh) : les premières pages
 * prenaient 4 à 5 s le 24/12/2026. Le script ne fait que lire (pages demandées à nginx une à une, tuiles manquantes du
 * cache), détaché pour ne retarder ni le démarrage ni le déploiement.
 */
class PrechauffageTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/'.$path);
    }

    public function test_the_script_is_executable_and_only_reads(): void
    {
        $path = dirname(__DIR__, 3).'/deploy/podman/bin/prechauffer.sh';
        $this->assertFileExists($path);
        $this->assertTrue(is_executable($path), 'exécutable');
        $script = self::read('deploy/podman/bin/prechauffer.sh');

        // Aucune suppression, aucun conteneur arrêté ou recréé, aucune requête qui écrit.
        $this->assertDoesNotMatchRegularExpression('/\brm\b|podman\s+(rm|stop|restart|kill|compose)|-X\s*(POST|PUT|PATCH|DELETE)|--data|\bINSERT\b|\bUPDATE\b|\bDELETE\b/i', $script);
        // Une page à la fois (aucune requête en arrière-plan dans la boucle), tuiles des petits zooms seulement.
        $this->assertDoesNotMatchRegularExpression('/curl[^\n]*&\s*$/m', $script);
        $this->assertMatchesRegularExpression('/vff:warm-tiles --era="\$annee" --max-zoom=6\b/', $script);
    }

    public function test_deploy_and_boot_launch_it_detached(): void
    {
        $this->assertStringContainsString('setsid -f "$PODMAN_DIR/bin/prechauffer.sh"', self::read('deploy/podman/bin/deployer.sh'));
        $this->assertStringContainsString('setsid -f "$(dirname "$0")/prechauffer.sh"', self::read('deploy/podman/bin/demarrer-pile.sh'));
    }
}
