<?php

declare(strict_types=1);

namespace Sbpp\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Guards against the `web/updater/data/700.php` class of bug: a bound parameter
 * placeholder left in a DDL `DEFAULT CHARSET=` position.
 *
 * `Database::query()` substitutes ONLY `:prefix` (Database::setPrefix); every
 * other `:token` is a real PDO placeholder. A placeholder is illegal in a table
 * option position like `DEFAULT CHARSET=`, and the prod PDO runs native prepares
 * (PDO::ATTR_EMULATE_PREPARES=false), so such a statement throws a fatal
 * PDOException mid-upgrade. The migration loop (Updater::update) has no try/catch,
 * so the whole updater stalls at that version and config.version is never advanced.
 *
 * 700.php shipped exactly this shape (`... DEFAULT CHARSET=:charset` + bind(':charset',
 * DB_CHARSET)). Legacy SB 1.5.x installs (config.version=356) hit it on the first
 * upgrade to v2 because 700 is inside their applied range. The portable shape is to
 * inline a *validated* charset literal (see the fixed 700.php for the reference).
 *
 * Like {@see UpdaterMigrationPortableSqlTest} this is a pure static source-scan (no
 * DB / Smarty bring-up): a runtime test only fails on the engine it runs against,
 * but a placeholder in a CHARSET position is wrong on every engine. Comments are
 * stripped via php_strip_whitespace() so a migration's own docblock mentioning the
 * forbidden shape doesn't false-fire.
 */
final class UpdaterMigrationCharsetPlaceholderTest extends TestCase
{
    /** A `:token` placeholder immediately after `CHARSET=` (optional whitespace). */
    private const CHARSET_PLACEHOLDER_REGEX = '/CHARSET\s*=\s*:/i';

    public function testNoMigrationBindsAPlaceholderIntoADdlCharsetPosition(): void
    {
        $dataDir = ROOT . 'updater/data';
        $this->assertDirectoryExists($dataDir, 'updater/data/ must live under web/ for the scan to find it');

        $store = $this->loadStore();

        $scanned = [];
        $hits = [];
        foreach ($store as $version => $file) {
            $file = (string) $file;
            $path = $dataDir . '/' . $file;
            $this->assertFileExists(
                $path,
                "store.json registers migration {$version} => {$file}, but the file is missing.",
            );

            $scanned[] = $file;
            $stripped = php_strip_whitespace($path);
            if (preg_match(self::CHARSET_PLACEHOLDER_REGEX, $stripped) === 1) {
                $hits[] = "{$file} (version {$version})";
            }
        }

        // Non-vacuous: 700.php (the original offender) must be in the scanned set,
        // so a store.json typo can't make the test pass by scanning nothing.
        $this->assertContains(
            '700.php',
            $scanned,
            'Expected 700.php in the migration scan — store.json changed unexpectedly.',
        );

        $this->assertSame(
            0,
            count($hits),
            "Migration(s) place a bound placeholder in a DDL `DEFAULT CHARSET=` position. Database::query() only "
                . "substitutes :prefix, and native prepares (EMULATE_PREPARES=false) reject a parameter marker there "
                . "— a fatal PDOException that stalls the updater mid-upgrade. Inline a validated charset literal "
                . "instead (see web/updater/data/700.php for the reference shape).\n\n"
                . "Offending migration(s):\n - "
                . implode("\n - ", $hits),
        );
    }

    /**
     * Decode the migration registry. JSON object keys arrive as PHP array keys;
     * values are filenames.
     *
     * @return array<array-key, mixed>
     */
    private function loadStore(): array
    {
        $storePath = ROOT . 'updater/store.json';
        $this->assertFileExists($storePath);

        $decoded = json_decode((string) file_get_contents($storePath), true);
        $this->assertIsArray($decoded, 'updater/store.json must decode to an array of version => filename.');

        return $decoded;
    }
}
