<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test\console\command;

use midgard\portable\console\command\schema;
use midgard\portable\console\emprovider;
use midgard\portable\storage\connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Tools\ToolsException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Command\Command;

class schemaTest extends testcase
{
    private function get_tables() : array
    {
        return connection::get_em()->getConnection()->createSchemaManager()->listTableNames();
    }

    private function get_columns(string $table) : array
    {
        return array_keys(connection::get_em()->getConnection()->createSchemaManager()->listTableColumns($table));
    }

    /**
     * The only (non-primary) unique index our tables have is the one for guid
     */
    private function get_guid_index(string $table) : ?string
    {
        foreach (connection::get_em()->getConnection()->createSchemaManager()->listTableIndexes($table) as $index) {
            if ($index->isUnique() && !$index->isPrimary()) {
                return $index->getName();
            }
        }
        return null;
    }

    private function fetch_row(string $sql) : array
    {
        return connection::get_em()->getConnection()->fetchAssociative($sql);
    }

    public function test_run()
    {
        $command = new schema(new emprovider(dirname(__DIR__) . '/__files/config.php'));
        $output = new BufferedOutput;
        $this->assertSame(Command::SUCCESS, $command->run(new ArrayInput([]), $output));

        $this->assertStringStartsWith('Creating 5 new tables', $output->fetch());
        $vardir = dirname(__DIR__, 2) . '/__output/commandTest/var/';
        $this->assertDirectoryExists($vardir . 'blobs/0/0');
        $this->assertFileExists($vardir . 'mgdschema_classes.php');
        $this->assertTrue(class_exists(\schemaCommandTest\midgard_group::class));
    }

