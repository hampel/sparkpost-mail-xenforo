<?php namespace Tests\Fixture;

use Psr\Log\AbstractLogger;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;

/**
 * A logger that refuses what Monolog refuses: a level PSR-3 does not define, or a message that is
 * not a string. NullLogger accepts anything, which is how a misordered log() call can pass every
 * test and still throw on each forum that runs Hampel/Monolog. Records what it was handed.
 *
 * log() is untyped and returns void, the one signature both psr/log 1 and 3 accept.
 */
class StrictLogger extends AbstractLogger
{
	public const LEVELS = [
		LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR,
		LogLevel::WARNING, LogLevel::NOTICE, LogLevel::INFO, LogLevel::DEBUG,
	];

	/** @var list<array{string, string, array<mixed>}> */
	public array $records = [];

	/**
	 * @param mixed $level - anything, since refusing what is not a PSR-3 level is the point
	 * @param mixed $message - likewise anything, refused unless it is a string or Stringable
	 * @param array<mixed> $context
	 */
	public function log($level, $message, array $context = []): void
	{
		if (!in_array($level, self::LEVELS, true))
		{
			throw new InvalidArgumentException('Level "' . (is_scalar($level) ? $level : gettype($level)) . '" is not defined');
		}

		if (!is_string($message) && !$message instanceof \Stringable)
		{
			throw new InvalidArgumentException('Message must be a string, ' . gettype($message) . ' given');
		}

		$this->records[] = [$level, (string) $message, $context];
	}
}
