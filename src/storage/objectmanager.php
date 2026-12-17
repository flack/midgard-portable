<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage;

use midgard\portable\api\dbobject;
use midgard\portable\api\error\exception;
use midgard\portable\storage\interfaces\metadata;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\UnitOfWork;
use Doctrine\ORM\Proxy\DefaultProxyClassNameResolver;
use midgard_datetime;

/**
 * @internal
 */
class objectmanager
{
    private readonly EntityManager $em;

    public function __construct(EntityManager $em)
    {
        $this->em = $em;
    }

    public function create(dbobject $entity)
    {
        foreach ($this->em->getClassMetadata(get_class($entity))->getAssociationNames() as $name) {
            if (!empty($entity->$name)) {
                //This makes sure that we don't have stale references
                $entity->$name = $entity->$name;
            }
        }

        //workaround for possible oid collisions in UnitOfWork
        //see https://github.com/doctrine/orm/issues/3037
        if ($this->em->getUnitOfWork()->getEntityState($entity) != UnitOfWork::STATE_NEW) {
            connection::log()->warning('oid collision during create detected, detaching ' . spl_object_id($entity));
            $this->em->detach($entity);
        }

        $this->em->persist($entity);
        $this->em->flush($entity);
        $this->em->detach($entity);
        exception::ok();
    }

    /**
     * @param ?\Closure $postmerge_check Can abort the update by returning false
     */
    public function update(dbobject $entity, ?\Closure $postmerge_check = null) : bool
    {
        // The entity may still be managed if it was loaded through Doctrine directly.
        // We detach and merge to have consistent Midgard API behavior, i.e. make Doctrine
        // compare our object to the current db state, not the entity it tracks since who knows when.
        // Originally, this was added as a workaround to stale UnitOfWork state (see
        // https://github.com/doctrine/orm/issues/3037), which was closed as fixed, but it's
        // unclear if the fix was really exhaustive.
        $this->em->detach($entity);
        $merged = $this->em->merge($entity);
        if ($postmerge_check && !$postmerge_check($this->em->getUnitOfWork()->getOriginalEntityData($merged))) {
            $this->em->detach($merged);
            return false;
        }
        $this->copy_associations($entity, $merged);
        $this->reset_protected_metadata($merged);
        $this->em->persist($merged);
        $this->em->flush($merged);
        $this->em->detach($merged);
        $this->copy_metadata($merged, $entity);
        exception::ok();
        return true;
    }

    /**
     * We reset these to a) make them effectively readonly and b) prevent needless db writes
     * on unchanged date values (Doctrine compares object identity, not the date it holds)
     */
    private function reset_protected_metadata(dbobject $merged)
    {
        if (!$merged instanceof metadata) {
            return;
        }
        $cm = $this->em->getClassMetadata(get_class($merged));
        $oed = $this->em->getUnitOfWork()->getOriginalEntityData($merged);
        foreach (metadata::READONLY_FIELDS as $field) {
            $cm->setFieldValue($merged, $field, $oed[$field]);
        }
    }

    /**
     * This is basically a workaround for some quirks when merging detached entities with changed associations
     *
     * @todo: This may or may not be a bug in Doctrine
     */
    private function copy_associations(dbobject $source, dbobject $target)
    {
        foreach ($this->em->getClassMetadata(get_class($source))->getAssociationNames() as $name) {
            $target->$name = $source->$name;
        }
    }

    public function delete(dbobject $entity)
    {
        //we might deal with a proxy here, so we translate the classname
        $classname = DefaultProxyClassNameResolver::getClass($entity);
        // An already managed instance (e.g. from direct Doctrine access) may have unsaved
        // changes, which must not be persisted along with the delete. Detaching it (instead of
        // refreshing) keeps them in memory
        $existing = $this->em->getUnitOfWork()->tryGetById($entity->id, $this->em->getClassMetadata($classname)->rootEntityName);
        if ($existing) {
            $this->em->detach($existing);
        }

        $copy = $this->em->find($classname, $entity->id);
        if ($copy === null) {
            throw exception::not_exists();
        }
        if ($copy->metadata_deleted) {
            throw exception::object_deleted();
        }
        $this->em->getClassMetadata($classname)->setFieldValue($copy, metadata::DELETED_FIELD, true);

        $this->em->persist($copy);
        $this->em->flush($copy);
        $this->em->detach($copy);
        $this->em->detach($entity);
        $this->copy_metadata($copy, $entity, true);
        exception::ok();
    }

