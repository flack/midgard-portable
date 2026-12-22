<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */
namespace midgard\portable\api;

use midgard\portable\storage\connection;
use midgard\portable\storage\objectmanager;
use midgard\portable\storage\collection;
use midgard\portable\storage\interfaces\metadata as metadata_interface;
use midgard\portable\mgdschema\translator;
use midgard\portable\api\error\exception;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Query;
use midgard_connection;
use Doctrine\Persistence\Proxy;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\EntityNotFoundException;

/**
 * @property metadata $metadata
 */
abstract class mgdobject extends dbobject
{
    protected $metadata; // compat with mgd behavior: If the schema has no metadata, the property is present anyway

    /**
     * @param mixed $id ID or GUID
     */
    public function __construct($id = null)
    {
        if ($id !== null) {
            if (is_int($id)) {
                $this->get_by_id($id);
            } elseif (is_string($id)) {
                $this->get_by_guid($id);
            }
        }
    }

    private function get_collection(string $classname) : collection
    {
        return new collection($classname, $this->guid);
    }

    public function __debugInfo()
    {
        $ret = parent::__debugInfo();
        if (property_exists($this, 'metadata')) {
            $metadata = new \stdClass;
            foreach ($this->cm->getFieldNames() as $name) {
                if (str_contains($name, 'metadata_')) {
                    $fieldname = str_replace('metadata_', '', $name);
                    $metadata->$fieldname = $this->__get($name);
                }
            }
            $ret['metadata'] = $metadata;
        }

        return $ret;
    }

    public function __set($field, $value)
    {
        if (   $field == 'guid'
            || in_array($field, metadata_interface::READONLY_FIELDS, true)) {
            return;
        }
        parent::__set($field, $value);
    }

    public function __get($field)
    {
        if (   $field === 'metadata'
            && $this->metadata === null
            && $this instanceof metadata_interface) {
            $this->metadata = new metadata($this);
        }

        return parent::__get($field);
    }

    public function __call($method, $args)
    {
        if ($method === 'list') {
            return $this->_list();
        }
        throw new \BadMethodCallException("Unknown method " . $method . " on " . get_class($this));
    }

    protected function load_parent(array $candidates) : ?dbobject
    {
        foreach ($candidates as $candidate) {
            if (   is_string($this->$candidate)
                && mgd_is_guid($this->$candidate)) {
                return \midgard_object_class::get_object_by_guid($this->$candidate);
            }
            if ($this->$candidate !== null) {
                //Proxies become stale if the object itself is detached, so we have to re-fetch
                if (   $this->$candidate instanceof Proxy
                    && $this->$candidate->__isInitialized()) {
                    try {
                        $this->$candidate->get_by_id($this->$candidate->id);
                    } catch (exception $e) {
                        connection::log()->error('Failed to refresh parent from proxy: ' . $e->getMessage());
                        return null;
                    }
                }
                return $this->$candidate;
            }
        }
        return null;
    }

    public function get_by_id(int $id) : bool
    {
        $entity = connection::get_em()->find(get_class($this), $id);

        if ($entity === null) {
            throw exception::not_exists();
        }
        // Normally, the proxy should be automatically loaded when accessing e.g. $entity->guid,
        // because that triggers the proxy's magic __get method, which initializes. But since mgdobject
        // is the entity's (grand)parent class, PHP rules dictate that we have access to
        // its parents' protected variables. Hence, we need to load explicitly.
        $uow = connection::get_em()->getUnitOfWork();
        if ($uow->isUninitializedObject($entity)) {
            try {
                $uow->initializeObject($entity);
            } catch (EntityNotFoundException) {
                throw exception::object_purged();
            }
        }
        if ($entity instanceof metadata_interface && $entity->{metadata_interface::DELETED_FIELD}) {
            // This can happen when the "deleted" entity is still in EM's identity map
            throw exception::object_deleted();
        }

        $this->populate_from_entity($entity);

        connection::get_em()->detach($entity);
        exception::ok();
        return true;
    }

    public function get_by_guid(string $guid) : bool
    {
        if (!mgd_is_guid($guid)) {
            throw new \InvalidArgumentException("'$guid' is not a valid guid");
        }
        $entity = connection::get_em()->getRepository(get_class($this))->findOneBy(['guid' => $guid]);
        if ($entity === null) {
            throw exception::not_exists();
        }
        $this->populate_from_entity($entity);

        connection::get_em()->detach($entity);
        exception::ok();
        return true;
    }

