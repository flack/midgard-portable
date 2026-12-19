<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\manager;

use midgard\portable\storage\connection;
use Doctrine\Common\EventSubscriber;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\Tools\ToolEvents;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;

/**
 * Adjusts the tables SchemaTool generates from the MgdSchema mappings
 *
 * @internal
 */
class schemalistener implements EventSubscriber
{
    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $args)
    {
        $table = $args->getClassTable();
        $platform = connection::get_em()->getConnection()->getDatabasePlatform();
        $this->remove_foreign_keys($table, $platform);

        foreach ($table->getColumns() as $column) {
            if ($column->getComment()) {
                $this->apply_nonportable_dbtype($column, $platform);
            }
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            $default_charset = connection::get_em()->getConnection()->getParams()['charset'] ?? null;
            comparator::limit_index_lengths($table, $default_charset);
        }
    }

    /**
     * Midgard links can't be foreign keys: purge doesn't cascade, so links to purged objects are
     * normal. This also prevents SchemaTool from wanting to create FKs on each run on engines
     * that don't support them (MyISAM, Aria)
     *
     * SQLite is left alone, since it doesn't enforce FKs by default, and removing them from
     * existing tables would mean rebuilding them
     *
     * @see https://github.com/doctrine/orm/issues/4270
     */
    private function remove_foreign_keys(Table $table, AbstractPlatform $platform)
    {
        if (!($platform instanceof AbstractMySQLPlatform)) {
            return;
        }
        foreach ($table->getForeignKeys() as $key) {
            $table->removeForeignKey($key->getName());
        }
    }

    /**
     * The driver passes dbtypes Doctrine can't handle as comment
     */
    private function apply_nonportable_dbtype(Column $column, AbstractPlatform $platform)
    {
        $comment = $column->getComment();
        $is_binary = $comment === 'BINARY';
        if (!$is_binary && !str_starts_with($comment, 'set(')) {
            return;
        }

        if (!($platform instanceof AbstractMySQLPlatform)) {
            // Nothing to do, comparison is binary by default in SQLite, and SET doesn't exist
            $column->setComment(null);
            return;
        }

        $config = $column->toArray();
        // BINARY selects the _bin collation for whichever charset the table uses
        $definition = $is_binary ? $column->getType()->getSQLDeclaration($config, $platform) . ' BINARY' : $comment;
        $definition .= $platform->getDefaultValueDeclarationSQL($config);
        if ($column->getNotnull()) {
            $definition .= ' NOT NULL';
        }
        $column->setColumnDefinition($definition . ' ' . $platform->getInlineColumnCommentSQL($comment));
    }

    public function getSubscribedEvents()
    {
        return [
            ToolEvents::postGenerateSchemaTable
        ];
    }
}
