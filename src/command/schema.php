<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/lgpl.html GNU Lesser General Public License
 */

namespace midgard\portable\command;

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
use Symfony\Component\Console\Input\InputOption;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\SchemaDiff;
use Doctrine\DBAL\Schema\Schema as dbal_schema;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * (Re)generate mapping information from MgdSchema XMLs
 */
class schema extends Command
{
    public bool $connected = false;

    private readonly emprovider $provider;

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
        $force = $input->getOption('force');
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
                if (!$force) {
                    throw $e;
                }
                $output->writeln('<error>' . $e->getMessage() . '</>');
            }
        }
        if (!empty($to_update)) {
            $delete = $input->getOption('delete');
            $this->process_updates($from, $to_update, $output, $force, $delete);
        }
        $i = $this->generate_proxyfiles($cms);
        $output->writeln('Generated <info>' . $i . '</> proxies');

        $output->writeln('Done');
        return Command::SUCCESS;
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
        self::normalize_binary_columns($from);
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
     * Midgard stored empty links as 0, while Doctrine uses NULL
     *
     * Returns the number of updated rows
     */
    public static function normalize_links(ClassMetadata $cm) : int
    {
        $em = connection::get_em();
        $conn = $em->getConnection();
        $platform = $conn->getDatabasePlatform();
        $quoter = $em->getConfiguration()->getQuoteStrategy();
        $table = $quoter->getTableName($cm, $platform);
        $count = 0;

        foreach ($cm->getAssociationNames() as $name) {
            if (   $cm->isIdentifier($name)
                || !$cm->isAssociationWithSingleJoinColumn($name)) {
                continue;
            }
            $join_column = $cm->getAssociationMapping($name)['joinColumns'][0];
            $column = $quoter->getJoinColumnName($join_column, $cm, $platform);
            $count += (int) $conn->executeStatement('UPDATE ' . $table . ' SET ' . $column . ' = NULL WHERE ' . $column . ' = 0');
        }
        return $count;
    }

    /**
     * Binary columns are identified by comment in the schema, but have a collation in the database. Its
     * name depends on table charset and DB version, so we reduce it to the comment for comparing
     */
    private static function normalize_binary_columns(dbal_schema $schema)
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

    private function process_updates(dbal_schema $from, array $to_update, OutputInterface $output, $force, $delete)
    {
        $em = connection::get_em();
        $conn = $em->getConnection();
        $tool = new SchemaTool($em);
        $to = $tool->getSchemaFromMetadata($to_update);

        $diff = self::diff($from, $to, $delete);

        $sql = $conn->getDatabasePlatform()->getAlterSchemaSQL($diff);

        if (!empty($sql)) {
            $this->execute_updates($sql, $output, $force);
        }

        $normalized = 0;
        foreach ($to_update as $cm) {
            try {
                $normalized += self::normalize_links($cm);
            } catch (\Exception $e) {
                if (!$force) {
                    throw $e;
                }
                $output->writeln('<error>' . $e->getMessage() . '</error>');
            }
        }
        if ($normalized > 0) {
            $output->writeln('Converted <info>' . $normalized . '</info> empty links from 0 to NULL');
        }
    }

    private function execute_updates(array $sql, OutputInterface $output, bool $force)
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
                if (!$force) {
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
