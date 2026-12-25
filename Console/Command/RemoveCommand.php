<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Console\Command;

use Genaker\PgSearch\Model\Removal;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class RemoveCommand extends Command
{
    public function __construct(private readonly Removal $removal)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('genaker:search:remove')
            ->setDescription('Goes back to the search engine of Magento and deletes everything the PostgreSQL search has saved')
            ->addOption('engine', null, InputOption::VALUE_REQUIRED, 'Search engine that takes over', 'opensearch')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $style = new SymfonyStyle($input, $output);
        $style->text('This deletes the search tables, the vectors, the generated product links and the settings of the module.');
        $style->text('Vectors are paid for: to make them again, the AI service has to read the products again.');
        if (!$input->getOption('force') && !$style->confirm('Delete them?', false)) {
            $style->text('Nothing was changed.');
            return Command::FAILURE;
        }
        $removed = $this->removal->run((string)$input->getOption('engine'));
        $style->success(sprintf(
            'Removed: tables %d, generated links %d, settings %d.',
            $removed['tables'],
            $removed['links'],
            $removed['settings']
        ));
        $style->text('Now switch the module off and build the index of the other engine:');
        $style->listing([
            'bin/magento module:disable Genaker_PgSearch',
            'bin/magento setup:upgrade',
            'bin/magento indexer:reindex catalogsearch_fulltext',
        ]);
        return Command::SUCCESS;
    }
}