    public function create() : bool
    {
        $this->initialize();

        if ($this->cm->getIdentifierValues($this)) {
            exception::duplicate();
            return false;
        }
        if (   !$this->is_unique()
            || !$this->check_parent()) {
            return false;
        }
        if (!$this->check_fields()) {
            return false;
        }
        try {
            $om = new objectmanager(connection::get_em());
            $om->create($this);
        } catch (\Exception $e) {
            exception::internal($e);
            return false;
        }
        return (bool) $this->cm->getIdentifierValues($this);
    }

    public function update() : bool
    {
        $this->initialize();

        if (!$this->cm->getIdentifierValues($this)) {
            midgard_connection::get_instance()->set_error(MGD_ERR_INTERNAL);
            return false;
        }
        if (empty($this->guid)) {
            exception::invalid_property_value("Can not update '" . get_class($this) . "'. Object's guid is empty.");
            return false;
        }
        if ($this instanceof metadata_interface && $this->{metadata_interface::DELETED_FIELD}) {
            exception::object_deleted();
            return false;
        }
        if (   !$this->check_parent()
            || !$this->check_fields()) {
            return false;
        }
        try {
            $om = new objectmanager(connection::get_em());
            // Run these when we have a managed entity so that we can skip queries when nothing changed
            return $om->update($this, fn(array $oed) => $this->check_upfield($oed) && $this->is_unique($oed));
        } catch (\Exception $e) {
            exception::internal($e);
            return false;
        }
    }

    /**
     * The $check_dependencies parameter mgd2 offers is ignored. It never worked there,
     * and it's a bad idea to begin with, since it would leave the db in an inconsistent state
     */
    public function delete() : bool
    {
        $this->initialize();

        if (!$this->cm->getIdentifierValues($this)) {
            exception::invalid_property_value();
            return false;
        }
        if ($this->has_dependents()) {
            exception::has_dependants();
            return false;
        }
        if (!($this instanceof metadata_interface)) {
            exception::invalid_property_value();
            return false;
        }
        if ($this->{metadata_interface::DELETED_FIELD}) {
            return true;
        }

        try {
            $om = new objectmanager(connection::get_em());
            $om->delete($this);
        } catch (\Exception $e) {
            exception::internal($e);
            return false;
        }

        return true;
    }

    /**
     * @param ?array $oed UOW's OriginalEntityData
     */
    private function is_unique(?array $oed = null) : bool
    {
        if (!$this->needs_unique_check($oed)) {
            return true;
        }

        $qb = connection::get_em()->createQueryBuilder();
        $qb->from(get_class($this), 'c');
        $conditions = $qb->expr()->andX();
        $parameters = [];
        if ($identifier = $this->cm->getIdentifierValues($this)) {
            $parameters = array_merge($parameters, $identifier);
            $field = key($identifier);
            $conditions->add($qb->expr()->neq('c.' . $field, ':' . $field));
        }
        $found = false;
        foreach ($this->cm->midgard['unique_fields'] as $field) {
            if (empty($this->$field)) {
                //empty names automatically pass according to Midgard logic
                continue;
            }
            $conditions->add($qb->expr()->eq('c.' . $field, ':' . $field));
            $parameters[$field] = $this->$field;
            $found = true;
        }

        if (!$found) {
            return true;
        }

        foreach (['upfield', 'parentfield'] as $candidate) {
            if (!empty($this->cm->midgard[$candidate])) {
                if ($this->{$this->cm->midgard[$candidate]} === null) {
                    $conditions->add($qb->expr()->orX(
                        $qb->expr()->isNull('c.' . $this->cm->midgard[$candidate]),
                        $qb->expr()->eq('c.' . $this->cm->midgard[$candidate], '0')
                    ));
                } else {
                    $conditions->add($qb->expr()->eq('c.' . $this->cm->midgard[$candidate], ':' . $this->cm->midgard[$candidate]));
                    $parameters[$this->cm->midgard[$candidate]] = $this->{$this->cm->midgard[$candidate]};
                }
                break;
            }
        }

        $qb->where($conditions)
            ->setParameters($parameters);

        $qb->select("count(c)");
        $count = (int) $qb->getQuery()->getSingleScalarResult();

        if ($count !== 0) {
            exception::object_name_exists();
            return false;
        }
        return true;
    }

