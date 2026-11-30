<?php namespace Hampel\SparkPostMail\Traits;

use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerTrait;
use Symfony\Component\Console\Output\OutputInterface;

trait LogConsoleTrait
{
    use LoggerTrait;
    use LoggerAwareTrait;
    use OutputTrait;
    use OutputAwareTrait;
    use ContextAwareTrait;

    /**
     * Any context to be added to logs.
     *
     * @var array<string, mixed>
     */
    protected $context = [];

    /**
     * @param string $level a PSR-3 level
     * @param string $message what the console shows
     * @param string|null $logMessage what the log records, if different
     * @param array<string, mixed> $context
     * @return void
     */
    protected function logConsole($level, $message, $logMessage = null, $context = [])
    {
        $logMessage = $logMessage ?? $message;
        $verbosity = $this->getVerbosity($level);
        $style = $this->getStyle($level);

        $this->log($level, $logMessage, $context);
        $this->line($message, $style, $verbosity);
    }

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

    /**
     * Write a string as standard output.
     *
     * @param  string  $string
     * @param  string|null  $style
     * @param  int $verbosity
     * @return void
     */
    public function line($string, ?string $style = null, int $verbosity = 0) : void
    {
        if ($this->output)
        {
            $this->output->writeln($this->styleString($string), $verbosity);
        }
    }

    public function getDefaultVerbosity() : int
    {
        if ($this->output)
        {
            return $this->output->getVerbosity();
        }

        return 0;
    }
}
