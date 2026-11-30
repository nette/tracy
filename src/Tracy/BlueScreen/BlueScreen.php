<?php declare(strict_types=1);

/**
 * This file is part of the Tracy (https://tracy.nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Tracy;

use function count, function_exists, in_array, is_array, is_string, strlen;
use const INFO_CONFIGURATION, INFO_MODULES, PHP_VERSION_ID;


/**
 * Renders a beautiful error/exception page with syntax-highlighted stack trace.
 */
class BlueScreen
{
	/** @internal items of $_SERVER holding a URL or a query string */
	public const UrlVariables = ['REQUEST_URI', 'QUERY_STRING', 'REDIRECT_URL', 'REDIRECT_QUERY_STRING', 'HTTP_REFERER'];

	private const MaxMessageLength = 2000;
	private const MaxJsonBodyLength = 10_000;

	/** @var string[] */
	public array $info = [];

	/**
	 * @var string[]
	 * @deprecated use Debugger::$transparentPaths instead
	 */
	public array $collapsePaths = [];

	public int $maxDepth = 5;
	public int $maxLength = 150;
	public int $maxItems = 100;

	/** @var ?(callable(string $key, mixed $value, ?string $class): bool)  callable returning true for sensitive data */
	public $scrubber;

	/** @var string[] */
	public array $keysToHide = [
		...Redactor::DefaultKeys,
		self::class . '::$snapshot',
		'Exception::$trace', 'Error::$trace', // arguments are shown in the call stack, where they are hidden by name
	];

	public bool $showEnvironment = true;

	/** @internal hides also the session cookie and cookie headers, bound to Debugger::$productionMode */
	public ?bool $productionMode = false;

	/** @var array<\Closure(?\Throwable): ?array{tab: string, panel: string, agent?: string, bottom?: bool, collapsed?: bool}> */
	private array $panels = [];

	/** @var array<\Closure(\Throwable): ?array{link: string, label: string}> */
	private array $actions = [];

	/** @var array<\Closure(string, ?string): ?string> */
	private array $fileGenerators = [];

	/** @var array{0?: Dumper\Value[], 1?: mixed[]} */
	private array $snapshot = [];

	/** hides the values collected for the report being (or last) rendered */
	private ?Redactor $redactor = null;

	/** @var \WeakMap<\Fiber|\Generator, true> */
	private \WeakMap $fibers;


	public function __construct()
	{
		$this->fileGenerators[] = self::generateNewPhpFileContents(...);
		$this->fibers = new \WeakMap;
	}


	/**
	 * Add custom panel. The callback is invoked with each exception in the chain and once with null
	 * for panels rendered below the call stack.
	 * @param  callable(?\Throwable): ?array{tab: string, panel: string, agent?: string, bottom?: bool, collapsed?: bool}  $panel
	 */
	public function addPanel(callable $panel): static
	{
		$panel = $panel(...);
		if (!in_array($panel, $this->panels, true)) {
			$this->panels[] = $panel;
		}

		return $this;
	}


	/**
	 * Add action.
	 * @param  callable(\Throwable): ?array{link: string, label: string}  $action
	 */
	public function addAction(callable $action): static
	{
		$this->actions[] = $action(...);
		return $this;
	}


	/**
	 * Add new file generator.
	 * @param  callable(string, ?string): ?string  $generator
	 */
	public function addFileGenerator(callable $generator): static
	{
		$this->fileGenerators[] = $generator(...);
		return $this;
	}


	public function addFiber(\Fiber|\Generator $fiber): static
	{
		$this->fibers[$fiber] = true;
		return $this;
	}


	/**
	 * Renders blue screen.
	 */
	public function render(\Throwable $exception): void
	{
		if (!headers_sent()) {
			header('Content-Type: text/html; charset=UTF-8');
		}

		$params = $this->prepareParams($exception);
		$params['markdown'] = $this->renderMarkdown($params);
		[$params['css'], $params['documentCss'], $params['js']] = $this->prepareAssets();
		$this->renderTemplate(__DIR__ . '/dist/page.phtml', $params);
	}


	/**
	 * Captures blue screen as plain text (markdown).
	 * @param  ?array{file: string, line: int}  $logLocation
	 */
	public function renderAgent(\Throwable $exception, ?array $logLocation = null): string
	{
		return $this->renderMarkdown($this->prepareParams($exception, toScreen: false, logLocation: $logLocation));
	}


