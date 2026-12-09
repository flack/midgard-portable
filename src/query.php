<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable;

use midgard\portable\storage\connection;
use midgard\portable\api\error\exception;
use Doctrine\ORM\Query as ORMQuery;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Query\Expr\Composite;

abstract class query
{
    private const COMPARISON_OPERATORS = ['=', '>', '<', '<>', '<=', '>=', 'LIKE', 'NOT LIKE'];

    protected QueryBuilder $qb;

    protected bool $include_deleted = false;

    protected int $parameters = 0;

    protected string $classname;

    protected array $groupstack = [];

    protected array $join_tables = [];

    public function __construct(string $class)
    {
        $this->classname = $class;
        // this will throw if not called with a mapped class
        $this->qb = connection::get_em()->getRepository($class)->createQueryBuilder('c');
    }

    abstract public function execute();

    /**
     * Iterate over the results one row at a time instead of loading them all at once
     */
    public function iterate() : iterable
    {
        $query = $this->prepare_query();
        $resultset = $this->run_query($query->toIterable(...));
        foreach ($resultset as $i => $result) {
            [$key, $value] = $this->convert_result($i, $result);
            yield $key => $value;
        }
    }

    protected function prepare_query() : ORMQuery
    {
        $this->check_groups();
        return $this->qb->getQuery();
    }

    /**
     * Convert one result row into the key and value returned to the caller
     *
     * By default, rows are entities: they are detached and keep their position as key
     *
     * @param int $i Position of the row in the result set
     * @return array{0: int|string, 1: mixed}
     */
    protected function convert_result(int $i, mixed $result) : array
    {
        $this->qb->getEntityManager()->detach($result);
        return [$i, $result];
    }

    public function get_doctrine() : QueryBuilder
    {
        return $this->qb;
    }

    public function add_constraint_with_property(string $name, string $operator, string $property)
    {
        //TODO: INTREE & IN operator functionality ?
        if (!in_array($operator, self::COMPARISON_OPERATORS, true)) {
            throw new exception('Invalid operator');
        }
        $parsed = $this->parse_constraint_name($name);
        $parsed_property = $this->parse_constraint_name($property);
        $constraint = $parsed['name'] . ' ' . $operator . ' ' . $parsed_property['name'];

        $this->get_current_group()->add($constraint);
    }

    public function add_constraint(string $name, string $operator, $value)
    {
        if ($operator === 'INTREE') {
            $targetclass = $this->classname;
            $fieldname = $name;

            if (str_contains($name, '.')) {
                $parsed = $this->parse_constraint_name($name);
                $fieldname = $parsed['column'];
                $targetclass = $parsed['targetclass'];
            }

            $cm = connection::get_em()->getClassMetadata($targetclass);
            if (!$cm->hasAssociation($fieldname)) {
                throw new exception('INTREE requires a link field');
            }
            $target = $cm->getAssociationTargetClass($fieldname);
            $upfield = connection::get_em()->getClassMetadata($target)->midgard['upfield'];
            if (empty($upfield)) {
                throw new exception('INTREE requires a link to a type with an up field');
            }

            $value = (array) $value;
            if (in_array(0, $value)) {
                // everything in a tree will eventually lead back to root (i.e. zero), so
                // get_child_ids would collect every id in the table, which is the same
                // as not setting a constraint at all
                return;
            }
            $value = $this->get_tree_ids($target, $upfield, $value);
            $operator = 'IN';
        }

        if (in_array($operator, ['IN', 'NOT IN'], true)) {
            $value = array_values($value);
            if ($value === []) {
                // Passing this to Doctrine leads to logically wrong results, so we only
                // validate the property name. We can skip adding (LEFT) joins for links,
                // but not for attachments/parameters, since those are INNER and thus
                // still affect the result
                $this->parse_constraint_name($name, false);
                if ($operator === 'IN') {
                    // IN [] filters out everything
                    $this->get_current_group()->add('1 = 0');
                }
                // NOT IN [] does not filter out anything
                return;
            }
        } elseif (!in_array($operator, self::COMPARISON_OPERATORS, true)) {
            throw new exception('Invalid operator');
        }
        $this->get_current_group()->add($this->build_constraint($name, $operator, $value));
    }

