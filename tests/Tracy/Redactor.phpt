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


test('hideQuery() hides values of sensitive parameters, the rest of the URL is kept', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	Assert::same('/a=b/?user=john&password=*****&x', $redactor->hideQuery('/a=b/?user=john&password=secret&x'));
	Assert::same('user=john&PassWord=*****&password', $redactor->hideQuery('user=john&PassWord=secret&password'));
	Assert::same('?pass%77ord=*****&a+b=%41', $redactor->hideQuery('?pass%77ord=secret&a+b=%41'));
	Assert::same('?password=*****&b=1', $redactor->hideQuery('?password=&b=1'));
	Assert::same('?password', $redactor->hideQuery('?password'));
	Assert::same('/password=secret', $redactor->hideQuery('/password=secret'));
});


test('hideQuery() judges the name as a whole and by its [segments]', function () {
	$redactor = new Redactor([...Redactor::DefaultKeys, 'a[b]']);
	Assert::same('?a[password]=*****&a%5Bx%5D%5Bpassword%5D=*****', $redactor->hideQuery('?a[password]=1&a%5Bx%5D%5Bpassword%5D=2'));
	Assert::same('?a[b]=*****&a[c]=3', $redactor->hideQuery('?a[b]=1&a[c]=3'));
	Assert::same('?password[]=*****', $redactor->hideQuery('?password[]=1'));
});


test('hideQuery() passes decoded name and value to the scrubber', function () {
	$args = [];
	$redactor = new Redactor(Redactor::DefaultKeys, function (string $key, mixed $value, ?string $class) use (&$args): bool {
		$args[] = [$key, $value, $class];
		return $value === 'top secret';
	});
	Assert::same('?x%5Bk%5D=*****', $redactor->hideQuery('?x%5Bk%5D=top+secret'));
	Assert::same([['x[k]', 'top secret', null]], $args);
});


test('hideQuery() with pathological input', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	foreach (['&a=', '&a', '[[', '%', '?', '=', 'a'] as $fragment) {
		$s = str_repeat($fragment, (int) ceil(10000 / strlen($fragment)));
		Assert::same($s, $redactor->hideQuery($s));
	}

	$s = '?' . str_repeat('password=x&', 1000);
	Assert::same('?' . str_repeat('password=*****&', 1000), $redactor->hideQuery($s));
});


test('hideValues() is a no-op without collected values', function () {
	$redactor = new Redactor(['password']);
	Assert::same('password=hunter2-secret', $redactor->hideValues('password=hunter2-secret'));

	$redactor->collectValues(['user' => 'john-the-user'], []);
	Assert::same('john-the-user', $redactor->hideValues('john-the-user'));
});


test('values under sensitive keys are collected at any depth', function () {
	$redactor = new Redactor(['password', 'token']);
	$redactor->collectValues(
		['password' => 'first-secret', 'user' => 'john-the-user'],
		['a' => ['b' => ['db_password' => 'second-secret']]],
		['token' => ['x' => 'third-secret', 'y' => ['z' => 'fourth-secret']]],
		['password' => 123_456_789, 'token' => true],
	);

	Assert::same(
		'***** ***** ***** ***** john-the-user 123456789',
		$redactor->hideValues('first-secret second-secret third-secret fourth-secret john-the-user 123456789'),
	);
});


test('only values of at least MinValueLength bytes are collected', function () {
	$redactor = new Redactor(['password']);
	$redactor->collectValues(['password' => str_repeat('a', Redactor::MinValueLength - 1)], ['password' => 'bcdefg']);
	Assert::same('aaaaa *****', $redactor->hideValues('aaaaa bcdefg'));
});


test('credentials after an authorization scheme are collected also alone', function () {
	$redactor = new Redactor(['authorization']);
	$redactor->collectValues(['HTTP_AUTHORIZATION' => 'Bearer abcdef123']);
	Assert::same('*****', $redactor->hideValues('Bearer abcdef123'));
	Assert::same('token ***** rejected', $redactor->hideValues('token abcdef123 rejected'));

	$redactor = new Redactor(['authorization']);
	$redactor->collectValues(['authorization' => 'Bearer abc'], ['authorization' => 'two words here']);
	Assert::same('abc words here', $redactor->hideValues('abc words here'));

	$redactor = new Redactor(['authorization']);
	foreach (['a', 'a ', ' a', 'a a'] as $fragment) {
		$redactor->collectValues(['authorization' => str_repeat($fragment, 10000)]);
	}

	Assert::same('x', $redactor->hideValues('x'));
});


test('scrubber decides what is collected', function () {
	$redactor = new Redactor([], fn(string $key, mixed $value): bool => $value === 'scrubbed-value');
	$redactor->collectValues(['a' => 'scrubbed-value', 'b' => 'visible-value']);
	Assert::same('***** visible-value', $redactor->hideValues('scrubbed-value visible-value'));
});


test('URL-encoded and JSON-escaped forms are hidden', function () {
	$redactor = new Redactor(['password']);
	$redactor->collectValues(['password' => 'a b/c"d~é']);
	Assert::same('*****', $redactor->hideValues('a b/c"d~é'));
	Assert::same('?q=*****', $redactor->hideValues('?q=' . urlencode('a b/c"d~é')));
	Assert::same('?q=*****', $redactor->hideValues('?q=' . rawurlencode('a b/c"d~é')));
	Assert::same('{"p":"*****"}', $redactor->hideValues(json_encode(['p' => 'a b/c"d~é'])));
	Assert::same(
		'{"p":"*****"}',
		$redactor->hideValues(json_encode(['p' => 'a b/c"d~é'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
	);
});


test('reference cycles are walked within a depth limit', function () {
	$data = ['password' => 'cyclic-secret'];
	$data['self'] = &$data;
	$redactor = new Redactor(['password']);
	$redactor->collectValues($data);
	Assert::same('*****', $redactor->hideValues('cyclic-secret'));
});
