<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Console;

use Fullmetrix\Connector\Model\Collect\CollectRunner;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class CollectCommand extends Command
{
    /**
     * @param CollectRunner $runner
     * @param State $state
     */
    public function __construct(
        private readonly CollectRunner $runner,
        private readonly State $state,
    ) {
        parent::__construct();
    }

    /**
     * Configure.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('fullmetrix:collect:run');
        $this->setDescription('Envoie à Fullmetrix les données qu\'il demande, sans attendre le cron');
    }

    /**
     * Runs one collection pass in the cron area, where the module applies the catalog price rules.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->enterCronArea()) {
            $output->writeln(
                '<error>Collecte refusée : la zone Magento est déjà posée hors crontab, '
                . 'les règles de prix catalogue ne seraient pas appliquées. '
                . 'Lancez la commande seule ou attendez le cron.</error>'
            );

            return Command::FAILURE;
        }

        $outcome = $this->runner->run(CollectRunner::SRC_CLI, true);
        $output->writeln('Collecte : ' . $outcome);

        return \in_array($outcome, [CollectRunner::OUTCOME_FAILED, CollectRunner::OUTCOME_DISCONNECTED], true)
            ? Command::FAILURE
            : Command::SUCCESS;
    }

    /**
     * Sets the cron area, where the module applies the catalog price rules, and tells whether it is set.
     *
     * @return bool
     */
    private function enterCronArea(): bool
    {
        try {
            $this->state->setAreaCode(Area::AREA_CRONTAB);
        // The area may already be set, it is read just below.
        // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
        } catch (\Throwable) {
        }
        try {
            return Area::AREA_CRONTAB === $this->state->getAreaCode();
        } catch (\Throwable) {
            return false;
        }
    }
}
