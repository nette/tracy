<?php declare(strict_types=1);

/**
 * Test: a value stored under a sensitive key is not readable anywhere in BlueScreen, the log line and the e-mail
 */

use Nette\Mail\{Mailer, Message};
use Tester\Assert;
use Tracy\Bridges\Nette\MailSender;
use Tracy\{Debugger, Logger};

require __DIR__ . '/../bootstrap.php';


class CanaryException extends RuntimeException
{
	public string $detail = 'detail';
}


function canaryMessage(): string
{
	return 'Login failed for ' . $GLOBALS['canary']['post'] . ' (session ' . $GLOBALS['canary']['session'] . ')';
}


function canaryLogin(string $user, string $password, string ...$tokens): never
{
	$callback = static function () use ($password) {
		$length = strlen($password);
		return $length;
	};
	(function ($value, array $data, Closure $callback) {
		throw new CanaryException(canaryMessage());
	})($password, ['copy' => $tokens[1], 'json' => json_encode(['p' => $tokens[0]]), 'header' => $tokens[2]], $callback);
}


function randomSecret(): string
{
	return bin2hex(random_bytes(8));
}


/** @return list<string> */
function secretForms(string $value): array
{
	return array_values(array_unique([
		$value,
		urlencode($value),
		rawurlencode($value),
		htmlspecialchars($value),
		substr(json_encode($value), 1, -1),
	]));
}


/** @return array{string, string} */
function renderReport(Throwable $e, string $name, bool $productionMode): array
{
	$file = getTempDir() . "/$name-" . bin2hex(random_bytes(4)) . '.html'; // renderToFile() does not overwrite a file
	$orig = Debugger::$productionMode;
	Debugger::$productionMode = $productionMode;
	try {
		Debugger::getBlueScreen()->renderToFile($e, $file);
	} finally {
		Debugger::$productionMode = $orig;
	}

	return [file_get_contents($file), file_get_contents(substr($file, 0, -5) . '.md')];
}


$canary = [];
foreach (['get', 'post', 'postNested', 'cookie', 'bearer', 'authPw', 'env', 'session', 'constant'] as $name) {
	$canary[$name] = randomSecret();
}

$_GET = ['token' => $canary['get']];
$_POST = ['password' => $canary['post'], 'user' => ['password' => $canary['postNested']]];
$_COOKIE = ['api_token' => $canary['cookie']];
$_SESSION = ['user' => ['apiKey' => $canary['session']]];
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $canary['bearer'];
$_SERVER['PHP_AUTH_PW'] = $canary['authPw'];
$_SERVER['DB_PASSWORD'] = $canary['env'];
define('CANARY_DB_PASSWORD', $canary['constant']);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_HOST'] = 'example.com';
$_SERVER['QUERY_STRING'] = 'token=' . $canary['get'] . '&next=' . urlencode('/a?x=' . $canary['post']);
$_SERVER['REQUEST_URI'] = '/page?' . $_SERVER['QUERY_STRING'];
$_SERVER['HTTP_REFERER'] = 'http://example.com/?q=' . rawurlencode($canary['post']);
$_SERVER['HTTP_COOKIE'] = 'api_token=' . $canary['cookie'];


try {
	canaryLogin('john', $canary['post'], $canary['get'], $canary['cookie'], $canary['bearer']);
} catch (CanaryException $e) {
}


$outputs = [];
foreach ([false, true] as $production) {
	$mode = $production ? 'production' : 'development';
	[$outputs["HTML $mode"], $outputs["markdown $mode"]] = renderReport($e, "canary-$mode", $production);
}

$outputs['log line'] = Logger::formatLogLine($e);

$mailer = new class implements Mailer {
	public ?Message $mail = null;


	public function send(Message $mail): void
	{
		$this->mail = $mail;
	}
};
(new MailSender($mailer, 'tracy@example.com', 'example.com'))->send($e->getMessage(), 'admin@example.com');
$outputs['e-mail'] = $mailer->mail->getBody();


test('no secret is readable in any output', function () use ($canary, $outputs) {
	foreach ($outputs as $outputName => $output) {
		foreach ($canary as $name => $secret) {
			foreach (secretForms($secret) as $form) {
				Assert::false(str_contains($output, $form), "$name in $outputName");
			}
		}
	}
});


test('the outputs are not empty', function () use ($outputs) {
	foreach (['development', 'production'] as $mode) {
		Assert::contains('CanaryException', $outputs["HTML $mode"]);
		Assert::contains('CanaryException', $outputs["markdown $mode"]);
		Assert::contains('canaryLogin', $outputs["markdown $mode"]);
		Assert::contains('***** (string)', $outputs["HTML $mode"]);
		Assert::contains('\*\*\*\*\*', $outputs["markdown $mode"]);
		if (PHP_SAPI !== 'cli') {
			Assert::contains('<th>REQUEST_URI</th>', $outputs["HTML $mode"]);
		}
	}

	Assert::contains('CanaryException', $outputs['log line']);
});
