<?php

declare(strict_types=1);

namespace OCA\RetentionGuard\Command;

use OCA\RetentionGuard\Service\RetentionGuardService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class CleanupProtectedCommand extends Command {
	public function __construct(
		private RetentionGuardService $retentionGuardService,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('protected-retention:cleanup')
			->setDescription('Remove the last_used system tag from protected files and folders and their descendants')
			->addOption(
				'dry-run',
				null,
				InputOption::VALUE_NONE,
				'Only report what would be changed'
			)
			->addOption(
				'path',
				null,
				InputOption::VALUE_REQUIRED,
				'Restrict cleanup to a Nextcloud path, for example /Kunden/Archiv'
			)
			->addOption(
				'limit',
				null,
				InputOption::VALUE_REQUIRED,
				'Maximum number of last_used removals in this run'
			);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
		$limit = $input->getOption('limit');
		if ($limit !== null && (!is_numeric($limit) || (int)$limit < 1)) {
			$errorOutput->writeln('<error>--limit must be a positive integer.</error>');
			return self::FAILURE;
		}

		$result = $this->retentionGuardService->cleanup(
			(bool)$input->getOption('dry-run'),
			$input->getOption('path'),
			$limit === null ? 0 : (int)$limit,
			$output,
		);

		$summaryOutput = $result['errors'] > 0 ? $errorOutput : $output;
		$summaryVerbosity = $result['errors'] > 0 ? OutputInterface::VERBOSITY_NORMAL : OutputInterface::VERBOSITY_VERBOSE;

		$summaryOutput->writeln('Protected roots gefunden: ' . $result['protectedRoots'], $summaryVerbosity);
		$summaryOutput->writeln('Gepruefte Dateien/Ordner: ' . $result['checkedNodes'], $summaryVerbosity);
		$summaryOutput->writeln(($input->getOption('dry-run') ? 'last_used wuerde entfernt: ' : 'last_used entfernt: ') . $result['removedTags'], $summaryVerbosity);
		$summaryOutput->writeln('Fehler: ' . $result['errors'], $summaryVerbosity);

		if ($result['limitReached'] && $output->isVerbose()) {
			$output->writeln('<comment>Limit erreicht: weiterer Bestand wurde nicht geprueft.</comment>');
		}

		return $result['errors'] > 0 ? self::FAILURE : self::SUCCESS;
	}
}