	/** @internal */
	public function renderToAjax(\Throwable $exception, DeferredContent $defer): void
	{
		$params = $this->prepareParams($exception);
		$params['markdown'] = $this->renderMarkdown($params);
		$defer->addSetup(
			'Tracy.BlueScreen.loadAjax',
			Helpers::capture(fn() => $this->renderTemplate(__DIR__ . '/dist/content.phtml', $params)),
		);
		if (Helpers::isAgent()) {
			$defer->addSetup('console.error', $params['markdown']);
		}
	}


	/**
	 * Renders blue screen to file (if file exists, it will not be overwritten).
	 * @param  ?array{file: string, line: int}  $logLocation  location from which Debugger::log() was called
	 */
	public function renderToFile(\Throwable $exception, string $file, ?array $logLocation = null): bool
	{
		if (!$handle = @fopen($file, 'x')) { // @ file may already exist
			return false;
		}

		ob_start(); // double buffer prevents sending HTTP headers in some PHP
		ob_start(function ($buffer) use ($handle) {
			fwrite($handle, $buffer);
			return '';
		}, 4096);
		try {
			$params = $this->prepareParams($exception, toScreen: false, logLocation: $logLocation);
			[$params['css'], $params['documentCss'], $params['js']] = $this->prepareAssets();
			$this->renderTemplate(__DIR__ . '/dist/page.phtml', $params);
		} catch (\Throwable $e) {
			ob_end_clean();
			ob_end_clean();
			fclose($handle);
			@unlink($file); // @ file may have been deleted meanwhile
			throw $e;
		}

		ob_end_flush();
		ob_end_clean();
		fclose($handle);

		file_put_contents(substr($file, 0, -5) . '.md', $this->renderMarkdown($params));
		return true;
	}


	/**
	 * Collects the template variables of one rendering; the panels are called here, once per exception.
	 * @param  ?array{file: string, line: int}  $logLocation
	 * @return array<string, mixed>
	 */
	private function prepareParams(\Throwable $exception, bool $toScreen = true, ?array $logLocation = null): array
	{
		$lastError = $exception instanceof \ErrorException || $exception instanceof \Error
			? null
			: error_get_last();
		$headersSent = headers_sent($headersFile, $headersLine);
		[$generators, $fibers] = $this->findGeneratorsAndFibers($exception);
		$redactor = $this->redactor = $this->createRedactor();
		if ($lastError) {
			$lastError['message'] = $redactor->hideValues($lastError['message']);
		}

		$httpHeaders = self::getHttpHeaders();
		foreach ($httpHeaders as $name => $value) {
			if (strcasecmp($name, 'Referer') === 0) {
				$httpHeaders[$name] = $redactor->hideQuery($value);
			}
		}

		$this->snapshot = [];
		$exceptionPanels = new \SplObjectStorage;
		foreach (Helpers::getExceptionChain($exception) as $ex) {
			$exceptionPanels[$ex] = $this->renderPanels($ex);
		}

		return [
			'blueScreen' => $this,
			'exception' => $exception,
			'toScreen' => $toScreen,
			'logLocation' => $logLocation,
			'lastError' => $lastError,
			'headersSent' => $headersSent,
			'headersFile' => $headersFile,
			'headersLine' => $headersLine,
			'httpHeaders' => $httpHeaders,
			'jsonBody' => self::getJsonBody(),
			'generators' => $generators,
			'fibers' => $fibers,
			'exceptionPanels' => $exceptionPanels,
			'panels' => $this->renderPanels(null),
			'obStatus' => Debugger::$obStatus,
			'showEnvironment' => $this->showEnvironment && !str_contains($exception->getMessage(), 'Allowed memory size'),
			'info' => array_filter($this->info),
			'redactor' => $redactor,
			'source' => $this->getSource(),
			'dump' => $this->getDumper(),
			'agentDump' => $this->getAgentDumper(),
			'nonce' => $toScreen ? Helpers::getNonce() : null,
			'actions' => $toScreen ? $this->renderActions($exception) : [],
		];
	}