    private function needs_unique_check(?array $oed) : bool
    {
        if (empty($this->cm->midgard['unique_fields'])) {
            return false;
        }

        if ($oed === null) {
            return true;
        }
        $fields = $this->cm->midgard['unique_fields'];
        foreach (['upfield', 'parentfield'] as $candidate) {
            if (!empty($this->cm->midgard[$candidate])) {
                $fields[] = $this->cm->midgard[$candidate];
                break;
            }
        }
        $normalize = fn($value) => $value instanceof dbobject ? $value->id : $value;
        foreach ($fields as $field) {
            if ($normalize($oed[$field]) !== $normalize($this->$field)) {
                return true;
            }
        }
        return false;
    }

    private function check_parent() : bool
    {
        if (empty($this->cm->midgard['parentfield'])) {
            return true;
        }

        if (empty($this->{$this->cm->midgard['parentfield']})) {
            exception::object_no_parent();
            return false;
        }
        return true;
    }

    private function check_fields() : bool
    {
        foreach ($this->cm->fieldMappings as $name => $field) {
            if (   $field['midgard:midgard_type'] == translator::TYPE_GUID
                && !empty($this->$name)
                && !mgd_is_guid($this->$name)) {
                exception::invalid_property_value("'" . $name . "' property's value is not a guid.");
                return false;
            }
        }
        return true;
    }

    private function check_upfield(array $oed) : bool
    {
        $upfield = $this->cm->midgard['upfield'] ?? null;
        if (   !$upfield
            || !$this->$upfield
            || $this->cm->getAssociationTargetClass($upfield) !== $this->cm->getName()) {
            return true;
        }
        $up = $this->$upfield->id;
        if ($up === $oed[$upfield]?->id) {
            return true;
        }

        if (   $up === $this->id
            || $this->is_in_tree($this->id, $up)) {
            exception::tree_is_circular();
            return false;
        }
        return true;
    }

    public function is_in_parent_tree($root_id, $id) : bool
    {
        return false;
    }

    /**
     * Checks if the stored object with the given id is somewhere below $root_id, following the upfield.
     * Root id 0 stands for the top of the tree.
     *
     * An object is not considered to be in its own tree (unless the links are circular). Like in Midgard2,
     * deleted objects are taken into account.
     */
    public function is_in_tree($root_id, $id) : bool
    {
        $this->initialize();

        $upfield = $this->cm->midgard['upfield'] ?? null;
        if (   !$id
            || !$upfield
            || !$this->cm->hasAssociation($upfield)
            || $this->cm->getAssociationTargetClass($upfield) !== $this->cm->getName()) {
            return false;
        }

        $em = connection::get_em();
        $platform = $em->getConnection()->getDatabasePlatform();
        $quoting = $em->getConfiguration()->getQuoteStrategy();
        $table = $quoting->getTableName($this->cm, $platform);
        $id_column = $quoting->getColumnName($this->cm->getSingleIdentifierFieldName(), $this->cm, $platform);
        $up_column = $quoting->getJoinColumnName($this->cm->getAssociationMapping($upfield)['joinColumns'][0], $this->cm, $platform);

        // UNION drops ids that were already found, so this also terminates when the links are circular
        $sql = <<<SQL
            WITH RECURSIVE ancestors (id) AS (
                SELECT COALESCE({$up_column}, 0) FROM {$table} WHERE {$id_column} = ?
                UNION
                SELECT COALESCE(t.{$up_column}, 0) FROM ancestors JOIN {$table} t ON t.{$id_column} = ancestors.id
            )
            SELECT COUNT(*) FROM ancestors WHERE id = ?
            SQL;

        return $em->getConnection()->fetchOne($sql, [(int) $id, (int) $root_id], [ParameterType::INTEGER, ParameterType::INTEGER]) > 0;
    }

