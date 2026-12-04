<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\Migrations;

use JTL\Plugin\Migration;
use JTL\Update\IMigration;
use Plugin\jtlbreton\src\Db;
use Plugin\jtlbreton\src\Schema;

require_once \dirname(__DIR__) . '/autoload.php';

/**
 * Class name pattern: includes/src/Plugin/MigrationHelper.php (Plugin\<id>\Migrations\MigrationYYYYMMDDHHMMSS).
 */
class Migration20261204120000 extends Migration implements IMigration
{
    public function getAuthor(): string
    {
        return 'Bremer-Sitzbezüge GmbH';
    }

    public function getDescription(): string
    {
        return 'JTLBreton: Tabellen für Verdachtsfälle, Maßnahmen, Prüfungen und Referenzen';
    }

    public function up()
    {
        Schema::install(new Db($this->getDB()->getPDO()));
    }

    public function down()
    {
        if ($this->doDeleteData()) {
            foreach (Schema::dropStatements() as $sql) {
                $this->execute($sql);
            }
        }
    }
}