	/**
	 * Renders an HTML template; the dumps of the panels and the template share the snapshot.
	 * @param  array<string, mixed>  $params
	 */
	private function renderTemplate(string $template, array $params): void
	{
		extract($params);
		$snapshot = &$this->snapshot[0];
		require $template;
		$this->snapshot = [];
	}


	/** @param  array<string, mixed>  $params */
	private function renderMarkdown(array $params): string
	{
		return Helpers::capture(function () use ($params): void {
			extract($params);
			require __DIR__ . '/dist/agent.phtml';
		});
	}


	/** @return array{string, string, string}  minified CSS, document CSS and JS for the standalone error page */
	private function prepareAssets(): array
	{
		// the <style> serves the document until bluescreen.js moves it into the shadow root;
		// layers order Tracy's own sheets, custom CSS stays unlayered
		$css = [
			'@layer tracy-base, tracy-components;@layer tracy-base{',
			...array_map(file_get_contents(...), [
				__DIR__ . '/../assets/reset.css',
				__DIR__ . '/../assets/toggle.css',
				__DIR__ . '/../assets/table-sort.css',
				__DIR__ . '/../assets/tabs.css',
				__DIR__ . '/../Dumper/assets/dumper.css',
			]),
			'}@layer tracy-components{',
			file_get_contents(__DIR__ . '/assets/bluescreen.css'),
			'}',
			...array_map(file_get_contents(...), Debugger::$customCssFiles),
		];
		$documentCss = (string) file_get_contents(__DIR__ . '/assets/document.css');

		$js = array_map(fn($file) => '(function(){' . file_get_contents($file) . '})();', [
			__DIR__ . '/../assets/helpers.js',
			__DIR__ . '/../assets/toggle.js',
			__DIR__ . '/../assets/table-sort.js',
			__DIR__ . '/../assets/tabs.js',
			__DIR__ . '/../Dumper/assets/dumper.js',
			__DIR__ . '/assets/bluescreen.js',
		]);

		return [Helpers::minifyCss(implode('', $css)), Helpers::minifyCss($documentCss), Helpers::minifyJs(implode('', $js))];
	}


	/**
	 * @return list<\stdClass>
	 */
	private function renderPanels(?\Throwable $ex): array
	{
		$redactor = $this->getRedactor();
		$obLevel = ob_get_level();
		$res = [];
		foreach ($this->panels as $callback) {
			try {
				$panel = $callback($ex);
				if (empty($panel['tab']) || empty($panel['panel'])) {
					continue;
				}
			} catch (\Throwable $e) {
				while (ob_get_level() > $obLevel) { // restore ob-level if broken
					ob_end_clean();
				}

				is_callable($callback, true, $name);
				$panel = [
					'tab' => "Error in panel $name",
					'panel' => nl2br(Helpers::escapeHtml($e)),
					'agent' => Helpers::escapeMd(get_debug_type($e) . ': ' . $e->getMessage() . "\nin " . $e->getFile() . ':' . $e->getLine()),
				];
			}

			$res[] = (object) array_map(fn($v) => is_string($v) ? $redactor->hideValues($v) : $v, $panel);
		}

		return $res;
	}


	/**
	 * @return list<array{link: string, label: string, external?: bool}>
	 */
	private function renderActions(\Throwable $ex): array
	{
		$actions = [];
		foreach ($this->actions as $callback) {
			$action = $callback($ex);
			if (!empty($action['link']) && !empty($action['label'])) {
				$actions[] = $action;
			}
		}

		if (
			property_exists($ex, 'tracyAction')
			&& !empty($ex->tracyAction['link'])
			&& !empty($ex->tracyAction['label'])
		) {
			$actions[] = $ex->tracyAction;
		}

		if (preg_match('# ([\'"])(\w{3,}(?:\\\\\w{2,})+)\1#i', $ex->getMessage(), $m)) {
			$class = $m[2];
			if (
				!class_exists($class, false) && !interface_exists($class, autoload: false) && !trait_exists($class, autoload: false)
				&& ($file = Helpers::guessClassFile($class)) && !@is_file($file) // @ - may trigger error
			) {
				[$content, $line] = $this->generateNewFileContents($file, $class);
				$actions[] = [
					'link' => Helpers::editorUri($file, $line, 'create', '', $content),
					'label' => 'create class',
				];
			}
		}

		if (preg_match('# ([\'"])((?:/|[a-z]:[/\\\])\w[^\'"]+\.\w{2,5})\1#i', $ex->getMessage(), $m)) {
			$file = $m[2];
			if (@is_file($file)) { // @ - may trigger error
				$label = 'open';
				$content = '';
				$line = 1;
			} else {
				$label = 'create';
				[$content, $line] = $this->generateNewFileContents($file);
			}

			$actions[] = [
				'link' => Helpers::editorUri($file, $line, $label, '', $content),
				'label' => $label . ' file',
			];
		}

		$query = ($ex instanceof \ErrorException ? '' : get_debug_type($ex) . ' ')
			. preg_replace('#\'.*\'|".*"#Us', '', $ex->getMessage());
		$actions[] = [
			'link' => 'https://www.google.com/search?sourceid=tracy&q='
				. urlencode($this->getRedactor()->hideValues($query)),
			'label' => 'search',
			'external' => true,
		];

		if (
			$ex instanceof \ErrorException
			&& !empty($ex->skippable)
			&& preg_match('#^https?://#', $source = Helpers::getSource())
		) {
			$actions[] = [
				'link' => $source . (strpos($source, '?') ? '&' : '?') . '_tracy_skip_error',
				'label' => 'skip error',
			];
		}

		return $actions;
	}


