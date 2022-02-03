<?php declare(strict_types=1);

/**
 * This file is part of the Tracy (https://tracy.nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Tracy\Bridges\Nette;

use Nette;
use Nette\DI\Definitions\Statement;
use Nette\Schema\Expect;
use Tracy;
use function is_array, is_string;


/**
 * Tracy extension for Nette DI.
 * @property object{
 *     email: string|list<string>|null,
 *     fromEmail: string|null,
 *     emailSnooze: string|null,
 *     reportExpiration: string|null,
 *     logSeverity: int|string|list<string>|null,
 *     editor: string|false|null,
 *     browser: string|null,
 *     errorTemplate: string|null,
 *     strictMode: bool|int|string|list<string>|null,
 *     showBar: bool|null,
 *     maxLength: int|null,
 *     maxDepth: int|null,
 *     maxItems: int|null,
 *     keysToHide: array<mixed>|null,
 *     dumpTheme: string|null,
 *     showLocation: bool|null,
 *     scream: bool|int|string|list<string>|null,
 *     bar: list<string|Nette\DI\Definitions\Statement>,
 *     blueScreen: list<callable(?\Throwable): ?array{tab: string, panel: string}>,
 *     editorMapping: array<string, string>|null,
 *     netteMailer: bool,
 * } $config
 */
class TracyExtension extends Nette\DI\CompilerExtension
{
	private const ErrorSeverityPattern = 'E_(?:ALL|PARSE|STRICT|RECOVERABLE_ERROR|(?:CORE|COMPILE)_(?:ERROR|WARNING)|(?:USER_)?(?:ERROR|WARNING|NOTICE|DEPRECATED))';


	public function __construct(
		private readonly bool $debugMode = false,
		private readonly bool $cliMode = false,
	) {
	}


	public function getConfigSchema(): Nette\Schema\Schema
	{
		$errorSeverity = Expect::string()->pattern(self::ErrorSeverityPattern);
		$errorSeverityExpr = Expect::string()->pattern('(' . self::ErrorSeverityPattern . '|[ &|~()])+');

		return Expect::structure([
			'email' => Expect::anyOf(Expect::email(), Expect::listOf('email'))->dynamic(),
			'fromEmail' => Expect::email()->dynamic(),
			'emailSnooze' => Expect::string()->dynamic(),
			'reportExpiration' => Expect::string()->dynamic(),
			'logSeverity' => Expect::anyOf(Expect::int(), $errorSeverityExpr, Expect::listOf($errorSeverity)),
			'editor' => Expect::anyOf(Expect::string(), false, null)->dynamic(),
			'browser' => Expect::string()->dynamic(),
			'errorTemplate' => Expect::string()->dynamic(),
			'strictMode' => Expect::anyOf(Expect::bool(), Expect::int(), $errorSeverityExpr, Expect::listOf($errorSeverity)),
			'showBar' => Expect::bool()->dynamic(),
			'maxLength' => Expect::int()->dynamic(),
			'maxDepth' => Expect::int()->dynamic(),
			'maxItems' => Expect::int()->dynamic(),
			'keysToHide' => Expect::array(null)->dynamic(),
			'dumpTheme' => Expect::string()->dynamic(),
			'showLocation' => Expect::bool()->dynamic(),
			'scream' => Expect::anyOf(Expect::bool(), Expect::int(), $errorSeverityExpr, Expect::listOf($errorSeverity)),
			'bar' => Expect::listOf('string|Nette\DI\Definitions\Statement'),
			'blueScreen' => Expect::listOf('callable'),
			'editorMapping' => Expect::arrayOf('string')->dynamic()->default(null),
			'netteMailer' => Expect::bool(true),
		]);
	}


	public function loadConfiguration(): void
	{
		$builder = $this->getContainerBuilder();

		$builder->addDefinition($this->prefix('logger'))
			->setType(Tracy\ILogger::class)
			->setCreator([Tracy\Debugger::class, 'getLogger']);

		$builder->addDefinition($this->prefix('blueScreen'))
			->setCreator([Tracy\Debugger::class, 'getBlueScreen']);

		$builder->addDefinition($this->prefix('bar'))
			->setCreator([Tracy\Debugger::class, 'getBar']);
	}


