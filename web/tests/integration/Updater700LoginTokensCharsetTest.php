<?php

declare(strict_types=1);

namespace Sbpp\Tests\Integration;

use Sbpp\Tests\ApiTestCase;
use Sbpp\Tests\Fixture;

/**
 * Runtime regression for `web/updater/data/700.php`.
 *
 * 700.php created `:prefix_login_tokens` with `DEFAULT CHARSET=:charset` and bound
 * :charset via Database::bind(). But Database::query() substitutes only :prefix, and
 * the prod PDO uses native prepares (PDO::ATTR_EMULATE_PREPARES=false), so the
 * parameter marker reached the server inside a DDL `DEFAULT CHARSET=` position —
 * which MySQL/MariaDB reject — throwing a fatal PDOException. With no try/catch around
 * the migration loop the whole updater stalled at version 700, so a config.version=356
 * install (legacy SB 1.5.x) could never reach the latest schema. The fix inlines the
 * charset as a validated literal.
 *
 * The migration runs inside the Updater instance scope (`$this->dbs` in scope); this
 * test reproduces that shape with an anonymous wrapper, mirroring
 * {@see Updater801LockoutColumnsTest}. ApiTestCase brings up a native-prepares PDO,
 * so before the fix this test fataled exactly as production did.
 */
final class Updater700LoginTokensCharsetTest extends ApiTestCase
{
    private function tableExists(string $table): bool
    {
        $pdo = Fixture::rawPdo();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $stmt->execute([DB_NAME, $table]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private function runMigration(): bool
    {
        $ctx = new class($GLOBALS['PDO']) {
            public function __construct(public \Database $dbs) {}

            public function run(string $path): mixed
            {
                return require $path;
            }
        };

        return (bool) $ctx->run(ROOT . 'updater/data/700.php');
    }

    public function testMigrationCreatesLoginTokensTableUnderNativePrepares(): void
    {
        $table = DB_PREFIX . '_login_tokens';

        // Start from a clean slate so we exercise CREATE, not the IF NOT EXISTS no-op.
        Fixture::rawPdo()->exec("DROP TABLE IF EXISTS `{$table}`");
        $this->assertFalse($this->tableExists($table), 'Pre-condition: login_tokens dropped.');

        // Before the fix this threw a PDOException (placeholder in a DDL CHARSET
        // position under native prepares) and never returned.
        $this->assertTrue($this->runMigration(), '700.php must complete without a PDO fatal.');

        $this->assertTrue(
            $this->tableExists($table),
            '700.php must create the login_tokens table (the :charset DDL-bind regression).',
        );
    }

    public function testMigrationIsIdempotentOnSecondRun(): void
    {
        // CREATE TABLE IF NOT EXISTS — a re-run on an already-migrated DB must not fatal.
        $this->assertTrue($this->runMigration(), 'First run should succeed.');
        $this->assertTrue($this->runMigration(), 'Second run must be a no-op, not a fatal.');
    }
}
