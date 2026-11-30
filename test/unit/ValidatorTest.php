<?php

use PHPUnit\Framework\TestCase;
use Taphra\Validator;

/**
 * Unit tests for Taphra\Validator (P4-1 / P4-2).
 * No DB, no network.
 */
class ValidatorTest extends TestCase
{
    // -----------------------------------------------------------------------
    // required
    // -----------------------------------------------------------------------

    public function testRequiredPassesWhenFieldPresent(): void
    {
        $v = Validator::make(['name' => 'Alice'], ['name' => 'required']);
        $this->assertTrue($v->validate()->passes());
    }

    public function testRequiredFailsWhenFieldMissing(): void
    {
        $v = Validator::make([], ['name' => 'required']);
        $this->assertTrue($v->validate()->fails());
        $this->assertNotEmpty($v->errors()['name']);
    }

    public function testRequiredFailsWhenFieldEmpty(): void
    {
        $v = Validator::make(['name' => ''], ['name' => 'required']);
        $this->assertTrue($v->validate()->fails());
    }

    // -----------------------------------------------------------------------
    // email
    // -----------------------------------------------------------------------

    public function testEmailPassesValidAddress(): void
    {
        $v = Validator::make(['e' => 'user@example.com'], ['e' => 'email']);
        $this->assertTrue($v->validate()->passes());
    }

    public function testEmailFailsInvalidAddress(): void
    {
        foreach (['notanemail', 'missing@', '@example.com', 'a@b'] as $bad) {
            $v = Validator::make(['e' => $bad], ['e' => 'email']);
            $this->assertTrue($v->validate()->fails(), "Expected fail for: $bad");
        }
    }

    // -----------------------------------------------------------------------
    // min / max
    // -----------------------------------------------------------------------

    public function testMinPassesOnSufficientLength(): void
    {
        $v = Validator::make(['pw' => 'longpassword'], ['pw' => 'min:8']);
        $this->assertTrue($v->validate()->passes());
    }

    public function testMinFailsOnShortValue(): void
    {
        $v = Validator::make(['pw' => 'short'], ['pw' => 'min:8']);
        $this->assertTrue($v->validate()->fails());
    }

    public function testMaxPassesOnShortValue(): void
    {
        $v = Validator::make(['tag' => 'hi'], ['tag' => 'max:10']);
        $this->assertTrue($v->validate()->passes());
    }

    public function testMaxFailsOnLongValue(): void
    {
        $v = Validator::make(['tag' => str_repeat('x', 20)], ['tag' => 'max:10']);
        $this->assertTrue($v->validate()->fails());
    }

    // -----------------------------------------------------------------------
    // integer
    // -----------------------------------------------------------------------

    public function testIntegerPassesNumericString(): void
    {
        $v = Validator::make(['age' => '25'], ['age' => 'integer']);
        $this->assertTrue($v->validate()->passes());
    }

    public function testIntegerFailsOnFloat(): void
    {
        $v = Validator::make(['age' => '25.5'], ['age' => 'integer']);
        $this->assertTrue($v->validate()->fails());
    }

    public function testIntegerFailsOnAlpha(): void
    {
        $v = Validator::make(['age' => 'abc'], ['age' => 'integer']);
        $this->assertTrue($v->validate()->fails());
    }

    // -----------------------------------------------------------------------
    // in
    // -----------------------------------------------------------------------

    public function testInPassesAllowedValue(): void
    {
        $v = Validator::make(['role' => 'admin'], ['role' => 'in:admin,editor,viewer']);
        $this->assertTrue($v->validate()->passes());
    }

    public function testInFailsDisallowedValue(): void
    {
        $v = Validator::make(['role' => 'superuser'], ['role' => 'in:admin,editor,viewer']);
        $this->assertTrue($v->validate()->fails());
    }

    // -----------------------------------------------------------------------
    // regex
    // -----------------------------------------------------------------------

