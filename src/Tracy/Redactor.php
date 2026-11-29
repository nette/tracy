<?php declare(strict_types=1);

/**
 * This file is part of the Tracy (https://tracy.nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Tracy;

use function is_array, is_string, strlen;
use const JSON_INVALID_UTF8_SUBSTITUTE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE;


/**
 * Decides which data is sensitive and hides it.
 * @internal
 */
final class Redactor
{
	public const HiddenValue = '*****';

	/** shorter values are hidden only under their key */
	public const MinValueLength = 6;

	public const DefaultKeys = [
		'password', 'passwd', 'pass', 'pwd', 'pw', 'secret', 'token', 'api key', 'apikey', 'private key', 'access key',
		'authorization', 'credential', 'credentials', 'dsn', 'creditcard', 'credit card', 'cc', 'pin', 'PHP_AUTH_DIGEST',
	];

	/** request variables that CGI, web servers and PHP put into $_SERVER; any other name is an environment variable */
	private const ServerVariables = [
		'AUTH_TYPE', 'CONTENT_LENGTH', 'CONTENT_TYPE', 'GATEWAY_INTERFACE', 'PATH_INFO', 'PATH_TRANSLATED', 'QUERY_STRING',
		'REMOTE_ADDR', 'REMOTE_HOST', 'REMOTE_IDENT', 'REMOTE_USER', 'REQUEST_METHOD', 'SCRIPT_NAME', 'SERVER_NAME',
		'SERVER_PORT', 'SERVER_PROTOCOL', 'SERVER_SOFTWARE',
		'CONTEXT_DOCUMENT_ROOT', 'CONTEXT_PREFIX', 'DOCUMENT_ROOT', 'DOCUMENT_URI', 'HTTPS', 'REDIRECT_STATUS', 'REDIRECT_URL',
		'REMOTE_PORT', 'REQUEST_SCHEME', 'REQUEST_URI', 'SCRIPT_FILENAME', 'SCRIPT_URI', 'SCRIPT_URL', 'SERVER_ADDR',
		'SERVER_ADMIN', 'SERVER_SIGNATURE', 'UNIQUE_ID',
		'PHP_SELF', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST', 'REQUEST_TIME', 'REQUEST_TIME_FLOAT', 'FCGI_ROLE',
		'ORIG_PATH_INFO', 'ORIG_PATH_TRANSLATED', 'ORIG_SCRIPT_NAME', 'ORIG_SCRIPT_FILENAME', 'argv', 'argc',
	];

	private const MaxCollectDepth = 10;

	/** @var array<string, true>  whole keys and Class::$property entries, lowercase */
	private array $keys = [];

	/** @var array<string, true>  names of environment variables, case-sensitive */
	private array $environment = [];

	/** finds words of any entry among the words of a key */
	private ?string $pattern;

	/** @var array<string, bool> */
	private array $matches = [];

	/** @var ?(\Closure(string, mixed, ?string): bool) */
	private ?\Closure $scrubber;

	/** @var array<string, string>  collected values in all their forms => HiddenValue */
	private array $values = [];


	/**
	 * @param  array<string|int>  $keysToHide
	 * @param  ?(callable(string $key, mixed $value, ?string $class): bool)  $scrubber
	 */
	public function __construct(array $keysToHide = [], ?callable $scrubber = null)
	{
		$words = [];
		foreach ($keysToHide as $key) {
			$key = (string) $key;
			$this->keys[strtolower($key)] = true;
			if (str_starts_with($key, 'HTTP_')) { // name of a header in $_SERVER
				$this->keys[strtolower(strtr(substr($key, 5), '_', '-'))] = true;
			}

			if (!str_contains($key, '::$') && ($entry = trim(self::splitWords($key))) !== '') {
				$words[$entry] = true;
			}
		}

		$this->pattern = $words ? '# (?:' . implode('|', array_keys($words)) . ') #' : null;
		$this->scrubber = $scrubber ? $scrubber(...) : null;
	}


	public function isSensitive(string $key, mixed $value = null, ?string $class = null): bool
	{
		return $this->isSecret($key, $value, $class) || isset($this->environment[$key]);
	}