	/** @internal */
	public static function getExceptionTitle(\Throwable $exception): string
	{
		return $exception instanceof \ErrorException
			? Helpers::errorTypeToString($exception->getSeverity())
			: get_debug_type($exception);
	}


	/**
	 * Returns syntax highlighted snippet from a file, or null if the file cannot be read.
	 */
	public static function highlightFile(
		string $file,
		int $line,
		int $lines = 15,
		bool $php = true,
		int $column = 0,
	): ?string
	{
		$source = @file_get_contents($file); // @ file may not exist
		if ($source === false) {
			return null;
		}

		$source = $php
			? CodeHighlighter::highlightPhp($source, $line, $column)
			: '<pre class=tracy-code><div>'
				. CodeHighlighter::highlightLine(htmlspecialchars($source, ENT_IGNORE, 'UTF-8'), $line, $column)
				. '</div></pre>';

		if ($editor = Helpers::editorUri($file, $line)) {
			$source = substr_replace(
				$source,
				' title="Ctrl-Click to open in editor" data-tracy-href="' . Helpers::escapeHtml($editor) . '"',
				4,
				0,
			);
		}

		return $source;
	}


	/**
	 * Returns syntax highlighted PHP source code with the given line emphasized.
	 */
	public static function highlightPhp(string $source, int $line, int $lines = 15, int $column = 0): string
	{
		return CodeHighlighter::highlightPhp($source, $line, $column);
	}


	/**
	 * Returns highlighted line in already-tokenized HTML code.
	 */
	public static function highlightLine(string $html, int $line, int $lines = 15, int $column = 0): string
	{
		return CodeHighlighter::highlightLine($html, $line, $column);
	}


	/**
	 * Should a file be collapsed in stack trace?
	 * @deprecated use Helpers::countTransparentFrames()
	 * @internal
	 */
	public function isCollapsed(string $file): bool
	{
		return Helpers::countTransparentFrames([['file' => $file]], [...$this->collapsePaths, ...Debugger::$transparentPaths]) > 0;
	}


	/**
	 * Returns the exception's stack trace with Tracy-internal handler frames stripped, together with the
	 * index of the frame that should be expanded by default (or null).
	 * Strips top frames belonging to DevelopmentStrategy/ProductionStrategy and Debugger error/shutdown handlers.
	 * @return array{list<array{file?: string, line?: int, class?: string, type?: string, function: string, args?: array<mixed>}>, ?int}
	 * @internal
	 */
	public function prepareStack(\Throwable $ex): array
	{
		$stack = $ex->getTrace();
		while (
			$stack
			&& (
				in_array($stack[0]['class'] ?? null, [DevelopmentStrategy::class, ProductionStrategy::class], true)
				|| (($stack[0]['class'] ?? null) === Debugger::class
					&& in_array($stack[0]['function'], ['shutdownHandler', 'errorHandler'], true))
			)
		) {
			array_shift($stack);
		}

		$expanded = null;
		if (
			!$ex instanceof \ErrorException
			|| in_array($ex->getSeverity(), [E_USER_NOTICE, E_USER_WARNING, E_USER_DEPRECATED], true)
		) {
			$n = Helpers::countTransparentFrames(
				[['file' => $ex->getFile(), 'line' => $ex->getLine()], ...$stack],
				[...$this->collapsePaths, ...Debugger::$transparentPaths],
			);
			$expanded = $n > 0 && $n <= count($stack) ? $n - 1 : null;
		}

		return [$stack, $expanded];
	}