    public function has_dependents() : bool
    {
        $this->initialize();

        $stat = false;

        if (!empty($this->cm->midgard['upfield'])) {
            $identifier = $this->cm->getIdentifierValues($this);
            $qb = connection::get_em()->createQueryBuilder();
            $qb->from(get_class($this), 'c')
                ->where('c.' . $this->cm->midgard['upfield'] . ' = ?0')
                ->setParameter(0, (int) reset($identifier))
                ->select("COUNT(c)");
            $results = (int) $qb->getQuery()->getSingleScalarResult();
            $stat = $results > 0;
        }

        if (   !$stat
            && !empty($this->cm->midgard['childtypes'])) {
            foreach ($this->cm->midgard['childtypes'] as $typename => $parentfield) {
                $identifier = $this->cm->getIdentifierValues($this);
                $qb = connection::get_em()->createQueryBuilder();
                $qb->from(connection::get_fqcn($typename), 'c')
                    ->where('c.' . $parentfield . ' = ?0')
                    ->setParameter(0, (int) reset($identifier))
                    ->select("COUNT(c)");

                $results = (int) $qb->getQuery()->getSingleScalarResult();
                $stat = $results > 0;
                if ($stat) {
                    break;
                }
            }
        }

        return $stat;
    }

    public function get_parent()
    {
        return null;
    }

    /**
     * This function is called list() in Midgard, but that doesn't work in plain PHP
     */
    private function _list() : array
    {
        $this->initialize();

        if (!empty($this->cm->midgard['upfield'])) {
            $identifier = $this->cm->getIdentifierValues($this);
            $qb = connection::get_em()->createQueryBuilder();
            $qb->from(get_class($this), 'c')
                ->where('c.' . $this->cm->midgard['upfield'] . ' = ?0')
                ->setParameter(0, (int) reset($identifier))
                ->select("c");
            $result = $qb->getQuery()->getResult();
            foreach ($result as $entity) {
                connection::get_em()->detach($entity);
            }
            return $result;
        }

        return [];
    }

    /**
     * This should return child objects, but only if they are of a different type
     * For all other input, an empty array is returned
     * (not implemented yet)
     */
    public function list_children(string $classname) : array
    {
        return [];
    }

    public function get_by_path(string $path) : bool
    {
        $parts = explode('/', trim($path, '/'));
        if (empty($parts)) {
            return false;
        }
        $this->initialize();

        if (count($this->cm->midgard['unique_fields']) != 1) {
            return false;
        }

        $field = $this->cm->midgard['unique_fields'][0];

        if (!empty($this->cm->midgard['parent'])) {
            $parent_cm = connection::get_em()->getClassMetadata(connection::get_fqcn($this->cm->midgard['parent']));
            $parentclass = $this->cm->fullyQualifiedClassName($this->cm->midgard['parent']);
            $parentfield = $parent_cm->midgard['upfield'];
            $upfield = $this->cm->midgard['parentfield'];
        } elseif (!empty($this->cm->midgard['upfield'])) {
            $parentclass = get_class($this);
            $upfield = $this->cm->midgard['upfield'];
            $parentfield = $upfield;
        } else {
            return false;
        }

        $name = array_pop($parts);
        $up = 0;
        foreach ($parts as $part) {
            $qb = $this->get_uniquefield_query($parentclass, $field, $part, $parentfield, $up);
            $qb->select("c.id");
            $up = (int) $qb->getQuery()->getOneOrNullResult(Query::HYDRATE_SINGLE_SCALAR);
            if ($up === 0) {
                return $this->reset();
            }
        }

        $qb = $this->get_uniquefield_query(get_class($this), $field, $name, $upfield, $up);
        $qb->select("c");

        $entity = $qb->getQuery()->getOneOrNullResult();

        if ($entity === null) {
            return $this->reset();
        }
        $this->populate_from_entity($entity);
        connection::get_em()->detach($entity);

        return true;
    }

    private function reset() : false
    {
        exception::not_exists();
        foreach ($this->cm->getIdentifierFieldNames() as $field) {
            $this->$field = 0;
        }
        parent::__set('guid', '');
        return false;
    }

