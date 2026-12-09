<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/lgpl.html GNU Lesser General Public License
 */

namespace midgard\portable\console\command;

use midgard\portable\console\emprovider;
use midgard\portable\storage\type\datetime;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Convert values written by legacy Midgard to what midgard-portable expects
 *
 * This only has to run once per database, after the schema command (which makes link columns nullable).
 * It uses plain SQL, so soft-deleted rows get converted, too
 */
class normalize extends Command
{
    private bool $force = false;

    private Connection $conn;

    public function __construct(private readonly emprovider $provider = new emprovider)
    {
        parent::__construct();
    }

    protected function configure() : void
    {
        $this->setName('normalize-db')
            ->setDescription('Convert legacy Midgard values (0 in empty links, 0000-00-00 00:00:00 in empty datetimes)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ignore errors from DB')
            ->addOption('charset', null, InputOption::VALUE_NONE, 'Convert tables to the connection charset (MySQL only)');
    }

    protected function execute(InputInterface $input, OutputInterface $output) : int
    {
        $this->force = $input->getOption('force');
        $em = $this->provider->getDefaultManager();
        $this->conn = $em->getConnection();
        $cms = $em->getMetadataFactory()->getAllMetadata();

        $normalized = $this->normalize($cms, $output, $this->normalize_links(...));
        if ($normalized > 0) {
            $output->writeln('Converted <info>' . $normalized . '</info> empty links from 0 to NULL');
        }
        $normalized = $this->normalize($cms, $output, $this->normalize_datetimes(...));
        if ($normalized > 0) {
            $output->writeln('Converted <info>' . $normalized . '</info> empty datetimes from 0000-00-00 00:00:00 to 0001-01-01 00:00:00');
        }
        if ($input->getOption('charset')) {
            $this->convert_charsets($cms, $output);
        }
        $output->writeln('Done');
        return Command::SUCCESS;
    }

    private function normalize(array $cms, OutputInterface $output, callable $callback) : int
    {
        $normalized = 0;
        foreach ($cms as $cm) {
            try {
                $normalized += $callback($cm);
            } catch (\Exception $e) {
                if (!$this->force) {
                    throw $e;
                }
                $output->writeln('<error>' . $e->getMessage() . '</error>');
            }
        }
        return $normalized;
    }

    /**
     * Midgard stored empty links as 0, while Doctrine uses NULL
     *
     * @return int The number of updated rows
     */
    private function normalize_links(ClassMetadata $cm) : int
    {
        $count = 0;
        $table = $this->conn->quoteIdentifier($cm->getTableName());
        foreach ($cm->getAssociationNames() as $name) {
            if (   $cm->isIdentifier($name)
                || !$cm->isAssociationWithSingleJoinColumn($name)) {
                continue;
            }
            $column = $this->conn->quoteIdentifier($cm->getSingleAssociationJoinColumnName($name));
            $count += $this->conn->executeStatement('UPDATE ' . $table . ' SET ' . $column . ' = NULL WHERE ' . $column . ' = 0');
        }
        return $count;
    }

    /**
     * Midgard 1 stored empty datetimes as 0000-00-00 00:00:00, while we use 0001-01-01 00:00:00
     *
     * @return int The number of updated rows
     */
    private function normalize_datetimes(ClassMetadata $cm) : int
    {
        $count = 0;
        $table = $this->conn->quoteIdentifier($cm->getTableName());
        foreach ($cm->getFieldNames() as $name) {
            if ($cm->getTypeOfField($name) !== Types::DATETIME_MUTABLE) {
                continue;
            }
            // MySQL in strict mode rejects the zero date as a datetime value (even in WHERE),
            // so we compare it as a string instead
            $column = $this->conn->quoteIdentifier($cm->getColumnName($name));
            $count += $this->conn->executeStatement(
                'UPDATE ' . $table . ' SET ' . $column . ' = ? WHERE CAST(' . $column . ' AS CHAR) = ?',
                [datetime::DEFAULT_DATE, '0000-00-00 00:00:00']
            );
        }
        return $count;
    }

    /**
     * Find tables whose charset differs from the connection's
     *
     * @return array<string, string> table name => charset, sorted by name
     */
    public static function get_charset_mismatches(Connection $conn, array $cms) : array
    {
        if (!$conn->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return [];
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
                $mismatches[$table] = $charset;
            }
        }
        ksort($mismatches);
        return $mismatches;
    }

    private function convert_charsets(array $cms, OutputInterface $output)
    {
        if (!$this->conn->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $output->writeln('<comment>Charset conversion is only supported on MySQL</comment>');
            return;
        }
        $charset = $this->conn->fetchOne('SELECT @@character_set_connection');
        $converted = 0;
        foreach (array_keys(self::get_charset_mismatches($this->conn, $cms)) as $table) {
            try {
                foreach ($this->get_convert_sql($table, $charset) as $sql) {
                    $this->conn->executeStatement($sql);
                }
                $converted++;
            } catch (\Exception $e) {
                if (!$this->force) {
                    throw $e;
                }
                $output->writeln('<error>' . $e->getMessage() . '</error>');
            }
        }
        if ($converted > 0) {
            $output->writeln('Converted <info>' . $converted . '</info> tables to charset ' . $charset);
        }
    }

    /**
     * CONVERT TO CHARACTER SET resets all column collations to the charset's default,
     * and a MODIFY in the same ALTER TABLE doesn't prevent that. So binary columns
     * get their _bin collation back in a separate statement
     *
     * @return string[]
     */
    private function get_convert_sql(string $table, string $charset) : array
    {
        $platform = $this->conn->getDatabasePlatform();
        $quoted_table = $this->conn->quoteIdentifier($table);
        $modify = [];
        foreach ($this->conn->createSchemaManager()->introspectTable($table)->getColumns() as $column) {
            $options = $column->getPlatformOptions();
            if (   !str_ends_with($options['collation'] ?? '', '_bin')
                // ENUM and SET are introspected as string (see storage\manager\mysql), so we can't redeclare them
                || preg_match('/^(enum|set)\(/i', (string) $column->getComment())) {
                continue;
            }
            $column->setPlatformOptions(['charset' => $charset, 'collation' => $charset . '_bin'] + $options);
            $modify[] = 'MODIFY ' . $platform->getColumnDeclarationSQL($column->getQuotedName($platform), $column->toArray());
        }
        $sql = ['ALTER TABLE ' . $quoted_table . ' CONVERT TO CHARACTER SET ' . $charset];
        if ($modify) {
            $sql[] = 'ALTER TABLE ' . $quoted_table . ' ' . implode(', ', $modify);
        }
        return $sql;
    }
}
