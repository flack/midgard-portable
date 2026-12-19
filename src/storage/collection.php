<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage;

use midgard\portable\query;
use midgard\portable\api\blob;
use midgard\portable\api\error\exception;
use midgard\portable\storage\interfaces\metadata;
use midgard\portable\storage\synchronizer\repligard;
use Doctrine\ORM\QueryBuilder;

/**
 * Query helper for attachments/parameters.
 *
 * @internal
 */
class collection extends query
{
    public function __construct(string $classname, string $guid)
    {
        parent::__construct(connection::get_fqcn($classname));
        $this->add_constraint('parentguid', '=', $guid);
    }

    /**
     * @return \midgard\portable\api\mgdobject[]
     */
    public function execute(bool $detach = true) : array
    {
        $this->check_groups();
        $result = $this->run_query($this->qb->getQuery()->getResult(...));
        if ($detach) {
            foreach ($result as $entity) {
                $this->qb->getEntityManager()->detach($entity);
            }
        }
        return $result;
    }

    public function is_empty() : bool
    {
        return $this->count() == 0;
    }

    /**
     * @param bool $detach Set to false to keep the entities managed by the EntityManager
     * @return \midgard\portable\api\mgdobject[]
     */
    public function find(array $constraints, bool $detach = true) : array
    {
        $this->apply_constraints($constraints);
        return $this->execute($detach);
    }

    public function delete(array $constraints) : int
    {
        $this->apply_constraints($constraints);

        $query = $this->qb->getEntityManager()->createQueryBuilder()
            ->update($this->classname, 'c')
            ->set('c.' . metadata::DELETED_FIELD, ':deleted')
            ->set('c.metadata_revised', ':revised')
            ->set('c.metadata_revision', 'c.metadata_revision + 1')
            ->setParameter('deleted', true)
            ->setParameter('revised', new \midgard_datetime());
        if ($user = connection::get_user()) {
            $query
                ->set('c.metadata_revisor', ':revisor')
                ->setParameter('revisor', $user->person);
        }

        return $this->run_batch($query, repligard::ACTION_DELETE);
    }

    /**
     * @param bool $delete_blobs Also remove the blob files (attachments only)
     */
    public function purge(array $constraints, bool $delete_blobs = false) : int
    {
        $this->include_deleted();
        $this->apply_constraints($constraints);

        $query = $this->qb->getEntityManager()->createQueryBuilder()
            ->delete($this->classname, 'c');

        return $this->run_batch($query, repligard::ACTION_PURGE, $delete_blobs);
    }

    /**
     * Run the given UPDATE/DELETE on all matching items and set their repligard action
     *
     * Like objectmanager::delete(), managed instances of the items are detached afterwards,
     * since their state is stale now
     *
     * @param bool $delete_blobs Remove the items' blob files (attachments only)
     * @return int The number of affected items
     */
    private function run_batch(QueryBuilder $query, int $action, bool $delete_blobs = false) : int
    {
        $this->check_groups();
        $this->qb->select('c.id, c.guid' . ($delete_blobs ? ', c.location' : ''));
        $items = $this->run_query($this->qb->getQuery()->getArrayResult(...));
        if (empty($items)) {
            return 0;
        }
        $guids = array_column($items, 'guid');
        $em = $this->qb->getEntityManager();
        $batch = $query
            ->andWhere('c.guid IN (:guids)')
            ->setParameter('guids', $guids)
            ->getQuery();

        try {
            // not $em->wrapInTransaction(): that flushes the whole unit of work and closes the EM on failure
            $count = $em->getConnection()->transactional(function () use ($em, $batch, $guids, $action) : int {
                $count = $this->run_query($batch->execute(...));

                repligard::update_db($em, $guids, $action);

                return $count;
            });
        } catch (\Exception $e) {
            exception::internal($e);
            return 0;
        }

        // after the commit, so that a rollback doesn't leave them out of sync
        repligard::sync_em($em, $guids, $action);
        $uow = $em->getUnitOfWork();
        $rootname = $em->getClassMetadata($this->classname)->rootEntityName;
        foreach (array_column($items, 'id') as $id) {
            if ($entity = $uow->tryGetById($id, $rootname)) {
                $em->detach($entity);
            }
        }
        exception::ok();
        if ($delete_blobs) {
            // after the commit, so that a rollback doesn't lose the files.
            // A failure leaves its error status in place
            foreach (array_column($items, 'location') as $location) {
                blob::purge($location);
            }
        }
        return $count;
    }

    private function apply_constraints(array $constraints)
    {
        foreach ($constraints as $name => $value) {
            $this->add_constraint($name, '=', $value);
        }
    }
}
