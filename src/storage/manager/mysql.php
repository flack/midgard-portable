<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\manager;

use midgard\portable\storage\connection;
use Doctrine\DBAL\Platforms\MySQL\CollationMetadataProvider\CachingCollationMetadataProvider;
use Doctrine\DBAL\Platforms\MySQL\CollationMetadataProvider\ConnectionCollationMetadataProvider;
use Doctrine\DBAL\Schema\MySQLSchemaManager;

/**
 * Schema manager for MySQL/MariaDB: defaults for new tables
 *
 * @internal
 */
class mysql extends MySQLSchemaManager
{
    /**
     * Unless configured explicitly (in the connection's defaultTableOptions), new tables use MyISAM
     * and the database's charset and collation, instead of DBAL's defaults (InnoDB, and a charset
     * derived from the connection charset)
     *
     * {@inheritDoc}
     */
    public function createSchemaConfig()
    {
        $schema_config = parent::createSchemaConfig();
        $options = $schema_config->getDefaultTableOptions();
        $options['engine'] ??= 'MyISAM';

        $db_config = connection::get_parameter('db_config');
        if (!isset($db_config['charset']) && !isset($db_config['defaultTableOptions']['charset'])) {
            $defaults = $this->_conn->fetchAssociative(
                'SELECT DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation
                 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()'
            );
            if ($defaults) {
                $options['charset'] = $defaults['charset'];
                $options['collation'] ??= $defaults['collation'];
            }
        }
        $schema_config->setDefaultTableOptions($options);
        return $schema_config;
    }

    /**
     * {@inheritDoc}
     */
    public function createComparator() : comparator
    {
        return new comparator(
            $this->_platform,
            new CachingCollationMetadataProvider(
                new ConnectionCollationMetadataProvider($this->_conn)
            )
        );
    }
}
