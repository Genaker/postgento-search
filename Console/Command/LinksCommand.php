<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Console\Command;

use Genaker\PgSearch\Model\Links\Generator;
use Genaker\PgSearch\Model\Vector\Settings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class LinksCommand extends Command
{
    public function __construct(private readonly Generator $generator, private readonly Settings $settings)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('genaker:search:links')
            ->setDescription('Generates related, up-sell and cross-sell products from vectors (the AI service is not asked)')
            ->addOption('products', 'p', InputOption::VALUE_REQUIRED, 'Only for these product ids, separated by commas', '')
            ->addOption('clear', null, InputOption::VALUE_NONE, 'Remove all generated links; links made by people stay');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('clear')) {
            $output->writeln(sprintf('<info>Generated links removed: %d</info>', $this->generator->clear()));
            return Command::SUCCESS;
        }
        if (!$this->settings->isLinksEnabled()) {
            $output->writeln('<error>Generated links are switched off: catalog/search/links_enabled.</error>');
            return Command::FAILURE;
        }
        $products = array_values(array_filter(array_map('intval', explode(',', (string)$input->getOption('products')))));
        $result = $this->generator->run($products);
        $output->writeln(sprintf(
            '<info>Products with a vector: %d, links changed for: %d</info>',
            $result['products'],
            $result['changed']
        ));
        return Command::SUCCESS;
    }
}