    public function undelete(dbobject $entity)
    {
        $this->em->getFilters()->disable('softdelete');
        try {
            $entity = $this->em->merge($entity);
        } finally {
            $this->em->getFilters()->enable('softdelete');
        }
        if (!$entity->metadata_deleted) {
            $this->em->detach($entity);
            throw new \Exception('Object is not deleted.');
        }
        $this->em->getClassMetadata(get_class($entity))->setFieldValue($entity, metadata::DELETED_FIELD, false);

        $this->em->persist($entity);
        $this->em->flush($entity);
        $this->em->detach($entity);
    }

    public function purge(dbobject $entity)
    {
        $this->em->getFilters()->disable('softdelete');
        try {
            $entity = $this->em->merge($entity);
        } finally {
            $this->em->getFilters()->enable('softdelete');
        }
        $this->em->remove($entity);
        $this->em->flush($entity);
        $this->em->detach($entity);
        exception::ok();
    }

    public function approve(dbobject $entity)
    {
        $this->update_metadata($entity, [
            'metadata_isapproved' => true,
            'metadata_approver' => connection::get_user()->person,
            'metadata_approved' => new midgard_datetime
        ]);
    }

    public function unapprove(dbobject $entity)
    {
        $this->update_metadata($entity, [
            'metadata_isapproved' => false,
            'metadata_approver' => connection::get_user()->person,
            'metadata_approved' => new midgard_datetime
        ]);
    }

    public function lock(dbobject $entity)
    {
        $this->update_metadata($entity, [
            'metadata_islocked' => true,
            'metadata_locker' => connection::get_user()->person,
            'metadata_locked' => new midgard_datetime
        ]);
    }

    public function unlock(dbobject $entity)
    {
        $this->update_metadata($entity, [
            'metadata_islocked' => false,
            'metadata_locker' => connection::get_user()->person,
            'metadata_locked' => new midgard_datetime
        ]);
    }

    /**
     * Writes fields via DQL without loading the entity first.
     *
     * This bypasses UnitOfWork, so there are no lifecycle events
     * and subscriber never runs
     */
    private function update_metadata(dbobject $entity, array $values)
    {
        $classname = DefaultProxyClassNameResolver::getClass($entity);
        $cm = $this->em->getClassMetadata($classname);

        $qb = $this->em->createQueryBuilder()
            ->update($classname, 'c')
            ->where('c.id = :id')
            ->setParameter('id', $entity->id);
        foreach ($values as $field => $value) {
            $qb->set('c.' . $field, ':' . $field)
                ->setParameter($field, $value);
        }
        $qb->getQuery()->execute();

        // A managed instance (e.g. from direct Doctrine access) is stale now
        if ($managed = $this->em->getUnitOfWork()->tryGetById($entity->id, $cm->rootEntityName)) {
            $this->em->detach($managed);
        }
        // oid collisions (doctrine/orm#3037) safety net
        $this->em->detach($entity);

        foreach ($values as $field => $value) {
            // bypass __set(), since some of the fields are read-only in the API
            $cm->setFieldValue($entity, $field, $value);
        }
        exception::ok();
    }

    public function new_instance(string $classname) : dbobject
    {
        // workaround for possible oid collisions in UnitOfWork
        // see https://github.com/doctrine/orm/issues/3037
        $counter = 0;
        $candidates = [];
        do {
            $entity = new $classname;
            if ($counter++ > 100) {
                throw new exception('Failed to create fresh ' . $classname . ' instance (all tried oids are already known to UoW)');
            }
            // we keep the entity in memory to make sure we get a different oid during the next iteration
            $candidates[] = $entity;
        } while ($this->em->getUnitOfWork()->getEntityState($entity) !== UnitOfWork::STATE_NEW);
        return $entity;
    }

    private function copy_metadata(dbobject $source, dbobject $target, bool $is_delete = false)
    {
        if (!$source instanceof metadata) {
            return;
        }

        $target->metadata_revised = $source->metadata_revised;
        $target->metadata_revisor = $source->metadata_revisor;
        $target->metadata_revision = $source->metadata_revision;
        $target->metadata_size = $source->metadata_size;

        if ($is_delete) {
            $this->em->getClassMetadata(get_class($target))->setFieldValue($target, metadata::DELETED_FIELD, $source->metadata_deleted);
        }
    }
}