	/**
	 * @return \Closure(mixed, int|string): string
	 * @internal
	 */
	public function getDumper(): \Closure
	{
		$redactor = $this->getRedactor();
		return fn($v, $k = null): string => Dumper::toHtml($v, [
			Dumper::DEPTH => $this->maxDepth,
			Dumper::TRUNCATE => $this->maxLength,
			Dumper::ITEMS => $this->maxItems,
			Dumper::SNAPSHOT => &$this->snapshot,
			Dumper::LOCATION => Dumper::LOCATION_CLASS,
			'redactor' => $redactor,
		], $k);
	}


	/**
	 * @return \Closure(mixed, int|string): string
	 * @internal
	 */
	public function getAgentDumper(): \Closure
	{
		$redactor = $this->getRedactor();
		return fn($v, $k = null): string => Dumper::toText($v, [
			Dumper::DEPTH => 3,
			Dumper::TRUNCATE => $this->maxLength,
			Dumper::ITEMS => $this->maxItems,
			'redactor' => $redactor,
		], $k);
	}


	/**
	 * Returns Helpers::getSource() with sensitive query parameters and collected values hidden.
	 * @internal
	 */
	public function getSource(?Redactor $redactor = null): string
	{
		$redactor ??= $this->getRedactor();
		$source = Helpers::getSource();
		return $redactor->hideValues(Helpers::isCli() ? $source : $redactor->hideQuery($source));
	}


	/**
	 * Creates the redactor of one report, holding the values found under sensitive keys of the request data.
	 * @internal
	 */
	public function createRedactor(): Redactor
	{
		$redactor = new Redactor($this->getKeysToHide(), $this->scrubber);
		$redactor->collectValues($_GET, $_POST, self::getJsonBody() ?? [], $_COOKIE, $_SERVER, self::getHttpHeaders(), $_SESSION ?? []);
		return $redactor;
	}


	/**
	 * Returns keysToHide, in production mode with the session cookie and the cookie headers.
	 * @return string[]
	 */
	private function getKeysToHide(): array
	{
		return $this->productionMode
			? [...$this->keysToHide, 'cookie', 'set-cookie', 'http_cookie', session_name()]
			: $this->keysToHide;
	}


	/**
	 * Returns the redactor of the report being (or last) rendered, or a new one.
	 */
	private function getRedactor(): Redactor
	{
		return $this->redactor ?? $this->createRedactor();
	}


	/** @return array<string, string> */
	private static function getHttpHeaders(): array
	{
		if (function_exists('apache_request_headers')) {
			return apache_request_headers();
		}

		$headers = array_filter($_SERVER, fn($k) => str_starts_with($k, 'HTTP_'), ARRAY_FILTER_USE_KEY);
		return array_combine(
			array_map(fn($k) => strtolower(strtr(substr($k, 5), '_', '-')), array_keys($headers)),
			$headers,
		);
	}