    public function testRegexPassesMatchingValue(): void
    {
        $v = Validator::make(['slug' => 'hello-world-123'], ['slug' => 'regex:/^[a-z0-9-]+$/']);
        $this->assertTrue($v->validate()->passes());
    }

    public function testRegexFailsNonMatchingValue(): void
    {
        $v = Validator::make(['slug' => 'Hello World!'], ['slug' => 'regex:/^[a-z0-9-]+$/']);
        $this->assertTrue($v->validate()->fails());
    }

    // -----------------------------------------------------------------------
    // confirmed
    // -----------------------------------------------------------------------

    public function testConfirmedPassesWhenFieldsMatch(): void
    {
        $v = Validator::make(
            ['pw' => 'secret', 'password' => 'secret'],
            ['pw' => 'confirmed:password']
        );
        $this->assertTrue($v->validate()->passes());
    }

    public function testConfirmedFailsWhenFieldsDiffer(): void
    {
        $v = Validator::make(
            ['pw' => 'secret', 'password' => 'different'],
            ['pw' => 'confirmed:password']
        );
        $this->assertTrue($v->validate()->fails());
    }

    // -----------------------------------------------------------------------
    // Multiple rules chained
    // -----------------------------------------------------------------------

    public function testChainedRulesAllPass(): void
    {
        $v = Validator::make(
            ['age' => '25'],
            ['age' => 'required|integer|min:18|max:120']
        );
        $this->assertTrue($v->validate()->passes());
    }

    public function testChainedRulesCollectAllErrors(): void
    {
        // age fails both integer (it's alpha) and min:18 check
        $v = Validator::make(
            ['age' => 'abc'],
            ['age' => 'required|integer|min:18']
        );
        $v->validate();
        $this->assertTrue($v->fails());
    }

    // -----------------------------------------------------------------------
    // errors() / firstError()
    // -----------------------------------------------------------------------

    public function testErrorsReturnsArrayIndexedByField(): void
    {
        $v = Validator::make([], ['name' => 'required', 'email' => 'required']);
        $v->validate();
        $errors = $v->errors();
        $this->assertArrayHasKey('name', $errors);
        $this->assertArrayHasKey('email', $errors);
    }

    public function testFirstErrorReturnsStringOrNull(): void
    {
        $v = Validator::make([], ['name' => 'required']);
        $v->validate();
        $this->assertIsString($v->firstError('name'));
        $this->assertNull($v->firstError('nonexistent'));
    }

    // -----------------------------------------------------------------------
    // Custom rules (P4-2)
    // -----------------------------------------------------------------------

    public function testCustomRulePassesWhenCallbackReturnsTrue(): void
    {
        Validator::extend('even', function ($field, $value) {
            return is_numeric($value) && ($value % 2 === 0);
        }, ':field must be even');

        $v = Validator::make(['n' => '4'], ['n' => 'even']);
        $this->assertTrue($v->validate()->passes());
    }

    public function testCustomRuleFailsWhenCallbackReturnsFalse(): void
    {
        Validator::extend('even', function ($field, $value) {
            return is_numeric($value) && ($value % 2 === 0);
        }, ':field must be even');

        $v = Validator::make(['n' => '3'], ['n' => 'even']);
        $this->assertTrue($v->validate()->fails());
        $this->assertStringContainsString('even', $v->firstError('n'));
    }

    // -----------------------------------------------------------------------
    // validate() is idempotent
    // -----------------------------------------------------------------------

    public function testValidateIsIdempotent(): void
    {
        $v = Validator::make(['name' => 'Alice'], ['name' => 'required']);
        $v->validate();
        $v->validate(); // second call must not double-count errors
        $this->assertTrue($v->passes());
        $this->assertEmpty($v->errors());
    }

    // -----------------------------------------------------------------------
    // Hardening regressions
    // -----------------------------------------------------------------------

    protected function tearDown(): void
    {
        $prop = new \ReflectionProperty(Validator::class, 'databaseResolver');
        $prop->setValue(null, null);
    }