    public function add_order(string $name, string $direction = 'ASC') : bool
    {
        if (!in_array($direction, ['ASC', 'DESC'])) {
            return false;
        }
        try {
            $parsed = $this->parse_constraint_name($name);
        } catch (exception) {
            return false;
        }

        $this->qb->addOrderBy($parsed['name'], $direction);
        return true;
    }

    public function count() : int
    {
        $select = $this->qb->getDQLPart('select');
        $this->check_groups();
        $this->qb->select("count(c.id)");
        try {
            return (int) $this->run_query($this->qb->getQuery()->getSingleScalarResult(...));
        } finally {
            $this->qb->add('select', $select);
        }
    }

    public function set_limit($limit)
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException('Limit must not be negative, ' . $limit . ' given');
        }
        $this->qb->setMaxResults($limit);
    }

    public function set_offset($offset)
    {
        $this->qb->setFirstResult($offset);
    }

    public function include_deleted()
    {
        $this->include_deleted = true;
    }

    public function begin_group(string $operator = 'OR') : bool
    {
        if ($operator === 'OR') {
            $this->groupstack[] = $this->qb->expr()->orX();
        } elseif ($operator === 'AND') {
            $this->groupstack[] = $this->qb->expr()->andX();
        } else {
            return false;
        }

        return true;
    }

    public function end_group() : bool
    {
        if (empty($this->groupstack)) {
            return false;
        }
        $group = array_pop($this->groupstack);
        if ($group->count() > 0) {
            if (empty($this->groupstack)) {
                $this->qb->andWhere($group);
            } else {
                $this->get_current_group()->add($group);
            }
        }
        return true;
    }

    public function get_current_group() : Composite
    {
        if (empty($this->groupstack)) {
            $this->begin_group('AND');
        }

        return $this->groupstack[(count($this->groupstack) - 1)];
    }

    protected function run_query(callable $callback) : mixed
    {
        if (!$this->include_deleted) {
            return $callback();
        }
        $filters = connection::get_em()->getFilters();
        $filters->disable('softdelete');
        try {
            return $callback();
        } finally {
            $filters->enable('softdelete');
        }
    }

    protected function add_collection_join(string $current_table, string $targetclass) : string
    {
        $key = $current_table . '.' . $targetclass;
        if (!isset($this->join_tables[$key])) {
            $this->join_tables[$key] = 'j' . count($this->join_tables);
            $c = $this->join_tables[$key] . ".parentguid = " . $current_table . ".guid";
            $this->qb->innerJoin(connection::get_fqcn($targetclass), $this->join_tables[$key], Join::WITH, $c);
        }
        return $this->join_tables[$key];
    }

    protected function add_join(string $current_table, \midgard_reflection_property $mrp, string $property) : string
    {
        $key = $current_table . '.' . $property;
        if (!isset($this->join_tables[$key])) {
            $alias = 'j' . count($this->join_tables);
            $this->join_tables[$key] = $alias;

            // custom join
            if ($mrp->is_special_link($property)) {
                $targetclass = $mrp->get_link_name($property);
                $c = $alias . "." . $mrp->get_link_target($property) . " = " . $current_table . "." . $property;
                $this->qb->innerJoin(connection::get_fqcn($targetclass), $alias, Join::WITH, $c);
            } else {
                $this->qb->leftJoin($current_table . '.' . $property, $alias);
            }
        }
        return $this->join_tables[$key];
    }

    protected function parse_constraint_name(string $name, bool $add_link_joins = true) : array
    {
        $current_table = 'c';
        $targetclass = $this->classname;

        // metadata
        $name = str_replace('metadata.', 'metadata_', $name);
        $column = $name;
        if (str_contains($name, ".")) {
            $parts = explode('.', $name);
            $column = array_pop($parts);
            foreach ($parts as $part) {
                if (in_array($part, ['parameter', 'attachment'], true)) {
                    $targetclass = 'midgard_' . $part;
                    $current_table = $this->add_collection_join($current_table, $targetclass);
                } else {
                    $mrp = new \midgard_reflection_property($targetclass);

                    if (   !$mrp->is_link($part)
                        && !$mrp->is_special_link($part)) {
                        throw exception::invalid_property($part);
                    }
                    $targetclass = $mrp->get_link_name($part);
                    if ($add_link_joins) {
                        $current_table = $this->add_join($current_table, $mrp, $part);
                    }
                }
            }
            // mrp only gives us non-namespaced classnames, so we make it an alias
            $targetclass = connection::get_fqcn($targetclass);
        }

        $cm = connection::get_em()->getClassMetadata($targetclass);
        if (isset($cm->midgard['field_aliases'][$column])) {
            $column = $cm->midgard['field_aliases'][$column];
        }

        if (   !$cm->hasField($column)
            && !$cm->hasAssociation($column)) {
            throw exception::invalid_property($column);
        }

        return [
            'name' => $current_table . '.' . $column,
            'column' => $column,
            'targetclass' => $targetclass
        ];
    }

    protected function build_constraint(string $name, string $operator, $value)
    {
        $parsed = $this->parse_constraint_name($name);
        $cm = connection::get_em()->getClassMetadata($parsed['targetclass']);
        if ($cm->hasAssociation($parsed['column'])) {
            return $this->build_link_constraint($parsed['name'], $operator, $value);
        }
        return $parsed['name'] . ' ' . $this->bind($operator, $value);
    }

    /**
     * Empty links are stored as NULL, but the API represents them as 0, so we have to translate
     */
    private function build_link_constraint(string $name, string $operator, $value)
    {
        $expr = $this->qb->expr();
        if (in_array($operator, ['IN', 'NOT IN'], true)) {
            $ids = array_values(array_filter($value));
            $has_empty = count($ids) < count($value);
            if (empty($ids)) {
                return $name . ($operator === 'IN' ? ' IS NULL' : ' IS NOT NULL');
            }
            $constraint = $name . ' ' . $this->bind($operator, $ids);
            if ($has_empty === ($operator === 'IN')) {
                // NULL never matches IN or NOT IN, so we have to add it explicitly where it should be included
                return $expr->orX($constraint, $name . ' IS NULL');
            }
            return $constraint;
        }

        if (empty($value) && in_array($operator, ['=', '<>'], true)) {
            return $name . ($operator === '=' ? ' IS NULL' : ' IS NOT NULL');
        }

        $constraint = $name . ' ' . $this->bind($operator, $value);
        // Comparisons with NULL are never true, so include empty links where 0 would match
        $include_empty = match($operator) {
            '<>' => true,
            '<' => 0 < $value,
            '<=' => 0 <= $value,
            '>' => 0 > $value,
            '>=' => 0 >= $value,
            default => false
        };
        if ($include_empty) {
            return $expr->orX($constraint, $name . ' IS NULL');
        }
        return $constraint;
    }

    private function bind(string $operator, $value) : string
    {
        $this->parameters++;
        $this->qb->setParameter($this->parameters, $value);
        if (in_array($operator, ['IN', 'NOT IN'], true)) {
            return $operator . ' (?' . $this->parameters . ')';
        }
        return $operator . ' ?' . $this->parameters;
    }

    protected function check_groups()
    {
        while (!empty($this->groupstack)) {
            $this->end_group();
        }
    }

    private function get_tree_ids(string $targetclass, string $fieldname, array $parent_values) : array
    {
        $found = array_fill_keys($parent_values, true);
        $to_check = array_keys($found);

        while (!empty($to_check)) {
            $qb = connection::get_em()->createQueryBuilder();
            $qb->from($targetclass, 'c')
                ->where('c.' . $fieldname . ' IN (?0)')
                ->setParameter(0, $to_check)
                ->select("c.id");

            $results = $this->run_query($qb->getQuery()->getScalarResult(...));

            $to_check = [];
            foreach ($results as $row) {
                $id = current($row);
                if (!isset($found[$id])) {
                    $found[$id] = true;
                    $to_check[] = $id;
                }
            }
        }

        return array_keys($found);
    }
}
