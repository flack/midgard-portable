<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/lgpl.html GNU Lesser General Public License
 */

namespace midgard\portable\console\command;

use midgard\portable\console\emprovider;
use midgard\portable\storage\connection;
use midgard\portable\classgenerator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Question\Question;
use midgard_storage;
use midgard_connection;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Symfony\Component\Console\Input\InputOption;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\SchemaDiff;
use Doctrine\DBAL\Schema\Schema as dbal_schema;

/**
 * (Re)generate mapping information from MgdSchema XMLs
 */
class schema extends Command
{
    public bool $connected = false;

    private readonly emprovider $provider;

    private bool $force = false;

    public function __construct(?emprovider $provider = null)
    {
        $this->provider = $provider ?? new emprovider;
        parent::__construct();
    }

    protected function configure() : void
    {
        $this->setName('schema')
            ->setDescription('(Re)generate mapping information from MgdSchema XMLs')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ignore errors from DB')
            ->addOption('delete', null, InputOption::VALUE_NONE, 'Delete columns/tables that are not defined in mgdschema');
    }

    protected function execute(InputInterface $input, OutputInterface $output) : int
    {
        if (!$this->connected) {
            $path = $this->provider->find_config();
            if ($path === null) {
                $dialog = $this->getHelper('question');
                $path = $dialog->ask($input, $output, new Question('<question>Enter path to config file</>'));
            }
            if (!file_exists($path)) {
                throw new \RuntimeException('Config file ' . $path . ' not found');
            }
            //we have to delay startup so that we can delete the entity class file before it gets included
            connection::set_autostart(false);
            emprovider::load_config($path);
        }

        $mgd_config = midgard_connection::get_instance()->config;
        $mgdschema_file = $mgd_config->vardir . '/mgdschema_classes.php';
        if (   file_exists($mgdschema_file)
            && !unlink($mgdschema_file)) {
            throw new \RuntimeException('Could not unlink ' . $mgdschema_file);
        }
        if (connection::get_parameter('dev_mode') !== true) {
            $driver = connection::get_parameter('driver');
            $classgenerator = new classgenerator($driver->get_manager(), $mgdschema_file);
            $classgenerator->write($driver->get_namespace());
        }
        if (!file_exists($mgd_config->blobdir . '/0/0')) {
            $mgd_config->create_blobdir();
        }
        connection::startup();
        $em = connection::get_em();
        connection::invalidate_cache();
        $cms = $em->getMetadataFactory()->getAllMetadata();

        // create storage
        if (    !midgard_storage::create_base_storage()
             && midgard_connection::get_instance()->get_error_string() != 'MGD_ERR_OK') {
            throw new \Exception("Failed to create base database structures" . midgard_connection::get_instance()->get_error_string());
        }
        $this->force = $input->getOption('force');
        $to_update = [];
        $to_create = [];

        $sm = $em->getConnection()->createSchemaManager();
        // This has to be read before creating new tables, since they are not part of $to_update,
        // so --delete would consider them obsolete
        $from = $sm->introspectSchema();
        foreach ($cms as $cm) {
            if ($sm->tablesExist([$cm->getTableName()])) {
                $to_update[] = $cm;
            } else {
                $to_create[] = $cm;
            }
        }

        if (!empty($to_create)) {
            $output->writeln('Creating <info>' . count($to_create) . '</> new tables');
            $tool = new SchemaTool($em);
            try {
                $tool->createSchema($to_create);
            } catch (\Exception $e) {
                if (!$this->force) {
                    throw $e;
                }
                $output->writeln('<error>' . $e->getMessage() . '</>');
            }
        }
        if (!empty($to_update)) {
            $delete = $input->getOption('delete');
            $this->process_updates($from, $to_update, $output, $delete);
        }
        $i = $this->generate_proxyfiles($cms);
        $output->writeln('Generated <info>' . $i . '</> proxies');
        $this->check_charsets($cms, $output);

        $output->writeln('Done');
        return Command::SUCCESS;
    }

