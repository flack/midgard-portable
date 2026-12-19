<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage;

use midgard\portable\storage\interfaces\metadata;
use midgard\portable\storage\manager\comparator;
use midgard\portable\api\dbobject;
use midgard\portable\api\repligard;
use midgard\portable\api\attachment;
use midgard\portable\api\blob;
use Doctrine\Common\EventSubscriber;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Doctrine\ORM\Events;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\Tools\ToolEvents;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;

/**
 * @internal
 */
class subscriber implements EventSubscriber
{
    const ACTION_NONE = 0;
    const ACTION_DELETE = 1;
    const ACTION_PURGE = 2;
    const ACTION_CREATE = 3;
    const ACTION_UPDATE = 4;

    /**
     * Repligard updates to write once the entity's own query has run. The guid is
     * stored, since in postRemove the row is already deleted, so e.g. proxy init
     * would not be possible anymore
     *
     * @var \WeakMap<dbobject, array{0: int, 1: string}> action and guid
     */
    private \WeakMap $repligard_updates;

    public function __construct()
    {
        $this->repligard_updates = new \WeakMap;
    }

    public function onFlush(OnFlushEventArgs $args)
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            $this->on_create($entity, $em);
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            $this->on_update($entity, $em);
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            $this->on_remove($entity, $em);
        }
    }

    private function on_create(dbobject $entity, EntityManagerInterface $em)
    {
        $cm = $em->getClassMetadata(get_class($entity));
        if (!($entity instanceof repligard)) {
            if (empty($entity->guid)) {
                $entity->set_guid(connection::generate_guid());
                $em->getUnitOfWork()->recomputeSingleEntityChangeSet($cm, $entity);
            }

            $om = new objectmanager($em);
            $repligard_cm = $em->getClassMetadata(connection::get_fqcn('midgard_repligard'));
            $repligard_entry = $om->new_instance($repligard_cm->getName());
            $repligard_entry->typename = $cm->getReflectionClass()->getShortName();
            $repligard_entry->guid = $entity->guid;
            $repligard_entry->object_action = self::ACTION_CREATE;
            $em->persist($repligard_entry);
            $em->getUnitOfWork()->computeChangeSet($repligard_cm, $repligard_entry);
        }

        if ($entity instanceof metadata) {
            // bypass __set(), since created and creator are read-only in the API
            $cm->setFieldValue($entity, 'metadata_created', new \midgard_datetime());
            // we copy here instead of creating a new, because otherwise we might have
            // a one second difference if the code runs at the right millisecond
            $entity->metadata_revised = $entity->metadata_created;
            if ($user = connection::get_user()) {
                $cm->setFieldValue($entity, 'metadata_creator', $user->person);
                $entity->metadata_revisor = $user->person;
            }
            $entity->metadata_size = $this->calculate_size($cm, $entity);
            $em->getUnitOfWork()->recomputeSingleEntityChangeSet($cm, $entity);
        }
    }

    private function on_update(dbobject $entity, EntityManagerInterface $em)
    {
        if ($entity instanceof metadata) {
            $cs = $em->getUnitOfWork()->getEntityChangeSet($entity);
            // We only need to update repligard if we're coming from create (revision 0)
            // or if we delete/undelete
            if (array_key_exists('metadata_deleted', $cs) || $entity->metadata_revision == 0)  {
                $action = $entity->{metadata::DELETED_FIELD} ? self::ACTION_DELETE : self::ACTION_UPDATE;
                $this->repligard_updates[$entity] = [$action, $entity->guid];
            }

            $cm = $em->getClassMetadata(get_class($entity));
            $entity->metadata_revised = new \midgard_datetime();
            $entity->metadata_revision++;
            if ($user = connection::get_user()) {
                $entity->metadata_revisor = $user->person;
            }
            $entity->metadata_size = $this->calculate_size($cm, $entity);
            $em->getUnitOfWork()->recomputeSingleEntityChangeSet($cm, $entity);
        }
    }

    private function on_remove(dbobject $entity, EntityManagerInterface $em)
    {
        if ($entity instanceof repligard) {
            return;
        }
        // Load an uninitialized proxy while its row is still there
        $uow = $em->getUnitOfWork();
        if ($uow->isUninitializedObject($entity)) {
            $filters = $em->getFilters();
            if ($was_enabled = $filters->isEnabled('softdelete')) {
                $filters->disable('softdelete');
            }
            try {
                $uow->initializeObject($entity);
            } finally {
                if ($was_enabled) {
                    $filters->enable('softdelete');
                }
            }
        }
        $this->repligard_updates[$entity] = [self::ACTION_PURGE, $entity->guid];
    }

    /**
     * Runs inside the flush transaction (unlike onFlush), so the repligard write
     * is committed or rolled back together with the entity itself
     */
    public function postUpdate(LifecycleEventArgs $args)
    {
        $this->process_repligard($args->getObject(), $args->getObjectManager());
    }

    public function postRemove(LifecycleEventArgs $args)
    {
        $this->process_repligard($args->getObject(), $args->getObjectManager());
    }

    private function process_repligard(dbobject $entity, EntityManagerInterface $em)
    {
        if (isset($this->repligard_updates[$entity])) {
            [$action, $guid] = $this->repligard_updates[$entity];
            unset($this->repligard_updates[$entity]);

            self::update_repligard($em, [$guid], $action);
            self::sync_repligard_em($em, [$guid], $action);
        }
    }

    /**
     * Set the action of the given guids' repligard entries in the database
     *
     * @param string[] $guids
     */
    public static function update_repligard(EntityManagerInterface $em, array $guids, int $action) : void
    {
        $em->createQueryBuilder()
            ->update(connection::get_fqcn('midgard_repligard'), 'r')
            ->set('r.object_action', ':action')
            ->where('r.guid IN (:guids)')
            ->setParameter('action', $action)
            ->setParameter('guids', $guids)
            ->getQuery()
            ->execute();
    }

    /**
     * Keep already managed repligard entries in sync with update_repligard(),
     * so that they don't return a stale value
     *
     * @param string[] $guids
     */
    public static function sync_repligard_em(EntityManagerInterface $em, array $guids, int $action) : void
    {
        $rootname = $em->getClassMetadata(connection::get_fqcn('midgard_repligard'))->rootEntityName;
        $uow = $em->getUnitOfWork();
        foreach ($guids as $guid) {
            if ($entry = $uow->tryGetById($guid, $rootname)) {
                $entry->object_action = $action;
                $uow->setOriginalEntityProperty(spl_object_id($entry), 'object_action', $action);
            }
        }
    }

    private function calculate_size(ClassMetadata $cm, metadata $entity) : int
    {
        $size = 0;
        foreach ($cm->getAssociationNames() as $name) {
            if ($cm->midgard['links_as_entities']) {
                $size += strlen($entity->$name?->id ?? '');
            } else {
                $size += strlen($entity->$name);
            }
        }
        foreach ($cm->getFieldNames() as $name) {
            match ($cm->fieldMappings[$name]['type']) {
                Types::DATETIME_MUTABLE => $size += 19, // Y-m-d H:i:s
                Types::DATE_MUTABLE => $size += 10, // Y-m-d
                default => $size += strlen($entity->$name),
            };
        }
        if ($entity instanceof attachment && $entity->location !== '') {
            $path = (new blob($entity))->get_path();
            // Theoretically the blob can be written more than once in the same request,
            // so we can't trust the stat cache, see https://bugs.php.net/bug.php?id=72666
            if (PHP_VERSION_ID < 80319 || (PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 80405)) {
                clearstatcache();
            }
            if (is_file($path)) {
                $size += filesize($path);
            }
        }
        return $size;
    }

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
            self::limit_index_lengths($table);
        }
    }

    /**
     * Explicitly use the prefix length MySQL would pick for overlong MyISAM indexes in non-strict mode,
     * since in strict mode, it refuses to create them
     *
     * @see comparator::get_truncated_length()
     */
    public static function limit_index_lengths(Table $table)
    {
        $default_charset = connection::get_em()->getConnection()->getParams()['charset'] ?? null;
        foreach ($table->getIndexes() as $index) {
            if (   empty($index->getOptions()['lengths'][0])
                && $length = comparator::get_truncated_length($table, $index, $default_charset)) {
                comparator::set_index_length($table, $index, $length);
            }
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
            Events::onFlush,
            Events::postUpdate,
            Events::postRemove,
            ToolEvents::postGenerateSchemaTable
        ];
    }
}
