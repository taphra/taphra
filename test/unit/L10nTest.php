<?php

use PHPUnit\Framework\TestCase;
use Taphra\L10n;

/**
 * Unit tests for the L10n localisation engine.
 *
 * Each test gets a private temp directory for YAML source files and PHP-array
 * cache files. Static state is reset between tests via Reflection so tests are
 * fully independent regardless of execution order.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('l10n')]
class L10nTest extends TestCase
{
    private string $translationsDir;
    private string $cacheDir;

    protected function setUp(): void
    {
        $id = uniqid('tphr_l10n_', true);
        $this->translationsDir = sys_get_temp_dir() . '/' . $id . '_tr';
        $this->cacheDir        = sys_get_temp_dir() . '/' . $id . '_cache';
        mkdir($this->translationsDir, 0755, true);
        mkdir($this->cacheDir, 0755, true);

        $this->resetL10n();

        L10n::setTranslationsPath($this->translationsDir);
        L10n::setCachePath($this->cacheDir);
        L10n::setLocale('en');
        L10n::setFallbackLocale('en');
    }

    protected function tearDown(): void
    {
        $this->rimraf($this->translationsDir);
        $this->rimraf($this->cacheDir);
        $this->resetL10n();
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function resetL10n(): void
    {
        // Remove any pending PackageWiring registrations for L10n.
        // The framework bootstrap registers setTranslationsPath / setCachePath etc.
        // via PackageWiring; if those are still pending when init() calls applyTo(),
        // they would override our temp paths and break the tests.
        $pwCls   = new ReflectionClass(\Taphra\PackageWiring::class);
        $pending = $pwCls->getProperty('pending');
        $pending->setAccessible(true);
        $all = $pending->getValue(null);
        unset($all[L10n::class]);
        $pending->setValue(null, $all);

        $cls = new ReflectionClass(L10n::class);
        foreach (['initialized', 'catalogs', 'configResolver', 'logger',
                  'translationsPath', 'cachePath', 'sourceLocale', 'intl', 'localeExplicit'] as $prop) {
            $p = $cls->getProperty($prop);
            $p->setAccessible(true);
            $p->setValue(null, match($prop) {
                'initialized'     => false,
                'catalogs'        => [],
                'configResolver'  => null,
                'logger'          => null,
                'translationsPath'=> null,
                'cachePath'       => null,
                'sourceLocale'    => null,
                'intl'            => null,
                'localeExplicit'  => false,
            });
        }

        // Reset locale to safe defaults
        L10n::setLocale('en');
        L10n::setFallbackLocale('en');
    }

    private function writeYaml(string $locale, string $yaml): void
    {
        file_put_contents($this->translationsDir . '/' . $locale . '.yml', $yaml);
    }

    private function rimraf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    // ── tr() — basic ─────────────────────────────────────────────────────────

    public function testTrReturnsTranslatedString(): void
    {
        $this->writeYaml('en', "greeting: Hello\n");
        $this->assertSame('Hello', L10n::tr('greeting'));
    }

    public function testTrReturnsMissingKeyAsIs(): void
    {
        $this->writeYaml('en', "greeting: Hello\n");
        $this->assertSame('totally.missing', L10n::tr('totally.missing'));
    }

    public function testTrInterpolatesNamedPlaceholders(): void
    {
        $this->writeYaml('en', "welcome: \"Welcome, {name}!\"\n");
        $this->assertSame('Welcome, Alice!', L10n::tr('welcome', ['name' => 'Alice']));
    }

    public function testTrInterpolatesMultiplePlaceholders(): void
    {
        $this->writeYaml('en', "msg: \"{from} sent {count} files\"\n");
        $this->assertSame('Bob sent 3 files', L10n::tr('msg', ['from' => 'Bob', 'count' => 3]));
    }

    // ── tr() — nested dot-notation ────────────────────────────────────────────

    public function testTrResolvesNestedKeys(): void
    {
        $this->writeYaml('en', "auth:\n  login: Sign in\n  errors:\n    invalid: Bad credentials\n");
        $this->assertSame('Sign in', L10n::tr('auth.login'));
        $this->assertSame('Bad credentials', L10n::tr('auth.errors.invalid'));
    }

    // ── has() ────────────────────────────────────────────────────────────────

    public function testHasReturnsTrueForExistingKey(): void
    {
        $this->writeYaml('en', "greeting: Hello\n");
        $this->assertTrue(L10n::has('greeting'));
    }

    public function testHasReturnsFalseForMissingKey(): void
    {
        $this->writeYaml('en', "greeting: Hello\n");
        $this->assertFalse(L10n::has('no.such.key'));
    }

    public function testHasChecksExplicitLocale(): void
    {
        $this->writeYaml('fr', "greeting: Bonjour\n");
        $this->assertTrue(L10n::has('greeting', 'fr'));
        $this->assertFalse(L10n::has('greeting', 'de'));
    }

    // ── locale() / fallbackLocale() ───────────────────────────────────────────

    public function testSetLocaleNormalisesDashToUnderscore(): void
    {
        L10n::setLocale('fr-CA');
        $this->assertSame('fr_CA', L10n::locale());
    }

    public function testSetFallbackLocale(): void
    {
        L10n::setFallbackLocale('fr');
        $this->assertSame('fr', L10n::fallbackLocale());
    }

    // ── fallback chain ────────────────────────────────────────────────────────

    public function testFallsBackFromRegionToLanguage(): void
    {
        $this->writeYaml('fr', "greeting: Bonjour\n");
        L10n::setLocale('fr_CA');
        L10n::setFallbackLocale('en');
        $this->assertSame('Bonjour', L10n::tr('greeting'));
    }

    public function testFallsBackToFallbackLocale(): void
    {
        $this->writeYaml('en', "greeting: Hello\n");
        L10n::setLocale('de');
        L10n::setFallbackLocale('en');
        $this->assertSame('Hello', L10n::tr('greeting'));
    }

    public function testRegionOverridesLanguageCatalog(): void
    {
        $this->writeYaml('fr', "colour: couleur\n");
        $this->writeYaml('fr_CA', "colour: couleur (CA)\n");
        L10n::setLocale('fr_CA');
        $this->assertSame('couleur (CA)', L10n::tr('colour'));
    }

    // ── plural rules ──────────────────────────────────────────────────────────

    public function testEnglishPluralOne(): void
    {
        $this->writeYaml('en', "items: \"{count, plural, one{# item} other{# items}}\"\n");
        $this->assertSame('1 item', L10n::tr('items', ['count' => 1]));
    }

    public function testEnglishPluralOther(): void
    {
        $this->writeYaml('en', "items: \"{count, plural, one{# item} other{# items}}\"\n");
        $this->assertSame('5 items', L10n::tr('items', ['count' => 5]));
    }

    public function testEnglishPluralZeroIsOther(): void
    {
        $this->writeYaml('en', "items: \"{count, plural, one{# item} other{# items}}\"\n");
        $this->assertSame('0 items', L10n::tr('items', ['count' => 0]));
    }

    public function testExactValueOverrideZero(): void
    {
        $this->writeYaml('en', "items: \"{count, plural, =0{none} one{# item} other{# items}}\"\n");
        $this->assertSame('none', L10n::tr('items', ['count' => 0]));
    }

    public function testFrenchZeroCountIsSingular(): void
    {
        $this->writeYaml('fr', "items: \"{count, plural, one{# élément} other{# éléments}}\"\n");
        L10n::setLocale('fr');
        $this->assertSame('0 élément', L10n::tr('items', ['count' => 0]));
        $this->assertSame('1 élément', L10n::tr('items', ['count' => 1]));
        $this->assertSame('2 éléments', L10n::tr('items', ['count' => 2]));
    }

    public function testRussianPluralRules(): void
    {
        $this->writeYaml('ru', "n: \"{count, plural, one{# штука} few{# штуки} many{# штук}}\"\n");
        L10n::setLocale('ru');
        $this->assertSame('1 штука',  L10n::tr('n', ['count' => 1]));
        $this->assertSame('3 штуки',  L10n::tr('n', ['count' => 3]));
        $this->assertSame('11 штук',  L10n::tr('n', ['count' => 11]));
        $this->assertSame('21 штука', L10n::tr('n', ['count' => 21]));
    }

    public function testArabicPluralRules(): void
    {
        $yaml = "n: \"{count, plural, zero{صفر} one{# كتاب} two{# كتابان} few{# كتب} many{# كتابًا} other{# كتاب}}\"\n";
        $this->writeYaml('ar', $yaml);
        L10n::setLocale('ar');
        L10n::useIntl(false);   // the built-in subset: Latin digits
        $this->assertSame('صفر',       L10n::tr('n', ['count' => 0]));
        $this->assertSame('1 كتاب',   L10n::tr('n', ['count' => 1]));
        $this->assertSame('2 كتابان', L10n::tr('n', ['count' => 2]));
        $this->assertSame('5 كتب',    L10n::tr('n', ['count' => 5]));
    }

    public function testArabicDigitsFollowCldrWithIntl(): void
    {
        if (!extension_loaded('intl')) {
            $this->markTestSkipped('intl not loaded');
        }
        $this->writeYaml('ar', "n: \"{count, plural, zero{صفر} one{# كتاب} two{# كتابان} few{# كتب} many{# كتابًا} other{# كتاب}}\"\n");
        // The digits come from the installed ICU's CLDR data, which changed over versions (older ICU writes
        // Arabic-Indic digits for ar, newer ICU Latin ones), so the expected digits are asked from ICU itself.
        $digits = static fn (string $locale, int $n): string => (string) (new \NumberFormatter($locale, \NumberFormatter::DECIMAL))->format($n);
        L10n::setLocale('ar');
        $this->assertSame('صفر', L10n::tr('n', ['count' => 0]));
        $this->assertSame($digits('ar', 5) . ' كتب', L10n::tr('n', ['count' => 5]), 'digits follow CLDR for ar');
        L10n::setLocale('ar_MA');
        $this->assertSame($digits('ar_MA', 5) . ' كتب', L10n::tr('n', ['count' => 5]), 'ar_MA reads the ar catalog and follows CLDR for ar_MA');
        $this->assertSame($digits('ar_MA', 11) . ' كتابًا', L10n::tr('n', ['count' => 11]));
    }

    public function testAsianNoPlural(): void
    {
        $this->writeYaml('zh', "items: \"{count, plural, one{# 个} other{# 个}}\"\n");
        L10n::setLocale('zh');
        // zh has no plural distinction — always 'other'
        $this->assertSame('1 个', L10n::tr('items', ['count' => 1]));
        $this->assertSame('5 个', L10n::tr('items', ['count' => 5]));
    }

    // ── number formatting ────────────────────────────────────────────────────

    public function testNumberFormatEnglish(): void
    {
        L10n::setLocale('en');
        $this->assertSame('1,234.56', L10n::number(1234.56, 2));
    }

    public function testNumberFormatGerman(): void
    {
        L10n::setLocale('de');
        $this->assertSame('1.234,56', L10n::number(1234.56, 2));
    }

    public function testNumberFormatNoDecimals(): void
    {
        L10n::setLocale('en');
        $this->assertSame('1,000', L10n::number(1000.0, 0));
    }

    // ── flatten() ────────────────────────────────────────────────────────────

    public function testFlattenConvertsNestedArrays(): void
    {
        $nested = ['a' => ['b' => ['c' => 'deep'], 'd' => 'mid'], 'e' => 'top'];
        $flat   = L10n::flatten($nested);
        $this->assertSame([
            'a.b.c' => 'deep',
            'a.d'   => 'mid',
            'e'     => 'top',
        ], $flat);
    }

    public function testFlattenTopLevelScalar(): void
    {
        $this->assertSame(['key' => 'val'], L10n::flatten(['key' => 'val']));
    }

    // ── catalog() ─────────────────────────────────────────────────────────────

    public function testCatalogReturnsLoadedTranslations(): void
    {
        $this->writeYaml('en', "foo: bar\nbaz: qux\n");
        $cat = L10n::catalog('en');
        $this->assertSame(['foo' => 'bar', 'baz' => 'qux'], $cat);
    }

    public function testCatalogReturnsEmptyArrayForMissingLocale(): void
    {
        $this->assertSame([], L10n::catalog('xx'));
    }

    // ── logger ────────────────────────────────────────────────────────────────

    public function testMissingKeyInvokesLogger(): void
    {
        $this->writeYaml('en', "greeting: Hello\n");
        $logged = [];
        L10n::setLogger(function (string $msg) use (&$logged) {
            $logged[] = $msg;
        });
        L10n::tr('totally.missing');
        $this->assertCount(1, $logged);
        $this->assertStringContainsString('totally.missing', $logged[0]);
    }

    public function testExistingKeyDoesNotInvokeLogger(): void
    {
        $this->writeYaml('en', "greeting: Hello\n");
        $called = false;
        L10n::setLogger(function () use (&$called) { $called = true; });
        L10n::tr('greeting');
        $this->assertFalse($called);
    }

    // ── PHP-array cache ───────────────────────────────────────────────────────

    public function testCacheFileIsWrittenOnFirstLoad(): void
    {
        $this->writeYaml('en', "cached: value\n");
        L10n::tr('cached');

        $cacheFile = $this->cacheDir . '/en.php';
        $this->assertFileExists($cacheFile);
        $cached = require $cacheFile;
        $this->assertSame('value', $cached['cached']);
    }

    public function testCacheIsUsedOnSubsequentLoad(): void
    {
        $this->writeYaml('en', "k: from_yaml\n");
        L10n::tr('k'); // writes cache

        // Replace cache with a different value; YAML stays the same.
        // Touch the cache to make it newer than the YAML so it is preferred.
        $cacheFile = $this->cacheDir . '/en.php';
        file_put_contents($cacheFile, '<?php return ["k" => "from_cache"];' . "\n");
        touch($cacheFile, time() + 10); // cache newer than yaml

        // Reset in-memory catalogs so the cache is re-read
        $r = new ReflectionClass(L10n::class);
        $p = $r->getProperty('catalogs');
        $p->setAccessible(true);
        $p->setValue(null, []);

        $this->assertSame('from_cache', L10n::tr('k'));
    }

    // ── setConfigResolver ─────────────────────────────────────────────────────

    public function testConfigResolverSetsLocale(): void
    {
        $this->writeYaml('fr', "greeting: Bonjour\n");
        L10n::setConfigResolver(fn() => ['locale' => 'fr', 'fallback_locale' => 'en']);
        $this->assertSame('Bonjour', L10n::tr('greeting'));
    }
    // ── Source text as the key (gettext style) ───────────────────────────────

    /** @return list<array{0: bool}> */
    public static function formatters(): array
    {
        return extension_loaded('intl') ? [[true], [false]] : [[false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formatters')]
    public function testMissingSourceTextIsFormatted(bool $intl): void
    {
        L10n::useIntl($intl);
        $this->assertSame('Hello, Ana', L10n::tr('Hello, {name}', ['name' => 'Ana']));
        $rows = '{count, plural, one {# row} other {# rows}}';
        $this->assertSame('1 row', L10n::tr($rows, ['count' => 1]));
        $this->assertSame('0 rows', L10n::tr($rows, ['count' => 0]));
        $this->assertSame('1,234 rows', L10n::tr($rows, ['count' => 1234]), 'the number in the locale\'s grouping');
        $this->assertSame('3 rows', L10n::tr($rows, ['count' => '3']), 'a numeric string counts');
        $this->assertSame('Showing 50 of 1,234 rows', L10n::tr('Showing {shown} of {total, plural, one {# row} other {# rows}}', ['shown' => 50, 'total' => 1234]));
        $this->assertSame('Ana\'s 2 keys', L10n::tr('Ana\'s {n, plural, one {# key} other {# keys}}', ['n' => 2]), 'an apostrophe before a letter stays');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formatters')]
    public function testSourceTextTranslatedWithFrenchPlurals(bool $intl): void
    {
        L10n::useIntl($intl);
        $this->writeYaml('fr', "\"Find more\": \"Trouver plus\"\n"
            . "\"{count, plural, one {# row} other {# rows}}\": \"{count, plural, one {# ligne} other {# lignes}}\"\n");
        L10n::setLocale('fr');
        $this->assertSame('Trouver plus', L10n::tr('Find more'));
        $rows = '{count, plural, one {# row} other {# rows}}';
        $this->assertSame('0 ligne', L10n::tr($rows, ['count' => 0]), 'French: 0 is singular');
        $this->assertSame('1 ligne', L10n::tr($rows, ['count' => 1]));
        $this->assertSame("1\u{202F}234 lignes", L10n::tr($rows, ['count' => 1234]), 'a narrow no-break space groups thousands');
        $this->assertSame('Not translated yet', L10n::tr('Not translated yet'), 'missing: the source text');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formatters')]
    public function testSelectAndPluralOnAnyArgument(bool $intl): void
    {
        L10n::useIntl($intl);
        $m = 'Over {via, select, mcp {the API or the MCP server} other {the API}}, {rows, plural, =0 {no row} one {# row} other {# rows}}.';
        $this->assertSame('Over the API or the MCP server, no row.', L10n::tr($m, ['via' => 'mcp', 'rows' => 0]));
        $this->assertSame('Over the API, 2 rows.', L10n::tr($m, ['via' => 'api', 'rows' => 2]));
    }

    public function testPlainPlaceholderKeepsANumberAsGiven(): void
    {
        $this->assertSame('In 2027', L10n::tr('In {year}', ['year' => 2027]), 'no plural: a plain replacement');
    }

    public function testContextTellsTwoMeaningsApart(): void
    {
        $this->writeYaml('fr', "Done: Fait\n_context:\n  status:\n    Done: Terminé\n");
        L10n::setLocale('fr');
        $this->assertSame('Fait', L10n::tr('Done'));
        $this->assertSame('Terminé', L10n::tr('Done', [], 'status'));
        $this->assertTrue(L10n::has('Done', 'fr', 'status'));
        $this->assertFalse(L10n::has('Done', 'fr', 'verb'));
        $this->assertSame('Done', L10n::tr('Done', [], 'verb'), 'missing with its context: the source text');
        $this->assertSame('_context.status.Done', L10n::catalogKey('Done', 'status'));
        $this->assertSame('Done', L10n::catalogKey('Done', ''));
    }

    public function testALocaleSetBeforeTheFrameworkWiringStays(): void
    {
        $this->writeYaml('fr', "greeting: Bonjour\n");
        \Taphra\PackageWiring::register(L10n::class, 'setConfigResolver', static fn() => ['locale' => 'en']);
        L10n::setLocale('fr');
        $this->assertSame('Bonjour', L10n::tr('greeting'), 'the request\'s locale is not replaced by the configured default');
        $this->assertSame('fr', L10n::locale());
        $this->assertSame('en', L10n::fallbackLocale(), 'the configured locale is the fallback');
    }

    public function testTheSourceLocaleReportsNoMissingKey(): void
    {
        $logged = [];
        L10n::setLogger(function (string $m) use (&$logged) { $logged[] = $m; });
        L10n::setSourceLocale('en');
        $this->assertSame('Sign in', L10n::tr('Sign in'));
        $this->assertSame([], $logged, 'English is the source: nothing is missing');
        L10n::setLocale('fr');
        $this->assertSame('Sign in', L10n::tr('Sign in'));
        $this->assertCount(1, $logged, 'French has no translation: reported');
        $this->assertStringContainsString('"Sign in"', $logged[0]);
        $this->assertSame('en', L10n::sourceLocale());
    }

    public function testConfigureTakesTheSourceLocale(): void
    {
        L10n::configure(['source_locale' => 'en']);
        $this->assertSame('en', L10n::sourceLocale());
    }

    public function testPlaceholdersAndPluralBranches(): void
    {
        $m = '{name} has {count, plural, =0 {nothing} one {# row} other {# rows in {sheet}}}';
        $this->assertSame(['count', 'name', 'sheet'], L10n::placeholders($m));
        $this->assertSame(['count' => ['=0', 'one', 'other']], L10n::pluralBranches($m));
        $this->assertSame([], L10n::placeholders('No placeholder.'));
        $this->assertSame(['kind'], L10n::placeholders('{kind, select, a {A} other {B}}'));
    }

    public function testPluralCategories(): void
    {
        $this->assertSame(['one', 'other'], L10n::pluralCategories('en'));
        $this->assertSame(['one', 'many', 'other'], L10n::pluralCategories('fr'));
        $this->assertSame(['one', 'many', 'other'], L10n::pluralCategories('es-MX'));
        $this->assertSame(['zero', 'one', 'two', 'few', 'many', 'other'], L10n::pluralCategories('ar'));
        $this->assertSame(['other'], L10n::pluralCategories('ja'));
    }

    public function testNumbersFollowCldrWithIntl(): void
    {
        if (!extension_loaded('intl')) {
            $this->markTestSkipped('intl not loaded');
        }
        L10n::setLocale('fr');
        $this->assertSame("1\u{202F}234,56", L10n::number(1234.56, 2));
        L10n::setLocale('es');
        $this->assertSame('12.345,5', L10n::number(12345.5, 1));
        L10n::setLocale('en');
        $this->assertSame('3', L10n::number(2.5), 'halves round up, as number_format does');
        $this->assertSame('-1,234.50', L10n::number(-1234.5, 2));
    }

    public function testNumbersWithoutIntl(): void
    {
        L10n::useIntl(false);
        L10n::setLocale('fr');
        $this->assertSame("1\u{202F}234,56", L10n::number(1234.56, 2));
        L10n::setLocale('ru');
        $this->assertSame("1\u{00A0}234", L10n::number(1234));
        L10n::setLocale('en');
        $this->assertSame('1,234.56', L10n::number(1234.56, 2));
    }

    // ── locale validation (path safety) ──────────────────────────────────────

    public static function invalidLocales(): array
    {
        return [
            'traversal'       => ['../x'],
            'deep traversal'  => ['en/../../etc/passwd'],
            'absolute'        => ['/tmp/evil'],
            'backslash'       => ['..\\x'],
            'null byte'       => ["en\0../x"],
            'dot'             => ['en.UTF-8'],
            'empty'           => [''],
            'one letter'      => ['e'],
            'digits'          => ['12'],
            'long subtag'     => ['en_abcdefghi'],
            'trailing _'      => ['en_'],
            'double _'        => ['en__US'],
            'space inside'    => ['en US'],
            'newline'         => ["en\nfr"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidLocales')]
    public function testSetLocaleRejectsMalformedTags(string $bad): void
    {
        $this->assertFalse(L10n::isValidLocale($bad));
        try {
            L10n::setLocale($bad);
            $this->fail('setLocale accepted ' . json_encode($bad));
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('en', L10n::locale(), 'a rejected tag must leave the locale unchanged');
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidLocales')]
    public function testLookupsWithMalformedLocaleThrow(string $bad): void
    {
        $this->expectException(\InvalidArgumentException::class);
        L10n::has('greeting', $bad);
    }

    public function testMalformedLocaleNeverLoadsAFile(): void
    {
        // A PHP file outside the translations dir that a traversal would reach.
        $outside = $this->cacheDir . '/evil.php';
        file_put_contents($outside, "<?php throw new \\RuntimeException('included');");
        try {
            L10n::catalog('../' . basename($this->cacheDir) . '/evil');
            $this->fail('catalog() accepted a traversal');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid locale tag', $e->getMessage());
        }
        foreach (['fallback' => fn() => L10n::setFallbackLocale('../x'),
                  'source'   => fn() => L10n::setSourceLocale('../x'),
                  'format'   => fn() => L10n::format('{n}', ['n' => 1], '../x')] as $name => $call) {
            try {
                $call();
                $this->fail("$name accepted a traversal");
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testValidLocaleShapesAreAccepted(): void
    {
        foreach (['en', 'fil', 'fr_CA', 'fr-CA', 'zh_Hant_TW', 'zh-Hant-TW', 'de_DE_1901', 'en_US_POSIX', 'ar-u-nu-latn', ' es '] as $ok) {
            $this->assertTrue(L10n::isValidLocale($ok), $ok);
            L10n::setLocale($ok);
        }
        L10n::setLocale('pt-BR');
        $this->assertSame('pt_BR', L10n::locale());
        if (extension_loaded('intl')) {
            // A BCP 47 extension with a one-letter singleton keeps working.
            $this->assertSame('1,234 x', L10n::format('{n, plural, other {# x}}', ['n' => 1234], 'ar-u-nu-latn'));
        }
    }

    public function testMalformedConfiguredLocaleIsIgnored(): void
    {
        $this->writeYaml('en', "greeting: Hello\n");
        L10n::setConfigResolver(fn() => ['locale' => '../../x']);
        $this->assertSame('Hello', L10n::tr('greeting'));
        $this->assertSame('en', L10n::locale());
    }
}
