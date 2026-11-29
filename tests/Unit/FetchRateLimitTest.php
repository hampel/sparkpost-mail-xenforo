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

		$this->swap([$this->app()->container('sparkpostmail.api'), 'http'], new class implements ClientInterface
		{
			public function sendRequest(RequestInterface $request): ResponseInterface
			{
				return new Response(429, ['Retry-After' => '300'], json_encode([
					'errors' => [['message' => 'Too many requests', 'code' => '1800']],
				]));
			}
		});

		$this->mockRepository('Hampel\SparkPostMail:MessageEvent', function ($mock)
		{
			$mock->allows()->getLastRun()->andReturns(null);
			$mock->expects()->storeMessageEvent(m::any())->never();
		});
	}

	public function test_a_rate_limited_fetch_resumes_after_retry_after_rather_than_failing()
	{
		$before = time();

		$result = $this->app()->job(FetchMessageEventsJob::class, 1, [])->run(10);

		$this->assertFalse($result->completed, 'a rate-limited fetch is not finished');
		$this->assertGreaterThanOrEqual($before + 300, $result->continueDate);
		$this->assertLessThan($before + 360, $result->continueDate);

		$levels = array_column($this->logger->records, 0);
		$this->assertContains('warning', $levels, 'the rate limit itself is a warning');
		$this->assertContains('API rate limited - sleeping', array_column($this->logger->records, 1));

		$this->assertExceptionLoggedTimes(\Hampel\SparkPost\Exception\RateLimitException::class, 1);
	}
}
