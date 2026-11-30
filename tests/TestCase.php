<?php namespace Tests;

use Hampel\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /*
     * Set $rootDir to '../../../..' if you use a vendor in your addon id (ie <Vendor/AddonId>)
     * Otherwise, set this to '../../..' for no vendor
     *
     * No trailing slash!
     */
    protected $rootDir = '../../../..';

    /**
     * @var string[] $addonsToLoad an array of XenForo addon ids to load
     *
     * Specifying an array of addon ids will cause only those addons to be loaded - useful for isolating your addon for
     * testing purposes
     *
     * Leave empty to load all addons
     */
    protected $addonsToLoad = ['Hampel/SparkPostMail'];

	/**
	 * Helper function to load mock data from a file (eg json)
	 * To use, create a "mock" folder relative to the tests folder, eg:
	 * 'src/addons/MyVendor/MyAddon/tests/mock'
	 *
	 * @param string $file
	 *
	 * @return string
	 */
	protected function getMockData(string $file): string
	{
		return $this->readFile(__DIR__ . '/mock/' . $file);
	}

	/**
	 * A file the test cannot do without, so an unreadable one fails the test by name rather than
	 * arriving as false.
	 */
	/**
	 * A job the test is about, so a class XenForo cannot build fails the test by name.
	 *
	 * @template T of \XF\Job\AbstractJob
	 * @param class-string<T> $class
	 * @param array<string, mixed> $data
	 * @return T
	 */
	protected function makeJob(string $class, array $data = [], int $previousAttempts = 0): \XF\Job\AbstractJob
	{
		$job = $this->app()->job($class, 1, $data, $previousAttempts);
		$this->assertNotNull($job, "XenForo could not build {$class}");

		return $job;
	}

	/**
	 * A value nested in decoded JSON or a recorded array, failing the test by name at the first
	 * level that is not an array or lacks the key.
	 */
	protected function dig(mixed $value, string|int ...$path): mixed
	{
		foreach ($path AS $key)
		{
			$this->assertIsArray($value, "expected an array holding '{$key}'");
			$this->assertArrayHasKey($key, $value);
			$value = $value[$key];
		}

		return $value;
	}

	protected function digString(mixed $value, string|int ...$path): string
	{
		$found = $this->dig($value, ...$path);
		$this->assertIsString($found, 'expected a string at ' . implode('.', $path));

		return $found;
	}

	/**
	 * @return array<mixed>
	 */
	protected function digArray(mixed $value, string|int ...$path): array
	{
		$found = $this->dig($value, ...$path);
		$this->assertIsArray($found, 'expected an array at ' . implode('.', $path));

		return $found;
	}

	/**
	 * What a job carries into its next run. JobResult declares no type for it.
	 *
	 * @return array<string, mixed>
	 */
	protected function dataOf(\XF\Job\JobResult $result): array
	{
		$data = [];

		foreach ($this->digArray($result->data) AS $key => $value)
		{
			$data[(string) $key] = $value;
		}

		return $data;
	}

	protected function statusOf(\XF\Job\JobResult $result): string
	{
		$this->assertIsString($result->statusMessage);

		return $result->statusMessage;
	}

	protected static function json(mixed $value): string
	{
		return json_encode($value, JSON_THROW_ON_ERROR);
	}

	protected function readFile(string $path): string
	{
		$contents = file_get_contents($path);
		$this->assertNotFalse($contents, "could not read {$path}");

		return $contents;
	}
}
