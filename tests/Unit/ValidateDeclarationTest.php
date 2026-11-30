<?php

namespace Tests\Unit;

use Hampel\SparkPostMail\Check\HealthCheck;
use Hampel\SparkPostMail\Listener;
use Tests\TestCase;

/**
 * The checks declared to the Admin API go stale silently: a check added to HealthCheck says
 * nothing about the declaration, it simply never runs over the API, and a declared method that is
 * gone fails every API call. These are the assertions that make the suite notice.
 *
 * Nothing here needs the Admin API installed. The declaration is an array, and the event it
 * answers is never fired on a forum that does not define it, so the contract the Admin API
 * enforces is asserted here rather than borrowed from it.
 */
class ValidateDeclarationTest extends TestCase
{
	/** The one check that leaves the machine, and so the one not safe to run over the API. */
	protected const NOT_API = ['credentials'];

	/**
	 * @return array<string, array<string, mixed>>
	 */
	/**
	 * @return array<string, mixed>
	 */
	protected function validators(): array
	{
		$validators = [];
		Listener::adminApiValidate($validators);

		return $validators;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	protected function declared(): array
	{
		$checks = [];

		foreach ($this->digArray($this->validators(), 'Hampel/SparkPostMail', 'checks') AS $id => $check)
		{
			$this->assertIsArray($check);

			$keyed = [];
			foreach ($check AS $key => $value)
			{
				$keyed[(string) $key] = $value;
			}

			$checks[(string) $id] = $keyed;
		}

		return $checks;
	}

	/**
	 * @return string[] The public methods HealthCheck declares itself, constructor aside
	 */
	protected function checkMethods(): array
	{
		$methods = array_filter(
			(new \ReflectionClass(HealthCheck::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
			fn (\ReflectionMethod $m) => $m->class === HealthCheck::class && !$m->isConstructor()
		);

		return array_column($methods, 'name');
	}

	public function test_it_declares_checks_for_this_add_on_and_nothing_else(): void
	{
		$validators = $this->validators();

		$this->assertSame(['Hampel/SparkPostMail'], array_keys($validators));
		$this->assertSame(HealthCheck::class, $this->dig($validators, 'Hampel/SparkPostMail', 'class'));
	}

	public function test_every_check_is_declared_and_every_declaration_is_a_check(): void
	{
		$this->assertEqualsCanonicalizing($this->checkMethods(), array_column($this->declared(), 'method'));
	}

	/**
	 * The command is the other caller, and a check it does not render is one the API reports and
	 * nobody at a shell sees. Read from the source because the calls are callables, not names.
	 */
	public function test_the_validate_command_renders_every_check(): void
	{
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/Cli/Command/Validate.php');

		foreach ($this->checkMethods() AS $method)
		{
			$this->assertStringContainsString("[\$checks, '$method']", $source, "sparkpost:validate does not render $method()");
		}
	}

	/**
	 * The Admin API refuses an id or a label outside these, and counts the label in bytes. Every
	 * check but the live call is marked safe, and the live call must not be.
	 */
	public function test_every_declared_check_meets_the_admin_api_contract(): void
	{
		foreach ($this->declared() AS $id => $check)
		{
			$this->assertMatchesRegularExpression('/^[a-z0-9_]{1,50}$/', (string) $id);
			$this->assertIsString($check['label']);
			$this->assertNotSame('', $check['label']);
			$this->assertLessThanOrEqual(100, strlen($check['label']), "label of $id, in bytes as the Admin API counts it");

			in_array($id, self::NOT_API, true)
				? $this->assertFalse($check['api'] ?? false, "$id calls SparkPost and must not run over the API")
				: $this->assertTrue($check['api'] ?? false, "$id is not marked safe to run over the API");
		}
	}

	/**
	 * What the Admin API reads from a row is its outcome, so anything but a list of three strings
	 * with a known outcome would count wrongly there and render wrongly here. Runs every API-safe
	 * check against this forum, in both transport states, since half of them branch on it.
	 */
	public function test_every_api_check_returns_rows_of_outcome_label_and_detail(): void
	{
		$outcomes = [HealthCheck::OK, HealthCheck::WARN, HealthCheck::FAIL, HealthCheck::SKIP];

		foreach ([false, true] AS $enabled)
		{
			$this->setOptions(['emailTransport' => [
				'emailTransport' => $enabled ? 'sparkpost' : 'smtp',
				'apiKey' => $enabled ? 'test-key' : '',
				'testMode' => false,
				'clickTracking' => false,
				'openTracking' => false,
			]]);

			$checks = new HealthCheck(\XF::app());

			foreach ($this->declared() AS $id => $check)
			{
				if (empty($check['api']))
				{
					continue;
				}

				$method = $check['method'];
				$this->assertIsString($method);
				$rows = $checks->$method();
				$this->assertIsArray($rows, "$method() did not return an array");

				$this->assertNotEmpty($rows, "$method() returned no rows");
				$this->assertTrue(array_is_list($rows), "$method() did not return a list");

				foreach ($rows AS $row)
				{
					$this->assertIsArray($row, $method);
					$this->assertTrue(array_is_list($row) && count($row) === 3, "$method() returned a malformed row");
					$this->assertContains($row[0], $outcomes, $method);
					$this->assertIsString($row[1], $method);
					$this->assertIsString($row[2], $method);
				}
			}
		}
	}
}