    protected function get_uniquefield_query(string $classname, string $field, string $part, string $upfield, int $up) : QueryBuilder
    {
        $qb = connection::get_em()->createQueryBuilder();
        $qb->from($classname, 'c');
        $conditions = $qb->expr()->andX();
        $conditions->add($qb->expr()->eq('c.' . $field, ':' . $field));
        $parameters = [
            $field => $part
        ];

        if (empty($up)) {
            $conditions->add($qb->expr()->isNull('c.' . $upfield));
        } else {
            $conditions->add($qb->expr()->eq('c.' . $upfield, ':' . $upfield));
            $parameters[$upfield] = $up;
        }

        $qb->where($conditions)
            ->setParameters($parameters);

        return $qb;
    }

    /**
     * @return boolean
     */
    public function parent()
    {
        return false;
    }

    public function has_parameters() : bool
    {
        return !$this->get_collection('midgard_parameter')->is_empty();
    }

    public function list_parameters(?string $domain = null) : array
    {
        $constraints = [];
        if ($domain) {
            $constraints = ["domain" => $domain];
        }

        return $this->get_collection('midgard_parameter')->find($constraints);
    }

    public function find_parameters(array $constraints = []) : array
    {
        return $this->get_collection('midgard_parameter')->find($constraints);
    }

    public function delete_parameters(array $constraints = []) : int
    {
        return $this->get_collection('midgard_parameter')->delete($constraints);
    }

    public function purge_parameters(array $constraints = []) : int
    {
        return $this->get_collection('midgard_parameter')->purge($constraints);
    }

    public function get_parameter(string $domain, string $name)
    {
        if (!$this->guid) {
            return false;
        }
        $qb = connection::get_em()->createQueryBuilder();
        $qb
            ->select('c.value')
            ->from(connection::get_fqcn('midgard_parameter'), 'c')
            ->where('c.domain = :domain AND c.name = :name AND c.parentguid = :parentguid')
            ->setParameters(['domain' => $domain, 'name' => $name, 'parentguid' => $this->guid]);

        return $qb->getQuery()->getOneOrNullResult(Query::HYDRATE_SINGLE_SCALAR);
    }

    public function set_parameter(string $domain, string $name, $value) : bool
    {
        if (!$this->guid) {
            exception::object_no_parent();
            return false;
        }
        $constraints = [
            'domain' => $domain,
            'name' => $name,
        ];

        if (in_array($value, [false, null, ''], true)) {
            // collection::delete() sets OK on success and INTERNAL on failure, but
            // leaves the error untouched if nothing matched, so this remains in that case
            exception::not_exists();
            return $this->get_collection('midgard_parameter')->delete($constraints) > 0;
        }

        // Keep the entities managed, so that we can flush an update directly instead of
        // going through objectmanager::update(), where merge() would load the row again
        $params = $this->get_collection('midgard_parameter')->find($constraints, false);

        $em = connection::get_em();
        try {
            // create new
            if (empty($params)) {
                $om = new objectmanager($em);
                $parameter = $om->new_instance(connection::get_fqcn('midgard_parameter'));
                $parameter->parentguid = $this->guid;
                $parameter->domain = $domain;
                $parameter->name = $name;
                $parameter->value = $value;
                $om->create($parameter);
            }
            // use existing (freshly loaded and still managed)
            else {
                $params[0]->value = $value;
                $em->flush($params[0]);
                exception::ok();
            }
            return true;
        } catch (\Exception $e) {
            exception::internal($e);
            return false;
        } finally {
            foreach ($params as $param) {
                $em->detach($param);
            }
        }
    }

    /**
     * The signature is a little different from original, because Doctrine doesn't support func_get_args() in proxies
     */
    public function parameter(string $domain, string $name, $value = '__UNINITIALIZED__')
    {
        if ($value === '__UNINITIALIZED__') {
            return $this->get_parameter($domain, $name);
        }
        return $this->set_parameter($domain, $name, $value);
    }

    public function has_attachments() : bool
    {
        return !$this->get_collection('midgard_attachment')->is_empty();
    }

    public function list_attachments() : array
    {
        return $this->get_collection('midgard_attachment')->find([]);
    }

    public function find_attachments(array $constraints = []) : array
    {
        return $this->get_collection('midgard_attachment')->find($constraints);
    }

    public function delete_attachments(array $constraints = []) : int
    {
        return $this->get_collection('midgard_attachment')->delete($constraints);
    }

    /**
     * @return boolean False if one or more attachments couldn't be deleted
     * @todo Implement return value
     */
    public function purge_attachments(array $constraints = [], bool $delete_blob = true)
    {
        return $this->get_collection('midgard_attachment')->purge($constraints, $delete_blob);
    }