	public function formatMessage(\Throwable $exception): string
	{
		$msg = trim($this->getRedactor()->hideValues($exception->getMessage()));
		$msg = Helpers::encodeString($msg, self::MaxMessageLength, showWhitespaces: false);

		// highlight 'string'
		$msg = preg_replace(
			'#\'\S(?:[^\']|\\\\\')*\S\'|"\S(?:[^"]|\\\")*\S"#',
			'<i>$0</i>',
			$msg,
		);

		// clickable class & methods
		$msg = preg_replace_callback(
			'#(\w+\\\[\w\\\]+\w)(?:::(\w+))?#',
			function ($m) {
				$classLike = class_exists($m[1], false) || interface_exists($m[1], autoload: false) || trait_exists($m[1], autoload: false);
				if ($classLike && isset($m[2]) && method_exists($m[1], $m[2])) {
					$r = new \ReflectionMethod($m[1], $m[2]);
				} elseif ($classLike) {
					$r = new \ReflectionClass($m[1]);
				}

				if (empty($r) || !$r->getFileName()) {
					return $m[0];
				}

				return '<a href="'
					. Helpers::escapeHtml(Helpers::editorUri($r->getFileName(), $r->getStartLine() ?: null))
					. '" class="tracy-editor">'
					. $m[0]
					. '</a>';
			},
			$msg,
		);

		// clickable file name
		$msg = preg_replace_callback(
			'#([\w\\\/.:-]+\.(?:php|phpt|phtml|latte|neon))(?|:(\d+)| on line (\d+))?#',
			fn($m) => @is_file($m[1]) // @ - may trigger error
				? '<a href="'
					. Helpers::escapeHtml(Helpers::editorUri($m[1], isset($m[2]) ? (int) $m[2] : null))
					. '" class="tracy-editor">'
					. $m[0]
					. '</a>'
				: $m[0],
			$msg,
		);

		return $msg;
	}


	private function renderPhpInfo(): void
	{
		ob_start();
		@phpinfo(INFO_LICENSE); // @ phpinfo may be disabled
		$license = ob_get_clean();
		ob_start();
		@phpinfo(INFO_CONFIGURATION | INFO_MODULES); // @ phpinfo may be disabled
		$info = ob_get_clean();

		if (!str_contains($license, '<body')) {
			echo '<pre class="tracy-dump tracy-light">', Helpers::escapeHtml($info), '</pre>';
		} else {
			$info = str_replace('<table', '<table class="tracy-sortable"', $info);
			echo preg_replace('#^.+<body>|</body>.+\z|<hr />|<h1>Configuration</h1>#s', '', $info);
		}
	}


	/** @return array{string, int} */
	private function generateNewFileContents(string $file, ?string $class = null): array
	{
		foreach (array_reverse($this->fileGenerators) as $generator) {
			$content = $generator($file, $class);
			if ($content !== null) {
				$line = 1;
				$pos = strpos($content, '$END$');
				if ($pos !== false) {
					$content = substr_replace($content, '', $pos, 5);
					$line = substr_count($content, "\n", 0, $pos) + 1;
				}

				return [$content, $line];
			}
		}

		return ['', 1];
	}


	private static function generateNewPhpFileContents(string $file, ?string $class = null): ?string
	{
		if (!str_ends_with($file, '.php')) {
			return null;
		}

		$res = "<?php\n\ndeclare(strict_types=1);\n\n";
		if (!$class) {
			return $res . '$END$';
		}

		if ($pos = strrpos($class, '\\')) {
			$res .= 'namespace ' . substr($class, 0, $pos) . ";\n\n";
			$class = substr($class, $pos + 1);
		}

		return $res . "class $class\n{\n\$END\$\n}\n";
	}


	/** @return array{array<int, \Generator>, array<int, \Fiber>} */
	private function findGeneratorsAndFibers(object $object): array
	{
		$generators = $fibers = [];
		$add = function ($obj) use (&$generators, &$fibers) {
			if ($obj instanceof \Generator) {
				try {
					$ref = new \ReflectionGenerator($obj);
					// Before PHP 8.4 the ReflectionGenerator cannot be constructed from closed generator.
					// Since PHP 8.4 it can, but getTrace throws ReflectionException.
					if (PHP_VERSION_ID >= 80400 && $ref->isClosed()) {
						return;
					}
					$generators[spl_object_id($obj)] = $obj;
				} catch (\ReflectionException) {
				}
			} elseif ($obj instanceof \Fiber && $obj->isStarted() && !$obj->isTerminated()) {
				$fibers[spl_object_id($obj)] = $obj;
			}
		};

		foreach ($this->fibers as $k => $v) {
			$add($k);
		}

		Helpers::traverseValue($object, $add);
		return [$generators, $fibers];
	}


	/**
	 * Returns the request body decoded if it is a JSON object or array of at most MaxJsonBodyLength bytes.
	 * @return ?array<mixed>
	 */
	private static function getJsonBody(): ?array
	{
		$body = (string) file_get_contents('php://input', length: self::MaxJsonBodyLength + 1);
		$data = strlen($body) <= self::MaxJsonBodyLength ? json_decode($body, true) : null;
		return is_array($data) ? $data : null;
	}
}
