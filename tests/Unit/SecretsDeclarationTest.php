<?php namespace Tests\Unit;

use Hampel\SparkPostMail\Listener;
use Tests\TestCase;

/**
 * The declaration answered to Hampel/AdminApi goes stale silently when an option is renamed or
 * added, so it is checked against `_output/options/` here. Neither test needs the Admin API
 * installed, and none of them needs a real credential.
 */
class SecretsDeclarationTest extends TestCase
{
	/**
	 * Declared secrets that are NOT members of an option this add-on owns, with the reason.
	 *
	 * There is no sparkpostmailApiKey: the key lives as an extra member inside XenForo's own
	 * emailTransport option, so there is no file under _output/options/ to check it against.
	 */
	private const FOREIGN_OPTIONS = [
		'emailTransport.apiKey' => 'a member this add-on adds to core\'s emailTransport option',
	];

	/** Options or members reading like a credential that are not one, each with its reason. */
	private const NOT_SECRETS = [];

	private const CREDENTIAL = '/key|token|secret|password|webhook/i';

	public function test_it_declares_this_add_on_only(): void
	{
		$this->assertSame(['Hampel/SparkPostMail'], array_keys($this->declarations()));
	}

	public function test_every_declared_secret_is_an_option_this_add_on_has_or_a_named_exception(): void
	{
		$problems = [];

		foreach ($this->declared()['options'] AS $path)
		{
			if (isset(self::FOREIGN_OPTIONS[$path]))
			{
				continue;
			}

			$parts = explode('.', $path);
			$file = $this->addOnRoot() . "/_output/options/{$parts[0]}.json";

			if (!is_file($file))
			{
				$problems[] = "{$path}: no such option, and not in FOREIGN_OPTIONS";
				continue;
			}

			$members = $this->subOptions($file);

			if (isset($parts[1]) && !in_array($parts[1], $members, true)
				&& !in_array('*', $members, true))
			{
				$problems[] = "{$path}: not a member of {$parts[0]}";
			}
		}

		$this->assertSame([], $problems);
	}

	/**
	 * The credential sweep below walks this add-on's own options, so it is structurally blind to
	 * a secret living in somebody else's - which is the only kind this add-on has. Measured:
	 * with this test absent, removing `emailTransport.apiKey` from the declaration failed
	 * nothing at all. Every foreign secret named above must therefore be asserted directly.
	 */
	public function test_every_foreign_secret_is_still_declared(): void
	{
		$this->assertSame(
			[],
			array_values(array_diff(array_keys(self::FOREIGN_OPTIONS), $this->declared()['options'])),
			'a secret named in FOREIGN_OPTIONS is no longer declared'
		);
	}

	public function test_an_option_or_member_that_reads_like_a_credential_is_declared_or_decided(): void
	{
		$decided = array_merge(self::NOT_SECRETS, $this->declared()['options']);

		$undecided = [];

		foreach ($this->optionIds() AS $optionId)
		{
			if (!in_array($optionId, $decided, true) && preg_match(self::CREDENTIAL, $optionId))
			{
				$undecided[] = $optionId;
			}

			$file = $this->addOnRoot() . "/_output/options/{$optionId}.json";

			foreach ($this->subOptions($file) AS $member)
			{
				$path = "{$optionId}.{$member}";

				if (preg_match(self::CREDENTIAL, $member) && !in_array($path, $decided, true))
				{
					$undecided[] = $path;
				}
			}
		}

		$this->assertSame([], $undecided, 'declare each as a secret, or add it to NOT_SECRETS');
	}

	/**
	 * A claimed config.php key has to be one the add-on actually reads, or it claims nothing and
	 * the real key stays unreportable. Checked against the source rather than by setting a value,
	 * because this add-on reads the key through $app->config() at a container seam rather than
	 * through a static getter of its own.
	 */
	public function test_every_claimed_config_key_is_one_the_add_on_reads(): void
	{
		$source = '';

		// One glob per depth rather than GLOB_BRACE, which musl does not define - so on an Alpine
		// PHP, the sandbox image among them, the constant is an Error.
		foreach (['/*.php', '/*/*.php', '/*/*/*.php'] AS $pattern)
		{
			foreach (glob($this->addOnRoot() . $pattern) ?: [] AS $file)
			{
				$source .= file_get_contents($file);
			}
		}

		$unread = [];

		foreach (array_keys($this->declared()['config']) AS $key)
		{
			if (!str_contains($source, "config('{$key}')"))
			{
				$unread[] = $key;
			}
		}

		$this->assertSame([], $unread, 'a claimed config.php key this add-on never reads');
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function declarations(): array
	{
		$declarations = [];
		Listener::adminApiRedaction($declarations);

		return $declarations;
	}

	/**
	 * @return array{options: list<string>, config: array<string, mixed>}
	 */
	private function declared(): array
	{
		$declared = $this->declarations()['Hampel/SparkPostMail'] + ['options' => [], 'config' => []];

		$options = $declared['options'];
		$config = $declared['config'];
		$this->assertIsArray($options);
		$this->assertIsArray($config);

		$paths = array_values(array_filter($options, 'is_string'));
		$this->assertCount(count($options), $paths, 'every declared option path is a string');

		$keyed = [];
		foreach ($config AS $key => $value)
		{
			$keyed[(string) $key] = $value;
		}

		return ['options' => $paths, 'config' => $keyed];
	}

	/**
	 * The members an option file declares, as the exported JSON lists them.
	 *
	 * @return list<string>
	 */
	private function subOptions(string $file): array
	{
		$option = json_decode($this->readFile($file), true);
		$this->assertIsArray($option, "{$file} is not a JSON object");

		$members = $option['sub_options'] ?? [];
		$this->assertIsArray($members);

		return array_values(array_filter($members, 'is_string'));
	}

	/**
	 * @return list<string>
	 */
	private function optionIds(): array
	{
		$ids = [];

		foreach (glob($this->addOnRoot() . '/_output/options/*.json') ?: [] AS $file)
		{
			if (basename($file) != '_metadata.json')
			{
				$ids[] = basename($file, '.json');
			}
		}

		return $ids;
	}

	private function addOnRoot(): string
	{
		return dirname(__DIR__, 2);
	}
}
