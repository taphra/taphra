<?php

use Taphra\Validator;

/**
 * Pest-style tests for Taphra\Validator.
 *
 * Run with: php vendor/bin/pest test/pest --bootstrap test/pest/pest.php --configuration test/phpunit.xml
 */

dataset('valid emails', [
    'user@example.com',
    'alice@mail.example.com',
    'tag+alias@example.org',
]);

dataset('invalid emails', [
    'notanemail',
    'missing@',
    '@example.com',
]);

test('required passes when field present', function () {
    $v = Validator::make(['name' => 'Alice'], ['name' => 'required']);
    expect($v->validate()->passes())->toBeTrue();
});

test('required fails when field missing', function () {
    $v = Validator::make([], ['name' => 'required']);
    expect($v->validate()->fails())->toBeTrue();
});

test('email passes valid address', function (string $email) {
    $v = Validator::make(['e' => $email], ['e' => 'email']);
    expect($v->validate()->passes())->toBeTrue();
})->with('valid emails');

test('email fails invalid address', function (string $email) {
    $v = Validator::make(['e' => $email], ['e' => 'email']);
    expect($v->validate()->fails())->toBeTrue();
})->with('invalid emails');

test('min rule rejects short values', function () {
    $v = Validator::make(['pw' => 'abc'], ['pw' => 'min:8']);
    expect($v->validate()->fails())->toBeTrue();
});

test('integer rule rejects floats', function () {
    $v = Validator::make(['n' => '3.14'], ['n' => 'integer']);
    expect($v->validate()->fails())->toBeTrue();
});

test('in rule allows listed values', function () {
    $v = Validator::make(['role' => 'admin'], ['role' => 'in:admin,editor,viewer']);
    expect($v->validate()->passes())->toBeTrue();
});

test('in rule rejects unlisted values', function () {
    $v = Validator::make(['role' => 'superadmin'], ['role' => 'in:admin,editor,viewer']);
    expect($v->validate()->fails())->toBeTrue();
});

test('regex rule matches pattern', function () {
    $v = Validator::make(['slug' => 'hello-world'], ['slug' => 'regex:/^[a-z0-9-]+$/']);
    expect($v->validate()->passes())->toBeTrue();
});

test('firstError returns string or null', function () {
    $v = Validator::make([], ['name' => 'required']);
    $v->validate();
    expect($v->firstError('name'))->toBeString();
    expect($v->firstError('nonexistent'))->toBeNull();
});
