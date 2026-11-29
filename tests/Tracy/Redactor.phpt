<?php declare(strict_types=1);

/**
 * Test: Tracy\Redactor matches keys by words
 */

use Tester\Assert;
use Tracy\Redactor;

require __DIR__ . '/../bootstrap.php';


test('entry matches a consecutive run of words of the key', function () {
	$redactor = new Redactor(['password', 'api key', 'pin', 'cc', 'pass', 'token', 'pw']);
	foreach ([
		'password', 'PASSWORD', 'DB_PASSWORD', 'userPassword', 'password2', 'user-password-hash', 'db.password',
		'X-Api-Key', 'API_KEY', 'apiKey', 'APIKey', 'x_api_key_old', 'pin', 'PIN_CODE', 'cc', 'cc_number', 'ccNumber',
		'pass', 'passPhrase', 'user_pass', 'token', 'csrfToken', 'X-Auth-Token', 'PHP_AUTH_PW',
	] as $key) {
		Assert::true($redactor->isSensitive($key), $key);
	}

	foreach ([
		'shipping', 'spinner', 'account', 'accept', 'passenger', 'compass', 'passport', 'tokenizer', 'api', 'key',
		'keyApi', 'api_other_key', 'apikey', 'pwd', 'user', 'pwned', '',
	] as $key) {
		Assert::false($redactor->isSensitive($key), $key);
	}
});


test('whole key matches exactly, case-insensitively', function () {
	$redactor = new Redactor(['a[b]', 'X-Api-Key', 'apikey']);
	Assert::true($redactor->isSensitive('A[B]'));
	Assert::true($redactor->isSensitive('x-api-key'));
	Assert::true($redactor->isSensitive('APIKEY'));
	Assert::true($redactor->isSensitive('a_b'));
	Assert::false($redactor->isSensitive('apikeys'));
});


test('Class::$property entry matches only that property exactly', function () {
	$redactor = new Redactor(['Foo::$secretValue']);
	Assert::true($redactor->isSensitive('secretValue', null, 'Foo'));
	Assert::true($redactor->isSensitive('SECRETVALUE', null, 'foo'));
	Assert::false($redactor->isSensitive('secretValue', null, 'Bar'));
	Assert::false($redactor->isSensitive('secretValue'));
	Assert::false($redactor->isSensitive('secret_value', null, 'Foo'));
	Assert::false($redactor->isSensitive('fooSecretValue'));
});


test('scrubber and SensitiveParameterValue', function () {
	$args = [];
	$redactor = new Redactor([], function (string $key, mixed $value, ?string $class) use (&$args): bool {
		$args[] = [$key, $value, $class];
		return $value === 42;
	});
	Assert::true($redactor->isSensitive('a', 42, 'Foo'));
	Assert::false($redactor->isSensitive('b', 1));
	Assert::true($redactor->isSensitive('c', new SensitiveParameterValue(1)));
	Assert::same([['a', 42, 'Foo'], ['b', 1, null]], $args);
});


test('default entries', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	foreach ([ // the table shared with nette/mcp-inspector
		'password', 'PASSWORD', 'DB_PASSWORD', 'userPassword', 'password2', 'user-password-hash', 'db.password', 'passwd', 'pass',
		'SMTP_PASS', 'passPhrase', 'pwd', 'pw', 'PHP_AUTH_PW', 'secret', 'clientSecret', 'APP_SECRET', 'token', 'refresh_token',
		'csrfToken', 'X-Auth-Token', 'X-Api-Key', 'API_KEY', 'api_key', 'apiKey', 'APIKey', 'apikey', 'private_key', 'privateKey',
		'AWS_ACCESS_KEY_ID', 'authorization', 'Authorization', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'credential',
		'credentials', 'dsn', 'DATABASE_DSN', 'database.default.dsn', 'creditcard', 'credit_card', 'creditCard', 'cc', 'cc_number',
		'ccNumber', 'pin', 'PIN_CODE',
	] as $key) {
		Assert::true($redactor->isSensitive($key), $key);
	}

	foreach ([
		'', 'user', 'PHP_AUTH_USER', 'AUTH_TYPE', 'auth', 'author', 'author_id', 'authorName', 'shipping', 'spinner', 'account',
		'accept', 'passenger', 'compass', 'passport', 'bypass', 'tokenizer', 'secretary', 'pwned', 'api', 'key', 'cacheKey',
		'keyApi', 'connection', 'HTTP_HOST',
	] as $key) {
		Assert::false($redactor->isSensitive($key), $key);
	}

	Assert::true($redactor->isSensitive('PHP_AUTH_DIGEST')); // outside the shared table
});


test('pathological input', function () {
	$redactor = new Redactor(['api key', 'password']);
	foreach (['A', 'Aa', 'aA', 'A1', '_', 'AAa', 'api', 'api ', 'apiKe'] as $fragment) {
		$key = str_repeat($fragment, (int) ceil(10000 / strlen($fragment)));
		Assert::false($redactor->isSensitive($key), $fragment);
	}

	Assert::true($redactor->isSensitive(str_repeat('A', 10000) . 'Password'));
});
