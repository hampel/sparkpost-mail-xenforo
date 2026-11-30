<?php namespace Tests\Unit;

use GuzzleHttp\Psr7\Response;
use Hampel\SparkPostMail\Job\FetchMessageEventsJob;
use Mockery as m;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Fixture\StrictLogger;
use Tests\TestCase;

/**
 * A 429 from SparkPost must reschedule the fetch for the time it asks, not fail the job. Up to
 * 5.1.1 rateLimited() passed its message as the log level, which Monolog rejects, so on every
 * forum running Hampel/Monolog the job threw before it could resume - and the next cron run tried
 * again with no delay at all. The logger here refuses what Monolog refuses, because the
 * NullLogger the suite otherwise gets accepts anything and hid it.
 */
class FetchRateLimitTest extends TestCase
{
	protected StrictLogger $logger;

	public function setUp(): void
	{
		parent::setUp();

		$this->setOptions([
			'emailTransport' => ['emailTransport' => 'sparkpost', 'apiKey' => 'test-key'],
			'sparkpostmailMessageEventsBatchSize' => 5,
		]);
		$this->fakesSimpleCache();
		$this->fakesErrors();

		$this->logger = new StrictLogger();
		$logger = $this->logger;
		$this->swap('sparkpostmail.log', fn () => $logger);

		$this->mockRepository('Hampel\SparkPostMail:MessageEvent', function ($mock)
		{
			$mock->allows()->getLastRun()->andReturns(null);
			$mock->expects()->storeMessageEvent(m::any())->never();
		});
	}

	/**
	 * @param array<string, string> $headers
	 */
	protected function respondWith(int $status, array $headers = []): void
	{
		$response = new Response($status, $headers, json_encode([
			'errors' => [['message' => 'Too many requests', 'code' => '1800']],
		]));

		$this->swap([$this->app()->container('sparkpostmail.api'), 'http'], new class($response) implements ClientInterface
		{
			public function __construct(protected ResponseInterface $response)
			{
			}

			public function sendRequest(RequestInterface $request): ResponseInterface
			{
				return $this->response;
			}
		});
	}

	/**
	 * The rate limit is handled - the job resumes when SparkPost says to - so it is a warning in
	 * the add-on's log and not a row in the server error log, which is for faults.
	 */
	public function test_a_rate_limited_fetch_resumes_after_retry_after_rather_than_failing(): void
	{
		$this->respondWith(429, ['Retry-After' => '300']);
		$before = time();

		$result = $this->app()->job(FetchMessageEventsJob::class, 1, [])->run(10);

		$this->assertFalse($result->completed, 'a rate-limited fetch is not finished');
		$this->assertGreaterThanOrEqual($before + 300, $result->continueDate);
		$this->assertLessThan($before + 360, $result->continueDate);

		$levels = array_column($this->logger->records, 0);
		$this->assertContains('warning', $levels, 'the rate limit itself is a warning');
		$this->assertContains('API rate limited - sleeping', array_column($this->logger->records, 1));

		$this->assertNoExceptionsLogged();
	}

	/**
	 * A failed call is a fault, so it reaches the server error log - with the add-on's prefix,
	 * which Hampel/EventLogging matches on to tell this add-on's rows from the rest.
	 */
	public function test_a_failed_fetch_logs_an_error_row_carrying_the_add_on_prefix(): void
	{
		$this->respondWith(500);

		$this->app()->job(FetchMessageEventsJob::class, 1, [])->run(10);

		$this->assertContains('error', array_column($this->logger->records, 0));
		$this->assertNotEmpty($this->getLoggedMessages(), 'the failure did not reach the error log');

		foreach ($this->getLoggedMessages() AS $message)
		{
			$this->assertStringStartsWith('SparkPostMail: ', $message);
		}
	}
}
