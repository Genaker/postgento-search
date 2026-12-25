<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Console\Command;

use Genaker\PgSearch\Model\Vector\Vectorizer;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class VectorizeCommand extends Command
{
    public function __construct(private readonly Vectorizer $vectorizer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('genaker:search:vectorize')
            ->setDescription('Makes vectors for products that have none (sends their texts to the AI service)')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'How many products to send at most', '100')
            ->addOption('products', 'p', InputOption::VALUE_REQUIRED, 'Only these product ids, separated by commas', '')
            ->addOption('clean', null, InputOption::VALUE_NONE, 'Only delete vectors that no product needs any more');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $products = array_filter(array_map('intval', explode(',', (string)$input->getOption('products'))));
        try {
            if ($input->getOption('clean')) {
                $output->writeln(sprintf('<info>Vectors deleted: %d</info>', $this->vectorizer->clean()));
                return Command::SUCCESS;
            }
            $made = $this->vectorizer->run(max(0, (int)$input->getOption('limit')), array_values($products));
        } catch (LocalizedException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $output->writeln(sprintf('<info>Vectors made: %d</info>', $made));
        return Command::SUCCESS;
    }
}
