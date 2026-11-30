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
