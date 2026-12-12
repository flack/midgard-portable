<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test\console\command;

use midgard\portable\console\command\normalize;
use midgard\portable\storage\connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

class normalizeTest extends testcase
{
    /**
     * Runs the normalize-db command against the test database
     */
    private function run_normalize(array $options = []) : string
    {
        connection::set_autostart(true);
        $this->initialize();
        return $this->run_command(new normalize, $options);
    }

    public function test_charsets_are_converted()
    {
        $this->run_schema();
        $conn = connection::get_em()->getConnection();
        if (!$conn->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->assertStringContainsString('only supported on MySQL', $this->run_normalize(['--charset' => true]));
            return;
        }
        $this->execute_sql(
            'ALTER TABLE grp CONVERT TO CHARACTER SET latin1',
            "ALTER TABLE grp ADD bin_field VARCHAR(10) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL DEFAULT 'x' COMMENT 'test'",
            'ALTER TABLE person CONVERT TO CHARACTER SET utf8mb3'
        );

        $this->assertStringNotContainsString('Converted', $this->run_normalize());
        $output = $this->run_normalize(['--charset' => true]);
        $this->assertStringContainsString('Converted 2 tables to charset utf8mb4', $output);

        $collations = $conn->fetchAllKeyValue(
            "SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('grp', 'person')"
        );
        foreach ($collations as $collation) {
            $this->assertStringStartsWith('utf8mb4_', $collation);
        }
        $column = $conn->fetchAssociative(
            "SELECT COLLATION_NAME, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'grp' AND COLUMN_NAME = 'bin_field'"
        );
        $this->assertSame(['COLLATION_NAME' => 'utf8mb4_bin', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => 'x', 'COLUMN_COMMENT' => 'test'], $column);

        $this->assertStringNotContainsString('charset', $this->run_schema());
        $this->assertStringNotContainsString('Converted', $this->run_normalize(['--charset' => true]));
    }

    public function test_legacy_empty_links_are_normalized()
    {
        $this->run_schema();
        $this->create_group('test1');
        $this->create_group('test2');
        $this->execute_sql(
            'UPDATE grp SET owner = 0',
            // deleted objects have to be converted, too
            "UPDATE grp SET metadata_deleted = 1 WHERE name = 'test2'"
        );
        $conn = connection::get_em()->getConnection();
        if ($conn->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            // Simulate legacy Midgard
            $this->execute_sql('ALTER TABLE grp MODIFY owner INT(11) NOT NULL DEFAULT 0');
        }

        $this->run_schema();
        $output = $this->run_normalize();
        $this->assertStringContainsString('Converted 2 empty links', $output);
        $this->assertSame(2, (int) $conn->fetchOne('SELECT COUNT(*) FROM grp WHERE owner IS NULL'));

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_group'));
        $qb->add_constraint('owner', '=', 0);
        $results = $qb->execute();
        $this->assertCount(1, $results);
        $this->assertSame(0, $results[0]->owner);

        $this->assertStringNotContainsString('Converted', $this->run_normalize());
    }

    public function test_legacy_empty_datetimes_are_normalized()
    {
        $this->legacy_sql_mode = true;
        $this->run_schema();
        $this->create_group('test1');
        $this->create_group('test2');
        $this->execute_sql(
            "UPDATE grp SET metadata_locked = '0000-00-00 00:00:00', metadata_approved = '0000-00-00 00:00:00'",
            // deleted objects have to be converted, too
            "UPDATE grp SET metadata_deleted = 1 WHERE name = 'test2'"
        );
        $conn = connection::get_em()->getConnection();
        if ($conn->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            // Simulate legacy Midgard
            $this->execute_sql("ALTER TABLE grp MODIFY metadata_locked DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00'");
        }

        $this->run_schema();
        $output = $this->run_normalize();
        $this->assertStringContainsString('Converted 4 empty datetimes', $output);
        $conn = connection::get_em()->getConnection();
        $this->assertSame(2, (int) $conn->fetchOne("SELECT COUNT(*) FROM grp WHERE metadata_locked = '0001-01-01 00:00:00' AND metadata_approved = '0001-01-01 00:00:00'"));

        $group = $this->make_object('midgard_group');
        $group->get_by_id((int) $conn->fetchOne('SELECT MIN(id) FROM grp'));
        $this->assertSame('0001-01-01 00:00:00', $group->metadata->locked->format('Y-m-d H:i:s'));

        $this->assertStringNotContainsString('Converted', $this->run_normalize());
    }
}