	/**
	 * Decides by the keys, the scrubber and SensitiveParameterValue; only such values are collected.
	 */
	private function isSecret(string $key, mixed $value, ?string $class): bool
	{
		return $value instanceof \SensitiveParameterValue
			|| ($this->scrubber !== null && ($this->scrubber)($key, $value, $class))
			|| ($this->matches[$key] ??= $this->matchKey($key))
			|| ($class !== null && isset($this->keys[strtolower($class . '::$' . $key)]));
	}


	/**
	 * Matches the whole key, or an entry whose words occur among the key's words as a consecutive run.
	 */
	private function matchKey(string $key): bool
	{
		return isset($this->keys[strtolower($key)])
			|| ($this->pattern !== null && preg_match($this->pattern, self::splitWords($key)));
	}


	/**
	 * Splits camelCase, snake_case, kebab-case etc. into lowercase words, digits apart, as ' word word '.
	 */
	private static function splitWords(string $s): string
	{
		preg_match_all('#[A-Z]+(?![a-z])|[A-Z]?[a-z]+|[0-9]+#', $s, $m);
		return ' ' . strtolower(implode(' ', $m[0])) . ' ';
	}


	/**
	 * Hides also the session cookie and id, the Cookie and Set-Cookie headers, and environment variables found
	 * in $_SERVER, these only under their names.
	 */
	public function hideCookiesAndEnvironment(): void
	{
		foreach (['cookie', 'set-cookie', 'http_cookie', strtolower(session_name())] as $key) {
			$this->keys[$key] = true;
		}

		if (session_status() === PHP_SESSION_ACTIVE) {
			$this->addValue(session_id());
		}

		foreach (array_keys($_SERVER) as $name) {
			if (!self::isServerVariable($name = (string) $name)) {
				$this->environment[$name] = true;
			}
		}

		$this->matches = [];
	}


	/**
	 * Recognizes a request variable also behind the REDIRECT_ prefixes Apache adds after an internal redirect.
	 */
	private static function isServerVariable(string $name): bool
	{
		return in_array($name, self::ServerVariables, true)
			|| str_starts_with($name, 'HTTP_')
			|| str_starts_with($name, 'SSL_')
			|| (str_starts_with($name, 'REDIRECT_') && self::isServerVariable(substr($name, 9)));
	}


	/**
	 * Hides values of query parameters whose name or any [segment] of it is sensitive, in URL or query string.
	 */
	public function hideQuery(string $url): string
	{
		return preg_replace_callback('#(?<=^|[?&])([^&=?/]+)=([^&]*)#', function (array $m): string {
			$name = urldecode($m[1]);
			$value = urldecode($m[2]);
			foreach (array_unique([$name, ...preg_split('#[[\]]+#', $name, flags: PREG_SPLIT_NO_EMPTY)]) as $key) {
				if ($this->isSensitive($key, $value)) {
					return $m[1] . '=' . self::HiddenValue;
				}
			}

			return $m[0];
		}, $url);
	}


	/**
	 * Remembers string values stored under sensitive keys at any depth, so that hideValues() hides them anywhere.
	 * @param  mixed[]  ...$data
	 */
	public function collectValues(array ...$data): void
	{
		foreach ($data as $arr) {
			$this->collectFrom($arr, sensitive: false, depth: 0);
		}
	}


	/** @param  mixed[]  $data */
	private function collectFrom(array $data, bool $sensitive, int $depth): void
	{
		foreach ($data as $key => $value) {
			$hidden = $sensitive || $this->isSecret((string) $key, $value, null);
			if (is_string($value)) {
				if ($hidden) {
					$this->addValue($value);
				}
			} elseif (is_array($value) && $depth < self::MaxCollectDepth) {
				$this->collectFrom($value, $hidden, $depth + 1);
			}
		}
	}


	/**
	 * Registers the value with its URL-encoded and JSON-escaped forms, credentials after an authorization scheme also alone.
	 */
	private function addValue(string $value): void
	{
		if (strlen($value) < self::MinValueLength) {
			return;
		} elseif (preg_match('#^[a-z]+ (\S+)$#Di', $value, $m)) {
			$this->addValue($m[1]);
		}

		$forms = [
			$value,
			urlencode($value),
			rawurlencode($value),
			substr(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE), 1, -1),
			substr(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1),
		];
		foreach ($forms as $form) {
			$this->values[$form] = self::HiddenValue;
		}
	}


	/**
	 * Hides every occurrence of the collected values in the string.
	 */
	public function hideValues(string $s): string
	{
		return $this->values ? strtr($s, $this->values) : $s;
	}
}
