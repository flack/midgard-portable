<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage;

use midgard\portable\query;
use midgard\portable\api\error\exception;

/**
 * Query helper for attachments/parameters.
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
    public function execute() : array
    {
        $this->check_groups();
        $result = $this->run_query($this->qb->getQuery()->getResult(...));
        foreach ($result as $entity) {
            $this->qb->getEntityManager()->detach($entity);
        }
        return $result;
    }

    public function is_empty() : bool
    {
        return $this->count() == 0;
    }

    public function find(array $constraints) : array
    {
        $this->apply_constraints($constraints);
        return $this->execute();
    }

    public function delete(array $constraints) : int
    {
        $this->apply_constraints($constraints);
        $deleted_count = 0;
        foreach ($this->execute() as $item) {
            if ($item->delete()) {
                $deleted_count++;
            }
        }
        return $deleted_count;
    }

    public function purge(array $constraints) : int
    {
        $this->include_deleted();
        $this->apply_constraints($constraints);
        $this->check_groups();

        $this->qb->select('c.guid');
        $guids = $this->run_query($this->qb->getQuery()->getSingleColumnResult(...));
        if (empty($guids)) {
            return 0;
        }
        $em = $this->qb->getEntityManager();

        try {
            // not $em->wrapInTransaction(): that flushes the whole unit of work and closes the EM on failure
            $count = $em->getConnection()->transactional(function () use ($em, $guids) : int {
                $count = $this->run_query($em->createQueryBuilder()
                    ->delete($this->classname, 'c')
                    ->where('c.guid IN (:guids)')
                    ->setParameter('guids', $guids)
                    ->getQuery()->execute(...));

                subscriber::update_repligard($em, $guids, subscriber::ACTION_PURGE);

                return $count;
            });
        } catch (\Exception $e) {
            exception::internal($e);
            return 0;
        }

        // after the commit, so that a rollback doesn't leave them out of sync
        subscriber::sync_repligard_em($em, $guids, subscriber::ACTION_PURGE);

        exception::ok();
        return $count;
    }

    private function apply_constraints(array $constraints)
    {
        foreach ($constraints as $name => $value) {
            $this->add_constraint($name, '=', $value);
        }
    }
}