    public function test_missing_config()
    {
        $command = new schema(new emprovider(dirname(__DIR__) . '/__files/nonexistent.php'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not found');
        $command->run(new ArrayInput([]), new BufferedOutput);
    }

    public function test_rerun_without_changes()
    {
        $this->assertStringContainsString('Creating 5 new tables', $this->run_schema());

        foreach ([[], ['--delete' => true]] as $options) {
            $output = $this->run_schema($options);
            $this->assertStringNotContainsString('Creating', $output);
            $this->assertStringNotContainsString('Executing', $output);
            $this->assertStringNotContainsString('charset', $output);
            $this->assertStringContainsString('Done', $output);
        }
    }

    public function test_add_column()
    {
        $this->run_schema();
        $this->create_group();
        $this->execute_sql('ALTER TABLE grp DROP COLUMN phone');
        $this->assertNotContains('phone', $this->get_columns('grp'));

        $output = $this->run_schema();
        $this->assertStringContainsString('Executing 1 updates', $output);
        $this->assertStringNotContainsString('ALTER TABLE', $output);
        $this->assertContains('phone', $this->get_columns('grp'));
        $this->assertSame(['name' => 'test', 'city' => 'Berlin'], $this->fetch_row('SELECT name, city FROM grp'));
    }

    public function test_verbose()
    {
        $this->run_schema();
        $this->execute_sql('ALTER TABLE grp DROP COLUMN phone');

        $output = $this->run_schema([], OutputInterface::VERBOSITY_VERBOSE);
        $this->assertMatchesRegularExpression('/Executing ALTER TABLE grp ADD (COLUMN )?phone/', $output);
    }

    public function test_obsolete_is_kept_by_default()
    {
        $this->run_schema();
        $this->execute_sql(
            "ALTER TABLE grp ADD COLUMN obsolete VARCHAR(255) DEFAULT 'keep'",
            'CREATE TABLE obsolete_table (id INT)'
        );

        $this->assertStringNotContainsString('Executing', $this->run_schema());
        $this->assertContains('obsolete', $this->get_columns('grp'));
        $this->assertContains('obsolete_table', $this->get_tables());
    }

    public function test_delete()
    {
        $this->run_schema();
        $tables = $this->get_tables();
        $columns = $this->get_columns('grp');
        $this->create_group();
        $this->execute_sql(
            "ALTER TABLE grp ADD COLUMN obsolete VARCHAR(255) DEFAULT 'x'",
            'CREATE TABLE obsolete_table (id INT)'
        );

        $this->run_schema(['--delete' => true]);
        $this->assertEqualsCanonicalizing($columns, $this->get_columns('grp'));
        $this->assertEqualsCanonicalizing($tables, $this->get_tables());
        $this->assertSame(['name' => 'test', 'city' => 'Berlin'], $this->fetch_row('SELECT name, city FROM grp'));
    }

    public function test_delete_keeps_new_tables()
    {
        $this->run_schema();
        $tables = $this->get_tables();
        $this->execute_sql(
            'DROP TABLE member',
            'CREATE TABLE obsolete_table (id INT)'
        );

        $output = $this->run_schema(['--delete' => true]);
        $this->assertStringContainsString('Creating 1 new tables', $output);
        $this->assertEqualsCanonicalizing($tables, $this->get_tables());
    }

    public function test_new_column_does_not_reuse_obsolete_one()
    {
        $this->run_schema();
        $this->create_group();
        $this->execute_sql('ALTER TABLE grp RENAME COLUMN phone TO obsolete');

        $this->run_schema();
        $this->assertContains('phone', $this->get_columns('grp'));
        $row = $this->fetch_row('SELECT phone, obsolete FROM grp');
        $this->assertSame('stale', $row['obsolete']);
        $this->assertEmpty($row['phone']);
    }

    public function test_new_column_does_not_reuse_obsolete_one_delete()
    {
        $this->run_schema();
        $this->create_group();
        $this->execute_sql('ALTER TABLE grp RENAME COLUMN phone TO obsolete');

        $this->run_schema(['--delete' => true]);
        $this->assertNotContains('obsolete', $this->get_columns('grp'));
        $row = $this->fetch_row('SELECT name, phone FROM grp');
        $this->assertSame('test', $row['name']);
        $this->assertEmpty($row['phone']);
    }

    public function test_charset_mismatch_is_reported()
    {
        $this->run_schema();
        if (!connection::get_em()->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->markTestSkipped('MySQL only');
        }
        $this->execute_sql(
            'ALTER TABLE grp CONVERT TO CHARACTER SET latin1',
            'ALTER TABLE member CONVERT TO CHARACTER SET latin1',
            'ALTER TABLE person CONVERT TO CHARACTER SET utf8mb3'
        );

        $output = $this->run_schema();
        $this->assertStringContainsString('Connection charset utf8mb4 does not match the one in these tables', $output);
        $this->assertStringContainsString('latin1: grp, member', $output);
        $this->assertStringContainsString('utf8mb3: person', $output);
    }

    /**
     * Views are not listed as tables, but they block the name
     */
    private function prepare_create_error()
    {
        $this->run_schema();
        $this->execute_sql(
            'DROP TABLE grp',
            'CREATE VIEW grp AS SELECT id FROM person'
        );
    }

    /**
     * Unique index cannot be restored if there are duplicates
     */
    private function prepare_update_error()
    {
        $this->run_schema();
        $index = $this->get_guid_index('grp');
        $this->assertNotNull($index);
        connection::get_em()->getConnection()->createSchemaManager()->dropIndex($index, 'grp');
        $this->create_group('test1');
        $this->create_group('test2');
        $this->execute_sql("UPDATE grp SET guid = 'duplicate'");
    }

    public function test_create_error()
    {
        $this->prepare_create_error();
        $this->expectException(ToolsException::class);
        $this->expectExceptionMessage('already exists');
        $this->run_schema();
    }

    public function test_create_error_force()
    {
        $this->prepare_create_error();
        $output = $this->run_schema(['--force' => true]);
        $this->assertStringContainsString('already exists', $output);
        $this->assertStringContainsString('Done', $output);
    }

    public function test_update_error()
    {
        $this->prepare_update_error();
        $this->expectException(UniqueConstraintViolationException::class);
        $this->run_schema();
    }

    public function test_update_error_force()
    {
        $this->prepare_update_error();
        $this->execute_sql('ALTER TABLE member DROP COLUMN extra');

        $output = $this->run_schema(['--force' => true]);
        $this->assertStringContainsString('constraint violation', $output);
        $this->assertStringContainsString('Done', $output);
        $this->assertNull($this->get_guid_index('grp'));
        // the failing statement must not keep the others from being executed
        $this->assertContains('extra', $this->get_columns('member'));
    }
}
