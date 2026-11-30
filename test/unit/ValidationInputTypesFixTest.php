<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Taphra\Auth\Jwt;
use Taphra\Exceptions\ValidationException;
use Taphra\FormRequest;
use Taphra\Validator;

/**
 * Regressions found by the independent pre-release review:
 * a JSON number or list passed min:8 as a password, validated() returned input that failed
 * its rules, and a JWT's nbf (not before) claim was ignored.
 */
final class ValidationInputTypesFixTest extends TestCase
{
    private const SECRET = 'a-secret-of-at-least-thirty-two-bytes!';

    /** The string rule accepts text only: numbers, booleans and lists are not text. */
    public function testStringRuleAcceptsTextOnly(): void
    {
        $this->assertFalse(Validator::make(['p' => 'correct horse'], ['p' => 'required|string'])->validate()->fails());
        foreach ([99, 9.5, true, ['a'], ['k' => 'v']] as $value) {
            $v = Validator::make(['p' => $value], ['p' => 'required|string'])->validate();
            $this->assertTrue($v->fails(), 'string rule accepted ' . var_export($value, true));
            $this->assertSame(['The p must be text.'], $v->errors()['p']);
        }
    }

    /** A JSON number or a list of 8 items no longer passes a password rule. */
    public function testPasswordRuleRejectsNumbersAndLists(): void
    {
        $rules = ['password' => 'required|string|min:8|max:200'];
        $this->assertTrue(Validator::make(['password' => 9], $rules)->validate()->fails());
        $this->assertTrue(Validator::make(['password' => [1, 2, 3, 4, 5, 6, 7, 8]], $rules)->validate()->fails());
        $this->assertFalse(Validator::make(['password' => 'eight chars'], $rules)->validate()->fails());
    }

    /** A nullable string field still accepts null and the empty string. */
    public function testNullableStringSkipsEmptyValues(): void
    {
        $this->assertFalse(Validator::make(['n' => null], ['n' => 'nullable|string'])->validate()->fails());
        $this->assertFalse(Validator::make(['n' => ''], ['n' => 'nullable|string'])->validate()->fails());
    }

    /** validated() refuses input that failed its rules with a 422 that carries the errors. */
    public function testValidatedThrowsOnInvalidInput(): void
    {
        $request = new class (['title' => 'x', 'extra' => 'dropped']) extends FormRequest {
            public function rules(): array
            {
                return ['title' => 'required|string|min:3'];
            }
        };
        try {
            $request->validated();
            $this->fail('validated() returned input that failed its rules');
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertArrayHasKey('title', $e->errors());
        }
    }

    /** validated() still returns only the fields with rules when the input passes. */
    public function testValidatedReturnsRuledFieldsWhenValid(): void
    {
        $request = new class (['title' => 'Hello', 'extra' => 'dropped']) extends FormRequest {
            public function rules(): array
            {
                return ['title' => 'required|string|min:3'];
            }
        };
        $this->assertSame(['title' => 'Hello'], $request->validated());
        $this->assertFalse($request->fails());
    }

    /** A token whose nbf (not before) time is in the future is refused; a past nbf is accepted. */
    public function testJwtNotBeforeIsEnforced(): void
    {
        $future = Jwt::encode(['sub' => 1, 'nbf' => time() + 3600], self::SECRET);
        try {
            Jwt::decode($future, self::SECRET);
            $this->fail('a token was accepted before its nbf time');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not valid yet', $e->getMessage());
        }

        $past = Jwt::encode(['sub' => 1, 'nbf' => time() - 60], self::SECRET);
        $this->assertSame(1, Jwt::decode($past, self::SECRET)['sub']);
    }
}
