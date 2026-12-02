<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Exceptions\ValidationException;
use Taphra\FormRequest;
use Taphra\Validator;

/** A form request that names its fields. */
class ValidatorAttributesLimitRequest extends FormRequest
{
    public function rules(): array
    {
        return ['rate_limit_per_minute' => 'required|integer|min:1', 'label' => 'required'];
    }

    public function attributes(): array
    {
        return ['rate_limit_per_minute' => 'rate limit'];
    }
}

/** A form request without names: the messages use the input names, as before. */
class ValidatorAttributesPlainRequest extends FormRequest
{
    public function rules(): array
    {
        return ['rate_limit_per_minute' => 'required|integer|min:1'];
    }
}

/**
 * Readable field names in validation messages (#12): Validator::attributes()
 * and FormRequest::attributes() name the fields in every message; errors()
 * stays keyed by the input name, and without names nothing changes.
 */
#[Group('unit')]
class ValidatorAttributesTest extends TestCase
{
    /** A failing value for each rule that has a message of its own, with that message for the field "the_field". */
    private const FAILING = [
        'required'        => [null, 'The the_field field is required.'],
        'email'           => ['x', 'The the_field must be a valid email address.'],
        'integer'         => ['x', 'The the_field must be an integer.'],
        'numeric'         => ['x', 'The the_field must be a number.'],
        'boolean'         => ['x', 'The the_field must be true or false.'],
        'url'             => ['x', 'The the_field must be a valid URL.'],
        'alpha'           => ['1', 'The the_field may only contain letters.'],
        'alpha_num'       => ['-', 'The the_field may only contain letters and numbers.'],
        'json'            => ['{', 'The the_field must be a valid JSON string.'],
        'date'            => ['not a date at all', 'The the_field must be a valid date.'],
        'string'          => [5, 'The the_field must be text.'],
        'min:3'           => ['ab', 'The the_field must be at least 3.'],
        'max:1'           => ['ab', 'The the_field may not be greater than 1.'],
        'min_digits:3'    => ['1', 'The the_field must have at least 3 digits.'],
        'max_digits:1'    => ['12', 'The the_field may not have more than 1 digits.'],
        'in:a,b'          => ['c', 'The selected the_field is invalid.'],
        'not_in:a'        => ['a', 'The selected the_field is invalid.'],
        'regex:/^a$/'     => ['b', 'The the_field format is invalid.'],
        'confirmed'       => ['a', 'The the_field confirmation does not match.'],
        'starts_with:a'   => ['b', 'The the_field must start with a.'],
        'ends_with:a'     => ['b', 'The the_field must end with a.'],
        'phone'           => ['x', 'The the_field must be a valid phone number.'],
        'domain'          => ['-', 'The the_field must be a valid domain name.'],
        'attr_even'       => ['3', 'the_field must be an even number'],
    ];

    public static function setUpBeforeClass(): void
    {
        Validator::extend('attr_even', fn ($field, $value) => (int) $value % 2 === 0, ':field must be an even number');
    }

    public function testWithoutNamesTheMessagesAreAsBefore(): void
    {
        foreach (self::FAILING as $rule => [$value, $message]) {
            $v = Validator::make(['the_field' => $value], ['the_field' => $rule]);
            $this->assertSame(['the_field' => [$message]], $v->errors(), $rule);
        }
    }

    public function testEveryMessageUsesTheName(): void
    {
        foreach (self::FAILING as $rule => [$value, $message]) {
            $v = Validator::make(['the_field' => $value], ['the_field' => $rule])->attributes(['the_field' => 'field name']);
            $this->assertSame(['the_field' => [str_replace('the_field', 'field name', $message)]], $v->errors(), $rule);
        }
    }

    public function testOnlyTheNamedFieldsChange(): void
    {
        $v = Validator::make(['rate_limit_per_minute' => '0'], ['rate_limit_per_minute' => 'integer|min:1', 'title' => 'required'])
            ->attributes(['rate_limit_per_minute' => 'rate limit']);
        $this->assertSame([
            'rate_limit_per_minute' => ['The rate limit must be at least 1.'],
            'title'                 => ['The title field is required.'],
        ], $v->errors());
        $this->assertSame('The rate limit must be at least 1.', $v->firstError('rate_limit_per_minute'));
    }

    public function testNamesGivenAfterTheValidationRanAreUsed(): void
    {
        $v = Validator::make(['a' => ''], ['a' => 'required']);
        $this->assertSame('The a field is required.', $v->firstError('a'));
        $v->attributes(['a' => 'name'])->attributes(['b' => 'other']);
        $this->assertSame('The name field is required.', $v->firstError('a'));
    }

    public function testANameMustBeAString(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Validator::make([], [])->attributes(['a' => ['x']]);
    }

    public function testAFormRequestNamesItsFields(): void
    {
        $request = new ValidatorAttributesLimitRequest(['rate_limit_per_minute' => '0']);
        $this->assertSame([
            'rate_limit_per_minute' => ['The rate limit must be at least 1.'],
            'label'                 => ['The label field is required.'],
        ], $request->errors());

        try {
            $request->validated();
            $this->fail('invalid input is refused');
        } catch (ValidationException $e) {
            $this->assertSame(['The rate limit must be at least 1.'], $e->errors()['rate_limit_per_minute']);
        }
    }

    public function testAFormRequestWithoutNamesIsAsBefore(): void
    {
        $request = new ValidatorAttributesPlainRequest(['rate_limit_per_minute' => '0']);
        $this->assertSame(['rate_limit_per_minute' => ['The rate_limit_per_minute must be at least 1.']], $request->errors());
    }
}
