<?php

declare(strict_types=1);

namespace Drupal\system\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs cron implementations.
 *
 * @internal
 */
#[AsCommand(
  name: 'system:cron',
  description: 'Runs cron implementations.',
  aliases: [
    'cron',
    'core:cron',
  ],
)]
class CronCommand {

  /**
   * Runs cron implementations.
   */
  public function __invoke(InputInterface $input, OutputInterface $output): int {
    $io = new SymfonyStyle($input, $output);
    if (\Drupal::service(\Drupal\Core\CronInterface::class)->run()) {
      $io->success('Cron ran successfully.');
      return Command::SUCCESS;
    }
    $io->error('Cron run failed.');
    return Command::FAILURE;
  }

}
