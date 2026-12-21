<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\synchronizer;

use midgard\portable\api\dbobject;
use midgard\portable\api\repligard as entry;
use midgard\portable\storage\connection;
use midgard\portable\storage\objectmanager;
use midgard\portable\storage\interfaces\metadata;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps the repligard table in sync with the objects' lifecycle
 *
 * The subscriber decides when the track_*() methods run; this class decides what is written
 *
 * @internal
 */
class repligard
{
    const ACTION_NONE = 0;
    const ACTION_DELETE = 1;
    const ACTION_PURGE = 2;
    const ACTION_CREATE = 3;
    const ACTION_UPDATE = 4;

    /**
     * Updates to write once the entity's own query has run. The guid is stored,
     * since in postRemove the row is already deleted, so e.g. proxy init
     * would not be possible anymore
     *
     * @var \WeakMap<dbobject, array{0: int, 1: string}> action and guid
     */
    private \WeakMap $pending;

    public function __construct()
    {
        $this->pending = new \WeakMap;
    }

    /**
     * Generate a new GUID
     */
    public static function generate_guid() : string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * For scheduled insertions in onFlush: generates the entity's guid unless one was
     * set before, and persists the entry, so that it is inserted in the same flush
     */
    public function track_create(dbobject $entity, EntityManagerInterface $em) : void
    {
        if ($entity instanceof entry) {
            return;
        }
        if (empty($entity->guid)) {
            $entity_cm = $em->getClassMetadata(get_class($entity));
            // not set_guid(): only mgdobject has it, and it resets the connection's error
            $entity_cm->setFieldValue($entity, 'guid', self::generate_guid());
            $em->getUnitOfWork()->recomputeSingleEntityChangeSet($entity_cm, $entity);
        }
        $om = new objectmanager($em);
        $cm = $em->getClassMetadata(connection::get_fqcn('midgard_repligard'));
        $entry = $om->new_instance($cm->getName());
        $entry->typename = $em->getClassMetadata(get_class($entity))->getReflectionClass()->getShortName();
        $entry->guid = $entity->guid;
        $entry->object_action = self::ACTION_CREATE;
        $em->persist($entry);
        $em->getUnitOfWork()->computeChangeSet($cm, $entry);
    }

    /**
     * For scheduled updates in onFlush. Must run before the revision is incremented
     *
     * @param array $changeset The entity's change set from the UnitOfWork
     */
    public function track_update(metadata&dbobject $entity, array $changeset) : void
    {
        // We only need to update repligard if we're coming from create (revision 0)
        // or if we delete/undelete
        if (array_key_exists('metadata_deleted', $changeset) || $entity->metadata_revision == 0)  {
            $action = $entity->{metadata::DELETED_FIELD} ? self::ACTION_DELETE : self::ACTION_UPDATE;
            $this->pending[$entity] = [$action, $entity->guid];
        }
    }

    /**
     * For scheduled deletions in onFlush, while the row is still there.
     * An uninitialized proxy must be loaded first, with the softdelete filter off
     * (see subscriber::on_remove()): loading it on access would fail for deleted objects
     */
    public function track_remove(dbobject $entity) : void
    {
        if (!$entity instanceof entry) {
            $this->pending[$entity] = [self::ACTION_PURGE, $entity->guid];
        }
    }

    /**
     * For postUpdate/postRemove: they run inside the flush transaction (unlike onFlush),
     * so the write is committed or rolled back together with the entity itself
     */
    public function write_pending(dbobject $entity, EntityManagerInterface $em) : void
    {
        if (isset($this->pending[$entity])) {
            [$action, $guid] = $this->pending[$entity];
            unset($this->pending[$entity]);

            self::update_db($em, [$guid], $action);
            self::sync_em($em, [$guid], $action);
        }
    }

    /**
     * Set the action of the given guids' entries in the database
     *
     * @param string[] $guids
     */
    public static function update_db(EntityManagerInterface $em, array $guids, int $action) : void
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
     * Keep already managed entries in sync with update_db(), so that they don't return a stale value
     *
     * @param string[] $guids
     */
    public static function sync_em(EntityManagerInterface $em, array $guids, int $action) : void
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
}
