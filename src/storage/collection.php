<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage;

use midgard\portable\query;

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
        $this->qb->addSelect('c');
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
        $this->apply_constraints($constraints);
        $purged_count = 0;
        foreach ($this->execute() as $item) {
            if ($item->purge()) {
                $purged_count++;
            }
        }
        return $purged_count;
    }

    private function apply_constraints(array $constraints)
    {
        foreach ($constraints as $name => $value) {
            $this->add_constraint($name, '=', $value);
        }
    }
}