    public function create_attachment(string $name, string $title = '', string $mimetype = '') : ?attachment
    {
        if (!$this->guid) {
            exception::object_no_parent();
            return null;
        }
        $existing = $this->get_collection('midgard_attachment')->find(['name' => $name]);
        if (!empty($existing)) {
            exception::object_name_exists();
            return null;
        }
        $om = new objectmanager(connection::get_em());
        $att = $om->new_instance(connection::get_fqcn('midgard_attachment'));

        $att->parentguid = $this->guid;
        $att->title = $title;
        $att->name = $name;
        $att->mimetype = $mimetype;
        try {
            $om->create($att);
            return $att;
        } catch (\Exception $e) {
            exception::internal($e);
            return null;
        }
    }

    /**
     * The $check_dependencies parameter mgd2 offers is ignored. It never worked there,
     * and it's a bad idea to begin with, since it would leave the db in an inconsistent state
     */
    public function purge() : bool
    {
        $this->initialize();

        if (!$this->cm->getIdentifierValues($this)) {
            // This usually means that the object has been purged already
            exception::not_exists();
            return false;
        }
        if ($this->has_dependents()) {
            exception::has_dependants();
            return false;
        }

        try {
            $om = new objectmanager(connection::get_em());
            $om->purge($this);
        } catch (\Doctrine\ORM\EntityNotFoundException) {
            exception::not_exists();
            return false;
        } catch (\Exception $e) {
            exception::internal($e);
            return false;
        }

        return true;
    }

    public static function undelete(string $guid) : bool
    {
        return \midgard_object_class::undelete($guid);
    }

    public static function new_query_builder() : \midgard_query_builder
    {
        return new \midgard_query_builder(static::class);
    }

    public static function new_collector(string $field, $value) : \midgard_collector
    {
        return new \midgard_collector(static::class, $field, $value);
    }

    public static function new_reflection_property() : \midgard_reflection_property
    {
        return new \midgard_reflection_property(static::class);
    }

    public function set_guid(string $guid) : bool
    {
        if ($this->guid !== '') {
            exception::invalid_property_value('Object already has a guid');
            return false;
        }
        if (!mgd_is_guid($guid)) {
            exception::invalid_property_value("'" . $guid . "' is not a valid guid");
            return false;
        }
        parent::__set('guid', $guid);
        exception::ok();
        return true;
    }

    /**
     * Helper for managing the isapproved and islocked metadata properties
     */
    private function manage_meta_property(string $action, bool $value) : bool
    {
        if (!($this instanceof metadata_interface)) {
            exception::no_metadata();
            return false;
        }
        $user = connection::get_user();
        if ($user === null) {
            exception::access_denied();
            return false;
        }
        if ($action == 'lock') {
            $flag = 'islocked';
        } elseif ($action == 'approve') {
            $flag = 'isapproved';
        } else {
            throw new exception('Unsupported action ' . $action);
        }
        // same val
        if ($this->__get('metadata')->$flag === $value) {
            return false;
        }
        if ($value === false) {
            $action = 'un' . $action;
        }

        if ($this->cm->getIdentifierValues($this)) {
            try {
                $om = new objectmanager(connection::get_em());
                $om->{$action}($this);
            } catch (\Exception $e) {
                exception::internal($e);
                return false;
            }
        }

        return true;
    }

    public function approve() : bool
    {
        return $this->manage_meta_property("approve", true);
    }

    public function is_approved() : bool
    {
        if (!($this instanceof metadata_interface)) {
            exception::no_metadata();
            return false;
        }
        return $this->metadata_isapproved;
    }

    public function unapprove() : bool
    {
        return $this->manage_meta_property("approve", false);
    }

    public function lock() : bool
    {
        if ($this->is_locked()) {
            exception::object_is_locked();
            return false;
        }
        return $this->manage_meta_property("lock", true);
    }

    public function is_locked() : bool
    {
        if (!($this instanceof metadata_interface)) {
            exception::no_metadata();
            return false;
        }
        return $this->metadata_islocked;
    }

    public function unlock() : bool
    {
        return $this->manage_meta_property("lock", false);
    }
}
