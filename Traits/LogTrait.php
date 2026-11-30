<?php namespace Hampel\SparkPostMail\Traits;

use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerTrait;

trait LogTrait
{
    use LoggerTrait;
    use LoggerAwareTrait;
    use ContextAwareTrait;

    /**
     * Implement the log function from LoggerTrait
     *
     * Untyped, and void, which is the one signature both psr/log 1 and 3 accept; see CLAUDE.md.
     *
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<mixed> $context
     * @return void
     */
    public function log($level, $message, array $context = []): void
    {
        if ($this->logger)
        {
            $context = array_merge($this->context, $context);
            $this->logger->log($level, $message, $context);
        }
    }
}