	public function afterCompile(Nette\PhpGenerator\ClassType $class): void
	{
		$config = $this->config;

		$initialize = $this->initialization ?? new Nette\PhpGenerator\Closure;
		$initialize->addBody('if (!Tracy\Debugger::isEnabled()) { return; }');

		$builder = $this->getContainerBuilder();

		$logger = $builder->getDefinition($this->prefix('logger'));
		$initialize->addBody($builder->formatPhp('$logger = ?;', [$logger]));
		if (
			!$logger instanceof Nette\DI\Definitions\ServiceDefinition
			|| $logger->getEntity() !== [Tracy\Debugger::class, 'getLogger']
		) {
			$initialize->addBody('Tracy\Debugger::setLogger($logger);');
		}

		$options = (array) $config;
		unset($options['bar'], $options['blueScreen'], $options['netteMailer']);

		foreach (['logSeverity', 'strictMode', 'scream'] as $key) {
			if (is_string($options[$key]) || is_array($options[$key])) {
				$options[$key] = $this->parseErrorSeverity($options[$key]);
			}
		}

		$special = [
			'keysToHide' => <<<'XX'
				$keysToHide = ?;
				array_push(Tracy\Debugger::$keysToHide, ...$keysToHide);
				array_push(Tracy\Debugger::getBlueScreen()->keysToHide, ...$keysToHide);
				XX,
			'fromEmail' => 'if ($logger instanceof Tracy\Logger) $logger->fromEmail = ?',
			'emailSnooze' => 'if ($logger instanceof Tracy\Logger) $logger->emailSnooze = ?',
			'reportExpiration' => 'if ($logger instanceof Tracy\Logger) $logger->reportExpiration = ?',
		];

		foreach ($options as $key => $value) {
			if ($key === 'editor' && $value === false) {
				$value = null; // 'editor: false' disables editor links
			} elseif ($value === null) {
				continue;
			}

			$initialize->addBody($builder->formatPhp(
				($special[$key] ?? 'Tracy\Debugger::$' . $key . ' = ?') . ';',
				Nette\DI\Helpers::filterArguments([$value]),
			));
		}

		if ($config->netteMailer && $builder->getByType(Nette\Mail\Mailer::class)) {
			$params = [];
			$params['fromEmail'] = $config->fromEmail;
			if (class_exists(Nette\Http\Request::class)) {
				$params['host'] = new Statement('$this->getByType(?, false)\?->getUrl()->getHost()', [Nette\Http\Request::class]);
			}

			$initialize->addBody($builder->formatPhp('if ($logger instanceof Tracy\Logger) $logger->mailer = ?;', [
				[new Statement(Tracy\Bridges\Nette\MailSender::class, $params), 'send'], // TODO: nette/di must be able to create closures
			]));
		}

		if ($this->debugMode) {
			foreach ($config->bar as $item) {
				if (is_string($item) && str_starts_with($item, '@')) {
					$item = new Statement(['@' . $builder::ThisContainer, 'getService'], [substr($item, 1)]);
				} elseif (is_string($item)) {
					$item = new Statement($item);
				}

				$initialize->addBody($builder->formatPhp(
					'$this->getService(?)->addPanel(?);',
					Nette\DI\Helpers::filterArguments([$this->prefix('bar'), $item]),
				));
			}

			if (
				!$this->cliMode
				&& Tracy\Debugger::getSessionStorage() instanceof Tracy\NativeSession
				&& ($name = $builder->getByType(Nette\Http\Session::class))
			) {
				$initialize->addBody('$this->getService(?)->start();', [$name]);
				$initialize->addBody('Tracy\Debugger::dispatch();');
			}
		}

		foreach ($config->blueScreen as $item) {
			$initialize->addBody($builder->formatPhp(
				'$this->getService(?)->addPanel(?);',
				Nette\DI\Helpers::filterArguments([$this->prefix('blueScreen'), $item]),
			));
		}

		if (empty($this->initialization)) {
			$class->getMethod('initialize')->addBody("($initialize)();");
		}

		if (($dir = Tracy\Debugger::$logDirectory) && !is_writable($dir)) {
			throw new Nette\InvalidStateException("Make directory '$dir' writable.");
		}
	}


	/**
	 * @param  string|string[]  $value
	 */
	private function parseErrorSeverity(string|array $value): int
	{
		$value = implode('|', (array) $value);
		$ini = @parse_ini_string('e = ' . $value); // @ may fail
		$res = (int) ($ini['e'] ?? 0);
		if (!$res) {
			throw new Nette\InvalidStateException("Syntax error in expression '$value'");
		}

		return $res;
	}
}
