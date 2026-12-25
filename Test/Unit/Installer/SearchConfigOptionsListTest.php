<?php

declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Installer;

use Genaker\PgSearch\Installer\SearchConfigOptionsList;
use PHPUnit\Framework\TestCase;

class SearchConfigOptionsListTest extends TestCase
{
    public function testTheSearchOfPostgresCanBeChosenBesideTheOthers(): void
    {
        $engines = (new SearchConfigOptionsList())->getOptionsList()[0]->getSelectOptions();
        $this->assertContains('postgres', $engines);
        $this->assertContains('opensearch', $engines);
    }
}
