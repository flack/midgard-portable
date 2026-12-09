<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/lgpl.html GNU Lesser General Public License
 */

namespace midgard\portable\console\command;

use midgard\portable\console\emprovider;
use midgard\portable\storage\type\datetime;
use Doctrine\DBAL\Connection;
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
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ignore errors from DB');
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
}
