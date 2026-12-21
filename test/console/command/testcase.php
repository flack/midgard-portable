<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test\console\command;

use midgard\portable\console\command\schema;
use midgard\portable\driver;
use midgard\portable\storage\connection;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Command\Command;

/**
 * Base for tests of the DB commands. They need a database that survives multiple connections (so in-memory
 * won't do), and they need it for themselves, because --delete drops all tables that are not part of the schema
 */
abstract class testcase extends \midgard\portable\test\testcase
{
    private const VARDIR = TESTDIR . '__output/commandtest/var';

    protected bool $legacy_sql_mode = false;

    protected function setUp() : void
    {
        $this->reset_db(true);
    }

    protected function tearDown() : void
    {
        // run_schema() and the schema command disable this, and leaving it off
        // would keep all following tests from connecting to their own DB
        connection::set_autostart(true);
        $this->reset_db(false);
    }

    private function get_db_config() : array
    {
        $config = ['driver' => 'pdo_sqlite'];
        if ($db = getenv('DB')) {
            $config = require TESTDIR . $db . '.inc';
        }
        if ($config['driver'] === 'pdo_sqlite') {
            return ['driver' => 'pdo_sqlite', 'path' => self::VARDIR . '/test.sqlite'];
        }
        $config['dbname'] .= '_schema';
        if ($this->legacy_sql_mode) {
            // Legacy Midgard databases contain zero dates, which MySQL rejects in strict mode
            // PDO::MYSQL_ATTR_INIT_COMMAND is deprecated since PHP 8.5, Pdo\Mysql only exists since 8.4
            $init_command = class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_INIT_COMMAND : \PDO::MYSQL_ATTR_INIT_COMMAND;
            $config['driverOptions'][$init_command] = "SET SESSION sql_mode = ''";
        }
        return $config;
    }

    private function reset_db(bool $create)
    {
        $config = $this->get_db_config();
        if (isset($config['path'])) {
            if (file_exists($config['path'])) {
                unlink($config['path']);
            }
            return;
        }
        $dbname = $config['dbname'];
        unset($config['dbname']);
        $configuration = new Configuration;
        $configuration->setSchemaManagerFactory(new DefaultSchemaManagerFactory);
        $conn = DriverManager::getConnection($config, $configuration);
        $conn->executeStatement('DROP DATABASE IF EXISTS ' . $dbname);
        if ($create) {
            $conn->executeStatement('CREATE DATABASE ' . $dbname);
        }
        $conn->close();
    }

    /**
     * Runs the schema command against the test database
     */
    protected function run_schema(array $options = [], int $verbosity = OutputInterface::VERBOSITY_NORMAL) : string
    {
        connection::set_autostart(false);
        $this->initialize();

        $command = new schema;
        $command->connected = true;
        return $this->run_command($command, $options, $verbosity);
    }

    protected function initialize()
    {
        $driver = new driver([TESTDIR . '__files/membership/'], self::VARDIR, 'schemaUpdateTest');
        connection::initialize($driver, $this->get_db_config(), true);
    }

    protected function run_command(Command $command, array $options, int $verbosity = OutputInterface::VERBOSITY_NORMAL) : string
    {
        $output = new BufferedOutput($verbosity);
        $this->assertSame(Command::SUCCESS, $command->run(new ArrayInput($options), $output));
        return $output->fetch();
    }

    protected function execute_sql(string ...$statements)
    {
        foreach ($statements as $sql) {
            connection::get_em()->getConnection()->executeStatement($sql);
        }
    }

    protected function create_group(string $name = 'test')
    {
        $group = $this->make_object('midgard_group');
        $group->name = $name;
        $group->city = 'Berlin';
        $group->phone = 'stale';
        $this->assert_api('create', $group);
    }
}
