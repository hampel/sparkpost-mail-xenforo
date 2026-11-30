<?php namespace Hampel\SparkPostMail\Check;

use Hampel\SparkPostMail\Option\EmailTransport;
use Hampel\SparkPostMail\Repository\MessageEventRepository;
use Hampel\SparkPostMail\SubContainer\SparkPost;
use Psr\Log\LoggerInterface;
use XF\App;

/**
 * What sparkpost:validate reports, kept apart from the command so that it is one caller of these
 * checks and not the only one.
 *
 * **Each method returns rows of `[outcome, label, detail]`**, where the outcome is ok, warn, fail
 * or skip - the lines the command prints. The other caller is the Admin API, which runs the checks
 * `Listener::adminApiValidate()` declares and returns only the outcomes, never a label or a
 * detail. One class is what stops the command and the endpoint drifting apart.
 *
 * **Every check but credentials() stays inside the forum and writes nothing**, which is what lets
 * them be declared safe to run over the API. credentials() calls SparkPost, so it is declared
 * without the flag and only the command runs it. A check that throws is the caller's to report:
 * the command logs it and prints a failure, and the Admin API counts it as one.
 */
class HealthCheck
{
	public const OK = 'ok';
	public const WARN = 'warn';
	public const FAIL = 'fail';
	public const SKIP = 'skip';

	public function __construct(protected App $app)
	{
	}

	/**
	 * @return list<array{string, string, string}>
	 */
	public function transportSelection(): array
	{
		if (EmailTransport::isSparkPostEnabled())
		{
			return [[self::OK, 'SparkPost selected', 'and an API key is set']];
		}

		// Not a skip and not a failure. Nothing is broken - every extension guards on this static
		// and the add-on is deliberately inert - but no mail will go through SparkPost and no
		// bounce will come back, which is worth one line rather than silence.
		return [[self::WARN, 'SparkPost not active', EmailTransport::getApiKey()
			? 'another transport is selected'
			: 'not selected, or no API key set']];
	}

	/**
	 * @return list<array{string, string, string}>
	 */
	public function logger(): array
	{
		$logger = $this->app->container('sparkpostmail.log');

		return $logger instanceof LoggerInterface
			? [[self::OK, 'Logger resolves', get_class($logger)]]
			: [[self::FAIL, 'Logger resolves', 'sparkpostmail.log is not a LoggerInterface']];
	}

	/**
	 * @return list<array{string, string, string}>
	 */
	public function apiClient(): array
	{
		if (!EmailTransport::isSparkPostEnabled())
		{
			return [[self::SKIP, 'API client builds', 'SparkPost not active']];
		}

		$this->api()->sparkpost();

		return [[self::OK, 'API client builds', '']];
	}

	/**
	 * @return list<array{string, string, string}>
	 */
	public function transportBuilds(): array
	{
		if (!EmailTransport::isSparkPostEnabled())
		{
			return [[self::SKIP, 'Transport builds', 'SparkPost not active']];
		}

		return [[self::OK, 'Transport builds', get_class($this->api()->transport())]];
	}

	/**
	 * @return list<array{string, string, string}>
	 */
	public function stagingTable(): array
	{
		// The schema manager rather than SHOW TABLES: a prepared statement cannot bind a parameter
		// there, which is a syntax error rather than an empty result.
		return $this->app->db()->getSchemaManager()->tableExists('xf_sparkpost_mail_message_event')
			? [[self::OK, 'Staging table', 'xf_sparkpost_mail_message_event']]
			: [[self::FAIL, 'Staging table', 'xf_sparkpost_mail_message_event is missing']];
	}

	/**
	 * @return list<array{string, string, string}>
	 */
	public function cronEntries(): array
	{
		// The finder rather than a raw read: XenForo's resource standards want the Finder for
		// reads, and it costs nothing here.
		$rows = $this->app->finder(\XF\Finder\CronEntryFinder::class)
			->where('addon_id', 'Hampel/SparkPostMail')
			->fetch();

		$off = [];

		foreach ($rows AS $entry)
		{
			if (!$entry->active)
			{
				$off[] = $entry->entry_id;
			}
		}

		if (!count($rows))
		{
			return [[self::FAIL, 'Cron entries', 'none registered - nothing will fetch or process']];
		}

		return $off
			? [[self::WARN, 'Cron entries', count($off) . ' of ' . count($rows) . ' disabled: ' . implode(', ', $off)]]
			: [[self::OK, 'Cron entries', count($rows) . ' active']];
	}

	/**
	 * @return list<array{string, string, string}>
	 */
	public function fetchWatermark(): array
	{
		/** @var MessageEventRepository $repo */
		$repo = $this->app->repository(MessageEventRepository::class);
		$last = $repo->getLastRun();

		if (!$last)
		{
			// The first run then reaches back 11 days, which is correct on a new install and
			// surprising on an old one, so it is worth saying rather than passing silently.
			return [[self::WARN, 'Fetch watermark', 'not set - the next fetch reaches back 11 days']];
		}

		$age = \XF::$time - $last;

		return $age > 86400
			? [[self::WARN, 'Fetch watermark', 'last fetch ' . intdiv($age, 86400) . ' day(s) ago']]
			: [[self::OK, 'Fetch watermark', "last fetch {$age}s ago"]];
	}

	/**
	 * The one check that leaves the machine, so it is not declared safe for the Admin API, and
	 * the command skips it under --unattended before calling it.
	 *
	 * @return list<array{string, string, string}>
	 */
	public function credentials(): array
	{
		if (!EmailTransport::isSparkPostEnabled())
		{
			return [[self::SKIP, 'Credentials accepted', 'SparkPost not active']];
		}

		// The cheapest authenticated read there is: it proves the key, the region and the
		// outbound path through XenForo's own HTTP stack, and sends no mail.
		$domains = $this->api()->sparkpost()->sendingDomains()->all();

		return [[self::OK, 'Credentials accepted', count($domains) . ' sending domain(s)']];
	}

	protected function api(): SparkPost
	{
		/** @var SparkPost $api bound by Listener::appSetup() */
		$api = $this->app->container('sparkpostmail.api');

		return $api;
	}
}