    /**
     * Check if table charsets differs from the connection's
     */
    private function check_charsets(array $cms, OutputInterface $output)
    {
        $conn = connection::get_em()->getConnection();
        if (!$conn->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return;
        }
        $connection_charset = $conn->fetchOne('SELECT @@character_set_connection');
        $tables = array_unique(array_map(fn(ClassMetadata $cm) => $cm->getTableName(), $cms));
        $collations = $conn->fetchAllKeyValue(
            'SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?)',
            [$tables],
            [ArrayParameterType::STRING]
        );

        $mismatches = [];
        foreach ($collations as $table => $collation) {
            $charset = strtok((string) $collation, '_');
            if (strtolower($charset) !== strtolower($connection_charset)) {
                $mismatches[$charset][] = $table;
            }
        }
        if (empty($mismatches)) {
            return;
        }
        ksort($mismatches);
        $output->writeln('<comment>Connection charset ' . $connection_charset . ' does not match the one in these tables:</comment>');
        foreach ($mismatches as $charset => $names) {
            sort($names);
            $output->writeln('  ' . $charset . ': ' . implode(', ', $names));
        }
        $output->writeln('<comment>To remove this note, set "charset" in the DB config, or convert the tables</comment>');
    }

    private function generate_proxyfiles(array $cms) : int
    {
        $em = connection::get_em();
        return $em->getProxyFactory()->generateProxyClasses($cms);
    }

    /**
     * Since we normally don't delete old columns, we have to disable DBAL's renaming
     * detection, because otherwise a new column might just reuse an outdated one (keeping the values)
     */
    public static function diff(dbal_schema $from, dbal_schema $to, bool $delete = false) : SchemaDiff
    {
        self::modify_binary_columns($from);
        $comparator = connection::get_em()->getConnection()->createSchemaManager()->createComparator();
        $diff = $comparator->compareSchemas($from, $to);

        foreach ($diff->changedTables as $changed_table) {
            if (!empty($changed_table->renamedColumns)) {
                if (empty($changed_table->addedColumns)) {
                    $changed_table->addedColumns = [];
                }

                foreach ($changed_table->renamedColumns as $name => $column) {
                    $changed_table->addedColumns[$column->getName()] = $column;
                    $changed_table->removedColumns[$name] = new Column($name, $column->getType());
                }
                $changed_table->renamedColumns = [];
            }
            if (!$delete) {
                $changed_table->removedColumns = [];
            }
        }
        if (!$delete) {
            $diff->removedTables = [];
        }
        return $diff;
    }

    /**
     * Binary columns are identified by comment in the schema, but have a collation in the database. Its
     * name depends on table charset and DB version, so we reduce it to the comment for comparing
     */
    private static function modify_binary_columns(dbal_schema $schema)
    {
        foreach ($schema->getTables() as $table) {
            foreach ($table->getColumns() as $column) {
                if ($column->getComment() !== 'BINARY') {
                    continue;
                }
                $options = $column->getPlatformOptions();
                if (str_ends_with($options['collation'] ?? '', '_bin')) {
                    unset($options['collation'], $options['charset']);
                    $column->setPlatformOptions($options);
                } else {
                    // the collation got lost, so make sure that the column is updated
                    $column->setComment(null);
                }
            }
        }
    }

    private function process_updates(dbal_schema $from, array $to_update, OutputInterface $output, $delete)
    {
        $em = connection::get_em();
        $conn = $em->getConnection();
        $tool = new SchemaTool($em);
        $to = $tool->getSchemaFromMetadata($to_update);

        $diff = self::diff($from, $to, $delete);

        $sql = $conn->getDatabasePlatform()->getAlterSchemaSQL($diff);

        if (!empty($sql)) {
            $this->execute_updates($sql, $output);
        }
    }

    private function execute_updates(array $sql, OutputInterface $output)
    {
        $conn = connection::get_em()->getConnection();
        $output->writeln('Executing <info>' . count($sql) . '</info> updates');
        $progress = new ProgressBar($output);
        $progress->start(count($sql));

        foreach ($sql as $sql_line) {
            if ($output->getVerbosity() >= OutputInterface::VERBOSITY_VERBOSE) {
                $progress->clear();
                $output->writeln(' Executing <info>' . $sql_line . '</info>');
                $progress->display();
            }
            try {
                $conn->executeQuery($sql_line);
            } catch (\Exception $e) {
                if (!$this->force) {
                    throw $e;
                }
                $progress->clear();
                $output->writeln('<error>' . $e->getMessage() . '</error>');
                $progress->display();
            }

            $progress->advance();
        }
        $progress->finish();
        $output->writeln('');
    }
}
