<?php

namespace Tests\Unit\Static;

use PHPUnit\Framework\TestCase;

/**
 * Dump de mise en production (deploy/bin/preparer-dump-production.sh) : il vide toutes les tables qui portent des
 * données personnelles ou des secrets du poste, ne supprime jamais de base et ne modifie pas la base source.
 */
class ProductionDumpScriptTest extends TestCase
{
    private static function script(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/deploy/bin/preparer-dump-production.sh');
    }

    public function test_every_table_tied_to_accounts_is_emptied(): void
    {
        preg_match('/^VIDEES=\((.*?)\)$/ms', self::script(), $m);
        $emptied = preg_split('/\s+/', trim($m[1]));

        // Tables créées par les migrations avec une colonne de compte, de courriel ou de jeton.
        $found = [];
        foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') ?: [] as $file) {
            $code = (string) file_get_contents($file);
            preg_match_all("/Schema::create\('([a-z_]+)',.*?\n        \}\);/s", $code, $blocks, PREG_SET_ORDER);
            foreach ($blocks as $b) {
                if (preg_match('/foreignId\(\'(user_id|reviewed_by|handled_by|actor_id|suspended_by)\'|constrained\(\'users\'\)|->string\(\'(email|contact_email|token|secret)\'|morphs\(\'(tokenable|notifiable)\'/', $b[0]) === 1) {
                    $found[] = $b[1];
                }
            }
        }
        $this->assertNotEmpty($found);
        foreach (array_unique($found) as $table) {
            $this->assertContains($table, $emptied, "la table $table porte des données de compte : à vider");
        }
        foreach (['users', 'personal_access_tokens', 'webhook_subscriptions', 'notifications', 'contributions', 'error_reports', 'sessions'] as $table) {
            $this->assertContains($table, $emptied, $table);
        }
    }

    public function test_script_never_deletes_and_never_writes_to_the_source(): void
    {
        $code = preg_replace('/^\s*#.*$/m', '', self::script()) ?? '';
        $this->assertDoesNotMatchRegularExpression('/\b(rm|rmdir)\s|drop\s+database|dropdb\s+"?\$|--clean|\bdelete\s+from\b/i', $code);
        $this->assertStringContainsString('[ "$TEMP_DB" != "$SOURCE_DB" ]', $code);
        $this->assertStringContainsString('[ "$TEMP_DB" != vff ]', $code);
        // Les seules requêtes sur la base source sont des lectures.
        $this->assertDoesNotMatchRegularExpression('/psql_\s+-d\s+"?\$SOURCE_DB"?\s+-c\s+"(?!select)/', $code);
        $this->assertStringContainsString('--compress=zstd:6', $code);
    }

    public function test_deployment_doc_uses_the_script(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 3).'/docs/MISE-EN-PRODUCTION.md');
        $this->assertStringContainsString('deploy/bin/preparer-dump-production.sh', $doc);
    }
}
