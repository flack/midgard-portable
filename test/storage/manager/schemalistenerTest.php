<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test\storage\manager;

use midgard\portable\console\command\schema;
use midgard\portable\driver;
use midgard\portable\storage\connection;
use midgard\portable\storage\synchronizer\repligard;
use PHPUnit\Framework\TestCase;
use midgard\portable\test\testcase as mgdcase;
use midgard_storage;
use Doctrine\DBAL\Connection as dbal_connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\Tools\SchemaTool;

class schemalistenerTest extends TestCase
{
    private const TABLE = 'nonportable_dbtype';

    private dbal_connection $conn;

    protected function setUp() : void
    {
        mgdcase::prepare_connection('', null, uniqid(__CLASS__));
        $this->conn = connection::get_em()->getConnection();
        $this->drop_table();
        $this->assertTrue(midgard_storage::create_class_storage(connection::get_fqcn(self::TABLE)));
    }

    protected function tearDown() : void
    {
        $this->drop_table();
    }

    private function drop_table()
    {
        $sm = $this->conn->createSchemaManager();
        if ($sm->tablesExist([self::TABLE])) {
            $sm->dropTable(self::TABLE);
        }
    }

    private function require_mysql()
    {
        if (!$this->is_mysql()) {
            $this->markTestSkipped('MySQL only');
        }
    }

    private function is_mysql() : bool
    {
        return $this->conn->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function introspect() : Table
    {
        return $this->conn->createSchemaManager()->introspectTable(self::TABLE);
    }

    private function get_column(string $name) : array
    {
        return $this->conn->fetchAssociative('SHOW FULL COLUMNS FROM ' . self::TABLE . ' LIKE ' . $this->conn->quote($name));
    }

    private function update()
    {
        $this->assertTrue(midgard_storage::update_class_storage(connection::get_fqcn(self::TABLE)));
    }

    private function insert(array $data) : int
    {
        // bypass API, so that we don't need repligard
        $this->conn->insert(self::TABLE, $data + [
            'guid' => repligard::generate_guid(),
            'metadata_authors' => '',
        ]);
        return (int) $this->conn->lastInsertId();
    }

    private function get_pending_sql() : array
    {
        $em = connection::get_em();
        $cm = $em->getClassMetadata(connection::get_fqcn(self::TABLE));
        $to = (new SchemaTool($em))->getSchemaFromMetadata([$cm]);
        $diff = schema::diff($this->conn->createSchemaManager()->introspectSchema(), $to);
        return $this->conn->getDatabasePlatform()->getAlterSchemaSQL($diff);
    }

    private function assert_definitions()
    {
        $info = $this->get_column('info');
        $this->assertSame('varchar(255)', $info['Type']);
        $this->assertSame('NO', $info['Null']);

        $password = $this->get_column('password');
        $this->assertSame('varchar(13)', $password['Type']);
        $this->assertSame($this->get_table_collation(), $password['Collation']);
        $this->assertSame('NO', $password['Null']);
    }

    private function get_table_collation() : string
    {
        return $this->conn->fetchOne(
            'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [self::TABLE]
        );
    }

    public function test_create()
    {
        $table = $this->introspect();
        $this->assertNotNull($table->getPrimaryKey());
        $this->assertSame(['id'], $table->getPrimaryKey()->getColumns());
        $this->assertTrue($table->getColumn('id')->getAutoincrement());
        $this->assertTrue($table->getColumn('info')->getNotnull());
        $this->assertTrue($table->getColumn('password')->getNotnull());
        $unique = array_filter($table->getIndexes(), fn($index) => $index->isUnique() && !$index->isPrimary());
        $this->assertCount(1, $unique);

        if ($this->is_mysql()) {
            $this->assertSame(connection::get_parameter('db_config')['defaultTableOptions']['engine'] ?? 'MyISAM', $table->getOption('engine'));
            $this->assert_definitions();
        }
    }

    public function test_values()
    {
        $id = $this->insert(['info' => 'auth', 'password' => 'Test']);
        $row = $this->conn->fetchAssociative('SELECT info, password FROM ' . self::TABLE . ' WHERE id = ' . $id);
        $this->assertSame(['info' => 'auth', 'password' => 'Test'], $row);
    }

    /**
     * If definition & introspection don't match, columns would be changed on each update
     */
    public function test_no_pending_changes()
    {
        $this->assertSame([], $this->get_pending_sql());
    }

    /**
     * Legacy Midgard databases contain SET and binary columns, which are converted to plain VARCHAR
     */
    public function test_update_legacy_set_and_binary()
    {
        $this->require_mysql();
        $this->conn->executeStatement('ALTER TABLE ' . self::TABLE . " MODIFY info set('auth') DEFAULT '' NOT NULL, MODIFY password VARCHAR(13) BINARY NOT NULL");
        $id = $this->insert(['info' => 'auth', 'password' => 'Test']);

        $this->update();
        $this->assert_definitions();
        $this->assertSame([], $this->get_pending_sql());
        $row = $this->conn->fetchAssociative('SELECT info, password FROM ' . self::TABLE . ' WHERE id = ' . $id);
        $this->assertSame(['info' => 'auth', 'password' => 'Test'], $row);
    }

    public function test_add_column()
    {
        $this->conn->executeStatement('ALTER TABLE ' . self::TABLE . ' DROP COLUMN info');
        $this->update();
        $this->assertSame([], $this->get_pending_sql());
        if ($this->is_mysql()) {
            $this->assert_definitions();
        }
    }

    public function test_table_charset_is_used()
    {
        $this->require_mysql();
        $this->conn->executeStatement('ALTER TABLE ' . self::TABLE . ' CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->update();
        $this->assertSame('utf8mb4_unicode_ci', $this->get_column('password')['Collation']);
        $this->assertSame([], $this->get_pending_sql());
    }

    private function create_topic_table() : Table
    {
        $cm = connection::get_em()->getClassMetadata(connection::get_fqcn('midgard_topic'));
        $sm = $this->conn->createSchemaManager();
        if ($sm->tablesExist(['topic'])) {
            $sm->dropTable('topic');
        }
        $this->assertTrue(midgard_storage::create_class_storage($cm->getName()));
        $table = $sm->introspectTable('topic');
        $sm->dropTable('topic');
        return $table;
    }

    public function test_default_engine()
    {
        $this->require_mysql();
        if (isset(connection::get_parameter('db_config')['defaultTableOptions']['engine'])) {
            $this->markTestSkipped('Engine is configured');
        }
        $table = $this->create_topic_table();
        $this->assertSame('MyISAM', $table->getOption('engine'));
        $this->assertSame([], $table->getForeignKeys());
    }

    public function test_engine_from_config()
    {
        $this->require_mysql();
        $db_config = connection::get_parameter('db_config');
        $db_config['defaultTableOptions']['engine'] = 'InnoDB';
        connection::initialize(new driver([TESTDIR . '__files/'], sys_get_temp_dir(), uniqid(__CLASS__)), $db_config, true);
        $this->conn = connection::get_em()->getConnection();

        $table = $this->create_topic_table();
        $this->assertSame('InnoDB', $table->getOption('engine'));
        // Midgard links can point to purged objects, so InnoDB must not get foreign keys
        $this->assertSame([], $table->getForeignKeys());
    }
}