    private function fakeDb(int $count, ?array &$calls = null): object
    {
        $calls = [];
        return new class($count, $calls) {
            public function __construct(private int $count, private array &$calls) {}
            public function query(string $sql, array $bindings): array
            {
                $this->calls[] = [$sql, $bindings];
                return [['cnt' => $this->count]];
            }
        };
    }

    public function testUniqueFailsWhenRowExists(): void
    {
        $calls = [];
        $db = $this->fakeDb(1, $calls);
        Validator::setDatabaseResolver(fn(string $c) => $db);
        $v = Validator::make(['email' => 'a@example.com'], ['email' => 'unique:main,users,email']);
        $this->assertTrue($v->fails());
        $this->assertSame('The email has already been taken.', $v->firstError('email'));
        $this->assertSame([['SELECT COUNT(*) AS cnt FROM `users` WHERE `email` = ?', ['a@example.com']]], $calls);
    }

    public function testUniquePassesWhenNoRowAndBindsExcept(): void
    {
        $calls = [];
        $db = $this->fakeDb(0, $calls);
        Validator::setDatabaseResolver(fn(string $c) => $db);
        $v = Validator::make(['email' => 'a@example.com'], ['email' => 'unique:main,users,email,id,7']);
        $this->assertTrue($v->passes());
        $this->assertSame(['a@example.com', '7'], $calls[0][1]);
        $this->assertStringEndsWith('AND `id` != ?', $calls[0][0]);
    }

    public function testUniqueUsesPreparedStatementOnTaphraConnection(): void
    {
        $db = new class {
            public array $seen = [];
            public function quoteIdentifier($name) { return '"' . $name . '"'; }
            public function query($sql, $returnAll = true, $withAliases = true, array $params = []) {
                throw new \RuntimeException('query() must not be called without bindings');
            }
            public function queryStatement(array $st, bool $returnAll = true, bool $withAliases = true) {
                $this->seen = [$st, $returnAll, $withAliases];
                return [['cnt' => '2']];
            }
        };
        Validator::setDatabaseResolver(fn(string $c) => $db);
        $v = Validator::make(['email' => 'x@example.com'], ['email' => 'unique:main,users,email']);
        $this->assertTrue($v->fails());
        $this->assertSame('SELECT COUNT(*) AS cnt FROM "users" WHERE "email" = ?', $db->seen[0]['sqlWithParams']);
        $this->assertSame(['x@example.com'], $db->seen[0]['values']);
        $this->assertFalse($db->seen[2]);
    }

