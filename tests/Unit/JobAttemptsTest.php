<?php namespace Tests\Unit;

use Hampel\SparkPostMail\Job\FetchMessageEventsJob;
use Hampel\SparkPostMail\Job\ProcessMessageEventsJob;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * XenForo's job manager hands each job the number of times it has already been attempted, which
 * its retry back-off reads. Up to 5.1.1 AbstractLoggingJob took the count and did not pass it on,
 * so every attempt read as the first.
 */
class JobAttemptsTest extends TestCase
{
	/**
	 * @return array<string, list<mixed>>
	 */
	public static function jobs(): array
	{
		return [
			'fetch'   => [FetchMessageEventsJob::class],
			'process' => [ProcessMessageEventsJob::class],
		];
	}

	/**
	 * @param class-string<\XF\Job\AbstractJob> $class
	 */
	#[DataProvider('jobs')]
	public function test_the_attempt_count_reaches_the_job(string $class): void
	{
		$job = $this->makeJob($class, [], 3);

		$this->assertSame(3, $job->getPreviousAttempts());
	}
}
