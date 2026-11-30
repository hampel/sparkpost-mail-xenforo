<?php namespace Hampel\SparkPostMail\Cli\Command;

use Hampel\SparkPostMail\Check\HealthCheck;
use Hampel\SparkPostMail\Cli\RendersReport;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prove this forum can do what sparkpost:config says it is configured to do.
 *
 * The checks that are facts about the configuration run first, so they still report under
 * --unattended; the one call that leaves the machine runs last and is what --unattended skips.
 *
 * This add-on earns the pair on all three of the questions in xenforo-addon-validate: the API key
 * is opaque and lives inside somebody else's option, the whole message-event pipeline runs
 * unattended under cron, and no screen in the ACP shows the fetch watermark at all.
 *
 * **The checks live in `Check\HealthCheck`, and this command only renders them**, because the
 * Admin API runs the same checks and reports their outcomes. Change a check there, not here.
 */
class Validate extends Command
{
	use RendersReport;

	/**
	 * @return void
	 */
	protected function configure()
	{
		$this
			->setName('sparkpost:validate')
			->setDescription('Check that SparkPost mail and message-event processing can work')
			->addOption('unattended', null, InputOption::VALUE_NONE,
				'Skip the live API call, for a gate nobody is watching')
			->addOption('strict', null, InputOption::VALUE_NONE,
				'Exit 2 when there are warnings but no failures');
	}

	protected function errorLogPrefix(): string
	{
		return 'SparkPostMail: ';
	}

	protected function execute(InputInterface $input, OutputInterface $output)
	{
		$this->report = $output;

		$checks = new HealthCheck(\XF::app());

		$this->checkSection('Transport selection');
		$this->rows('SparkPost selected', [$checks, 'transportSelection']);

		$this->checkSection('Wiring');
		$this->rows('Logger resolves', [$checks, 'logger']);
		$this->rows('API client builds', [$checks, 'apiClient']);
		$this->rows('Transport builds', [$checks, 'transportBuilds']);

		$this->checkSection('Message events');
		$this->rows('Staging table', [$checks, 'stagingTable']);
		$this->rows('Cron entries', [$checks, 'cronEntries']);
		$this->rows('Fetch watermark', [$checks, 'fetchWatermark']);

		$this->checkSection('SparkPost API');

		if ($input->getOption('unattended'))
		{
			$this->checkSkip('Credentials accepted', '--unattended');
		}
		else
		{
			$this->rows('Credentials accepted', [$checks, 'credentials']);
		}

		$this->report->writeln('');

		return $this->checkExitCode((bool) $input->getOption('strict'));
	}

	/**
	 * Renders what one check returned, each row through the marker its outcome names. A check that
	 * throws is logged and printed as a failure under the label given here, by probe().
	 */
	protected function rows(string $label, callable $check): void
	{
		// every caller passes a HealthCheck method, whose rows ValidateDeclarationTest holds to
		// this shape; probe() answers null when the check threw, having already printed that
		/** @var list<array{string, string, string}>|null $rows */
		$rows = $this->probe($label, $check);

		foreach ($rows ?? [] AS [$outcome, $rowLabel, $detail])
		{
			match ($outcome)
			{
				HealthCheck::OK => $this->checkOk($rowLabel, $detail),
				HealthCheck::WARN => $this->checkWarn($rowLabel, $detail),
				HealthCheck::FAIL => $this->checkFail($rowLabel, $detail),
				default => $this->checkSkip($rowLabel, $detail),
			};
		}
	}
}