    public function testUniqueWithPdoSqlite(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite not available');
        }
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT)');
        $pdo->exec("INSERT INTO users (email) VALUES ('taken@example.com')");
        Validator::setDatabaseResolver(fn(string $c) => $pdo);
        $this->assertTrue(Validator::make(['e' => 'taken@example.com'], ['e' => 'unique:main,users,email'])->fails());
        $this->assertTrue(Validator::make(['e' => 'free@example.com'], ['e' => 'unique:main,users,email'])->passes());
        $this->assertTrue(Validator::make(['e' => 'taken@example.com'], ['e' => 'unique:main,users,email,id,1'])->passes());
    }

    public function testUniqueWithoutResolverThrows(): void
    {
        // Consume the framework's deferred resolver, then remove it.
        if (class_exists(\Taphra\PackageWiring::class)) {
            \Taphra\PackageWiring::applyTo(Validator::class);
        }
        (new \ReflectionProperty(Validator::class, 'databaseResolver'))->setValue(null, null);
        $this->expectException(\LogicException::class);
        Validator::make(['e' => 'a@example.com'], ['e' => 'unique:main,users,email'])->passes();
    }

    public function testUniqueRejectsUnsafeIdentifiers(): void
    {
        Validator::setDatabaseResolver(fn(string $c) => $this->fakeDb(0));
        $this->expectException(\InvalidArgumentException::class);
        Validator::make(['e' => 'a'], ['e' => ['unique:main,users`; DROP TABLE x; --,email']])->passes();
    }

    public function testUniqueDatabaseErrorPropagates(): void
    {
        $db = new class {
            public function query(string $sql, array $b): array { throw new \RuntimeException('db down'); }
        };
        Validator::setDatabaseResolver(fn(string $c) => $db);
        $this->expectExceptionMessage('db down');
        Validator::make(['e' => 'a@example.com'], ['e' => 'unique:main,users,email'])->passes();
    }

    public function testMinOnStringComparesLengthNotValue(): void
    {
        // "99" is two characters: min:8 is a length check without a numeric rule.
        $this->assertTrue(Validator::make(['pw' => '99'], ['pw' => 'min:8'])->fails());
        $this->assertTrue(Validator::make(['pw' => '12345678'], ['pw' => 'min:8'])->passes());
        $this->assertTrue(Validator::make(['code' => '123456'], ['code' => 'max:5'])->fails());
    }

    public function testMinMaxCompareValueOnNumericFields(): void
    {
        $this->assertTrue(Validator::make(['age' => '99'], ['age' => 'integer|min:18'])->passes());
        $this->assertTrue(Validator::make(['age' => '9'], ['age' => 'numeric|min:18'])->fails());
        $this->assertTrue(Validator::make(['age' => 150], ['age' => 'max:120'])->fails());
        $this->assertTrue(Validator::make(['price' => 9.5], ['price' => 'min:10'])->fails());
    }

    public function testMinMaxCountArrays(): void
    {
        $this->assertTrue(Validator::make(['tags' => ['a']], ['tags' => 'min:2'])->fails());
        $this->assertTrue(Validator::make(['tags' => ['a', 'b']], ['tags' => 'min:2|max:2'])->passes());
        $this->assertTrue(Validator::make(['tags' => ['a', 'b', 'c']], ['tags' => 'max:2'])->fails());
    }

    public function testArraysFailSingleValueRules(): void
    {
        $rules = ['email', 'url', 'alpha', 'alpha_num', 'in:a,b', 'not_in:x', 'regex:/^a$/',
                  'starts_with:a', 'ends_with:a', 'integer', 'numeric', 'boolean', 'date', 'json',
                  'phone', 'domain', 'min_digits:1', 'max_digits:9'];
        foreach ($rules as $rule) {
            $v = Validator::make(['f' => ['a']], ['f' => $rule]);
            $this->assertTrue($v->fails(), "Expected an array to fail '$rule'");
        }
    }

    public function testArraysStillReachCustomRules(): void
    {
        Validator::extend('list_of_two', fn($f, $v) => is_array($v) && count($v) === 2);
        $this->assertTrue(Validator::make(['f' => [1, 2]], ['f' => 'list_of_two'])->passes());
    }

    public function testUnknownRuleThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown validation rule 'emial'");
        Validator::make(['e' => 'a@example.com'], ['e' => 'required|emial'])->passes();
    }

    public function testUnknownRuleThrowsEvenWhenFieldIsEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Validator::make([], ['e' => 'nullable|strng'])->passes();
    }

    public function testUrlRejectsScriptSchemes(): void
    {
        foreach (['javascript://comment%0Aalert(1)', 'javascript:alert(1)', 'data:text/html,<script>x</script>',
                  'vbscript:msgbox(1)', 'file:///etc/passwd'] as $bad) {
            $this->assertTrue(Validator::make(['u' => $bad], ['u' => 'url'])->fails(), "Expected fail for $bad");
        }
        foreach (['https://example.com/a?b=c', 'http://localhost:8080', 'ftp://files.example.com/x'] as $ok) {
            $this->assertTrue(Validator::make(['u' => $ok], ['u' => 'url'])->passes(), "Expected pass for $ok");
        }
    }

    public function testUrlSchemeListIsConfigurable(): void
    {
        $this->assertTrue(Validator::make(['u' => 'http://example.com'], ['u' => 'url:https'])->fails());
        $this->assertTrue(Validator::make(['u' => 'https://example.com'], ['u' => 'url:https'])->passes());
    }
}
