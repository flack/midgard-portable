<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test;
use midgard\portable\storage\connection;
use midgard\portable\storage\synchronizer\repligard;
use midgard_connection;
use midgard\portable\api\error\exception;
use midgard\portable\api\mgdobject;
use PHPUnit\Framework\Attributes\DataProvider;

class mgdobjectTest extends testcase
{
    public static function setupBeforeClass() : void
    {
        parent::setupBeforeClass();

        $tool = new \Doctrine\ORM\Tools\SchemaTool(self::$em);
        $factory = self::$em->getMetadataFactory();
        $classes = $factory->getAllMetadata();
        $tool->dropSchema($classes);
        $tool->createSchema($classes);
    }

    public function test_construct()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assertIsString($topic->name);
    }

    public function test_load()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;

        $this->assert_api('create', $topic);
        self::$em->clear();

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertEquals($topic->id, $loaded->id);
        $this->assertNotEquals('', $loaded->guid);
        $this->assertEquals($topic->name, $loaded->name);

        $loaded2 = $this->make_object('midgard_topic', $topic->guid);
        $this->assertEquals($topic->id, $loaded2->id);
        $this->assertEquals($topic->name, $loaded2->name);
    }

    public function test_load_deleted()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        $this->assert_api('delete', $topic);

        self::$em->clear();
        $e = null;
        try {
            $this->make_object('midgard_topic', $topic->id);
        } catch (exception $e) {
        }

        $this->assertInstanceOf('midgard_error_exception', $e);
        $this->assert_error(MGD_ERR_NOT_EXISTS);
    }

    public function test_load_purged()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $this->assert_api('create', $topic);
        $id = $topic->id;
        $this->assert_api('delete', $topic);
        $this->assert_api('purge', $topic);

        $e = null;
        try {
            $this->make_object('midgard_topic', $id);
        } catch (exception $e) {
        }

        $this->assertInstanceOf('midgard_error_exception', $e);
        $this->assertEquals(MGD_ERR_NOT_EXISTS, midgard_connection::get_instance()->get_error());

        $e = null;
        try {
            $proxy = self::$em->getReference($classname, $id);
            new $classname($id);
        } catch (exception $e) {
        }

        $this->assertInstanceOf('midgard_error_exception', $e);
        $this->assertEquals(MGD_ERR_OBJECT_PURGED, midgard_connection::get_instance()->get_error());
    }

    public function test_load_separate_instances()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();

        $topic->name = __FUNCTION__;

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertEquals('', $loaded->name);
    }

    public function test_load_invalid_guid()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->make_object('midgard_topic', 'xxx');
    }

    public function test_get_by_id()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        self::$em->clear();

        $loaded = $this->make_object('midgard_topic');
        $stat = $loaded->get_by_id($topic->id);
        $this->assertTrue($stat);
        $this->assertEquals($topic->id, $loaded->id);
        $this->assertEquals($topic->name, $loaded->name);

        self::$em->clear();
        // Getting the reference now means we will get a proxy later from get_by_id
        $ref = self::$em->getReference($classname, $topic->id);

        $loaded = $this->make_object('midgard_topic');
        $stat = $loaded->get_by_id($topic->id);
        $this->assertTrue($stat);
        $this->assertEquals($topic->id, $loaded->id);
        $this->assertEquals($topic->name, $loaded->name);
    }

    public function test_get_by_id_with_updates()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        $loaded = $this->make_object('midgard_topic');
        $stat = $loaded->get_by_id($topic->id);
        $this->assertTrue($stat);
        $this->assertEquals($topic->name, $loaded->name);

        // This causes the entity to become registered in IdentityMap
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', '=', $topic->id);
        $qb->execute();

        $topic->name = __FUNCTION__ . '2';
        $topic->update();

        //If we load from IdentityMap and not from DB, we will get the pre-update value
        $stat = $loaded->get_by_id($topic->id);
        $this->assertTrue($stat);
        $this->assertEquals($topic->name, $loaded->name);
    }

    public function test_load_unknown_id()
    {
        $this->expectException(exception::class);
        $this->make_object('midgard_topic', 999999999);
    }

    public function test_get_by_guid()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        $topic2 = $this->make_object('midgard_topic');
        $topic2->name = __FUNCTION__;
        $topic2->create();
        self::$em->clear();

        $loaded = $this->make_object('midgard_topic');
        $stat = $loaded->get_by_guid($topic->guid);
        $this->assertTrue($stat);
        $this->assertSame($topic->id, $loaded->id);
        $this->assertSame($topic->name, $loaded->name);

        $topic2->get_by_guid($topic2->guid);
        $loaded->up = $topic2->id;

        $this->assert_api('update', $loaded);

        $topic2->delete();
        $topic2->purge();
        $loaded2 = $this->make_object('midgard_topic', $topic->guid);

        $stat = $loaded2->get_by_guid($topic->guid);
        $this->assertTrue($stat);
        $this->assertEquals($topic->id, $loaded2->id);
        $this->assertEquals($topic2->id, $loaded2->up);
        $this->assertTrue($loaded2->delete());
        $this->assertTrue($loaded2->purge());
    }

    public function test_create()
    {
        $initial = $this->count_results('midgard_topic');

        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;

        $this->assert_api('create', $topic);
        $this->assertFalse(empty($topic->guid), 'GUID empty');
        $this->assertEquals($initial + 1, $this->count_results('midgard_topic'));
        $this->assertGreaterThan($initial, $topic->id);

        $topic2 = $this->make_object('midgard_topic');
        $topic2->up = $topic->id;
        $topic2->name = __FUNCTION__ . '-2';
        $stat = $topic2->create();
        $this->assertTrue($stat);
        $this->assert_api('create', $topic2, MGD_ERR_DUPLICATE);
        $this->assertEquals($initial + 2, $this->count_results('midgard_topic'));
        $this->assertEquals($topic->id + 1, $topic2->id);

        $topic3 = $this->make_object('midgard_topic');
        $topic3->id = 0;
        $topic3->up = $topic->id;
        $topic3->name = __FUNCTION__ . '-3';
        $stat = $topic3->create();
        $this->assertTrue($stat);
    }

    public function test_create_duplicate_parentfield()
    {
        $sd = $this->make_object('midgard_snippetdir');
        $sd->name = __FUNCTION__;
        $this->assert_api('create', $sd);

        $sd2 = $this->make_object('midgard_snippetdir');
        $sd2->name = __FUNCTION__ . '2';
        $this->assert_api('create', $sd2);

        $sn = $this->make_object('midgard_snippet');
        $sn->name = 'dummy';
        $sn->snippetdir = $sd->id;
        $this->assert_api('create', $sn);

        $sn2 = $this->make_object('midgard_snippet');
        $sn2->name = 'dummy';
        $sn2->snippetdir = $sd2->id;
        $this->assert_api('create', $sn2);
    }

    public function test_create_invalid_guid_field()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->guidField = 'xx';

        $this->assert_api('create', $topic, MGD_ERR_INVALID_PROPERTY_VALUE);
    }

    public function test_update()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();
        $topic2 = $this->make_object('midgard_topic');
        $topic2->create();

        $topic->name = __FUNCTION__ . 'xxx';
        $topic->up = $topic2->id;
        $stat = $topic->update();
        $this->assertTrue($stat);
        self::$em->clear();

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertEquals($topic->name, $loaded->name);
        $this->assertEquals($topic2->id, $loaded->up, 'Wrong up ID');
        $this->assertEquals('', $loaded->title);
    }

    /**
     * An object loaded before lock()/approve() through another instance must not undo them
     */
    public function test_update_keeps_lock_and_approval_from_other_instance()
    {
        $person = self::create_user();
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);

        $stale = $this->make_object('midgard_topic', $topic->id);
        $other = $this->make_object('midgard_topic', $topic->id);
        $this->assert_api('lock', $other);
        $this->assert_api('approve', $other);

        $stale->title = __FUNCTION__;
        $this->assert_api('update', $stale);

        $reloaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertSame(__FUNCTION__, $reloaded->title);
        $this->assertTrue($reloaded->metadata->islocked);
        $this->assertSame($person->guid, $reloaded->metadata->locker);
        $this->assertSame($other->metadata->locked->format('c'), $reloaded->metadata->locked->format('c'));
        $this->assertTrue($reloaded->metadata->isapproved);
        $this->assertSame($person->guid, $reloaded->metadata->approver);
        $this->assertSame($other->metadata->approved->format('c'), $reloaded->metadata->approved->format('c'));
    }

    public function test_update_without_changes()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $this->assertEquals(0, $topic->metadata->revision);

        $this->assert_api('update', $topic);
        $this->assert_api('update', $topic);

        // every update() creates a revision
        $this->assertEquals(2, $topic->metadata->revision);
        $this->assertEquals(2, $this->make_object('midgard_topic', $topic->id)->metadata->revision);
    }

    public function test_update_without_guid()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->title = 'original';
        $this->assert_api('create', $topic);
        self::$em->clear();

        $blank = $this->make_object('midgard_topic');
        $blank->id = $topic->id;
        $blank->title = 'changed';
        $this->assert_api('update', $blank, MGD_ERR_INVALID_PROPERTY_VALUE);

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertSame($topic->guid, $loaded->guid);
        $this->assertSame(__FUNCTION__, $loaded->name);
        $this->assertSame('original', $loaded->title);
    }

    public function test_update_invalid_guid_field()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $topic->guidField = 'xx';

        $this->assert_api('update', $topic, MGD_ERR_INVALID_PROPERTY_VALUE);
    }

    public function test_update_circular_parent()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $topic->up = $topic->id;

        $this->assert_api('update', $topic, MGD_ERR_TREE_IS_CIRCULAR);
    }

    public function test_update_circular_ancestor()
    {
        [$root, $child, $grandchild] = $this->create_branch('midgard_topic', 3);
        [$other] = $this->create_branch('midgard_topic', 1);

        foreach ([$child, $grandchild] as $descendant) {
            $root->up = $descendant->id;
            $this->assert_api('update', $root, MGD_ERR_TREE_IS_CIRCULAR);
        }
        self::$em->clear();
        $this->assertSame(0, $this->make_object('midgard_topic', $root->id)->up);

        $root->up = $other->id;
        $this->assert_api('update', $root);
        $grandchild->up = $root->id;
        $this->assert_api('update', $grandchild);
    }

    public function test_update_existing_circular_link()
    {
        [$first, $second] = $this->create_branch('midgard_topic', 2);
        self::$em->createQuery('UPDATE ' . get_class($first) . ' c SET c.up = ?0 WHERE c.id = ?1')
            ->execute([$second->id, $first->id]);
        self::$em->clear();

        // unrelated changes are still possible, and so is repairing the link
        $loaded = $this->make_object('midgard_topic', $first->id);
        $loaded->title = 'changed';
        $this->assert_api('update', $loaded);
        $loaded->up = 0;
        $this->assert_api('update', $loaded);
    }

    public function test_update_nonpersistent()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('update', $topic, MGD_ERR_INTERNAL);
    }

    public function test_delete()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $initial = $this->count_results('midgard_topic');
        $initial_all = $this->count_results('midgard_topic', true);

        $topic = $this->make_object('midgard_topic');
        $name = uniqid(__FUNCTION__);
        $topic->name = $name;
        $topic->create();
        $topic->name = uniqid(__FUNCTION__ . time());
        $stat = $topic->delete();
        $this->assertTrue($stat);
        $this->verify_unpersisted_changes('midgard_topic', $topic->guid, "name", $name);
        $this->assertEquals($initial, $this->count_results('midgard_topic'));

        $all = $this->count_results('midgard_topic', true);
        $this->assertEquals($initial_all + 1, $all);

        // delete a topic that is already deleted
        $this->assert_api('delete', $topic);

        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('guid', '=', $topic->guid);
        $topic = self::$em->getReference($classname, $topic->id);

        $result = $qb->execute();
        $this->assertCount(1, $result);
        $this->assert_api('delete', $result[0]);
    }

    public static function provide_load_modes() : array
    {
        return [
            'constructor' => ['constructor'],
            'qb' => ['qb'],
            'doctrine' => ['doctrine'],
        ];
    }

    /**
     * delete() must only persist the deleted flag, not unsaved changes of the object,
     * also when it is managed (loaded via Doctrine directly), and must not discard them in memory
     */
    #[DataProvider('provide_load_modes')]
    public function test_delete_ignores_unsaved_changes(string $mode)
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $topic->name = uniqid(__FUNCTION__);
        $topic->title = 'orig';
        $this->assert_api('create', $topic);
        $id = $topic->id;
        self::$em->clear();

        $topic = match ($mode) {
            'constructor' => $this->make_object('midgard_topic', $id),
            'qb' => $this->load_via_qb($id),
            'doctrine' => self::$em->find($classname, $id),
        };
        $topic->title = 'This should not be saved';
        $this->assert_api('delete', $topic);
        // the unsaved change is kept in memory
        $this->assertSame('This should not be saved', $topic->title);

        self::$em->clear();
        $qb = new \midgard_query_builder($classname);
        $qb->include_deleted();
        $qb->add_constraint('id', '=', $id);
        $loaded = $qb->execute()[0];
        $this->assertTrue($loaded->metadata->deleted);
        $this->assertSame('orig', $loaded->title);
    }

    public function test_delete_nonpersistent()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('delete', $topic, MGD_ERR_INVALID_PROPERTY_VALUE);
    }

    public function test_undelete()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $this->assert_api('delete', $topic);

        $stat = call_user_func_array($classname . "::undelete", [$topic->guid]);
        $this->assertTrue($stat);
        $refreshed = $this->make_object('midgard_topic', $topic->id);
        $this->assertFalse($refreshed->metadata->deleted);
    }

    /**
     * A value for each field in metadata::READONLY_FIELDS that differs from what create() stores
     */
    private static function readonly_metadata_values() : array
    {
        return [
            'deleted' => true,
            'islocked' => true,
            'isapproved' => true,
            'creator' => 'f6b665f1984503790ed91f39b11b5392',
            'locker' => 'f6b665f1984503790ed91f39b11b5392',
            'approver' => 'f6b665f1984503790ed91f39b11b5392',
            'created' => '2000-01-01 00:00:00',
            'locked' => '2000-01-01 00:00:00',
            'approved' => '2000-01-01 00:00:00',
            'imported' => '2000-01-01 00:00:00',
            'exported' => '2000-01-01 00:00:00',
        ];
    }

    public function test_readonly_metadata()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $expected = [];
        foreach (self::readonly_metadata_values() as $field => $value) {
            $expected[$field] = (string) $topic->metadata->$field;
            $topic->metadata->$field = $value;
            $this->assertSame($expected[$field], (string) $topic->metadata->$field, $field . ' does not match');
            $topic->{'metadata_' . $field} = $value;
            $this->assertSame($expected[$field], (string) $topic->{'metadata_' . $field}, $field . ' does not match');
        }
        $this->assert_api('update', $topic);

        $refreshed = $this->make_object('midgard_topic', $topic->id);
        foreach ($expected as $field => $value) {
            $this->assertSame($value, (string) $refreshed->metadata->$field, $field . ' does not match');
        }
    }

    public function test_create_ignores_readonly_metadata()
    {
        $topic = $this->make_object('midgard_topic');
        foreach (self::readonly_metadata_values() as $field => $value) {
            $topic->metadata->$field = $value;
        }
        $this->assert_api('create', $topic);

        $refreshed = $this->make_object('midgard_topic', $topic->id);
        foreach (self::readonly_metadata_values() as $field => $value) {
            $stored = $refreshed->metadata->$field;
            if ($stored instanceof \DateTimeInterface) {
                $stored = $stored->format('Y-m-d H:i:s');
            }
            $this->assertNotSame((string) $value, (string) $stored, $field);
        }
    }

    public function test_update_cannot_undelete()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $this->assert_api('delete', $topic);
        $this->assertTrue($topic->metadata->deleted);

        $topic->metadata->deleted = false;
        $this->assertTrue($topic->metadata->deleted);
        $this->assert_api('update', $topic, MGD_ERR_OBJECT_DELETED);

        $qb = new \midgard_query_builder($classname);
        $qb->include_deleted();
        $qb->add_constraint('id', '=', $topic->id);
        $results = $qb->execute();
        $this->assertCount(1, $results);
        $this->assertTrue($results[0]->metadata->deleted);
    }

    /**
     * Loading the child first makes the parent's QB result a Doctrine proxy, which the child's
     * delete()/undelete() must not invalidate, otherwise the parent's update gets lost silently
     */
    public function test_update_parent_after_child_delete()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $parent = $this->make_object('midgard_topic');
        $parent->name = uniqid(__FUNCTION__);
        $this->assert_api('create', $parent);
        $child = $this->make_object('midgard_topic');
        $child->up = $parent->id;
        $this->assert_api('create', $child);
        self::$em->clear();

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', '=', $child->id);
        $child = $qb->execute()[0];
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', '=', $parent->id);
        $parent = $qb->execute()[0];

        $this->assert_api('delete', $child);
        $parent->name = uniqid(__FUNCTION__ . 'delete');
        $this->assert_api('update', $parent);
        $this->assertSame($parent->name, (new $classname($parent->id))->name);

        $this->assertTrue($classname::undelete($child->guid));
        $parent->name = uniqid(__FUNCTION__ . 'undelete');
        $this->assert_api('update', $parent);
        $this->assertSame($parent->name, (new $classname($parent->id))->name);
    }

    /**
     * Regression test for (one scenario of) doctrine/orm#3037
     * (fixed in 2.15.4)
     */
    public function test_update_with_detached_link()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $parent = $this->make_object('midgard_topic');
        $parent->name = uniqid(__FUNCTION__);
        $this->assert_api('create', $parent);
        $child = $this->make_object('midgard_topic');
        $child->up = $parent->id;
        $this->assert_api('create', $child);
        self::$em->clear();

        $child = self::$em->find($classname, $child->id);
        // this initializes the child's link proxy
        $this->assertSame($parent->name, $child->get_parent()->name);
        // this detaches it (get_by_id() on the proxy)
        $child->get_parent();
        // and now the identity map gets a different instance (which execute() detaches again)
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', '=', $parent->id);
        $qb->execute();

        $child->name = uniqid(__FUNCTION__);
        $this->assert_api('update', $child);

        $uow = self::$em->getUnitOfWork();
        $managed = [];
        foreach ($uow->getIdentityMap() as $entities) {
            foreach ($entities as $entity) {
                $managed[spl_object_id($entity)] = true;
            }
        }
        $states = (new \ReflectionProperty($uow, 'entityStates'))->getValue($uow);
        $this->assertSame([], array_diff_key($states, $managed), 'UnitOfWork has state for objects outside the identity map');
    }

    public function test_list()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        $topic2 = $this->make_object('midgard_topic');
        $topic2->up = $topic->id;
        $topic2->name = __FUNCTION__;
        $topic2->create();

        $this->assertEquals([], $topic2->list());
        $children = $topic->list();
        $this->assertIsArray($children);
        $this->assertCount(1, $children);
        $this->assertSame($topic2->id, $children[0]->id);
        $this->assertFalse(self::$em->contains($children[0]));
    }

    private function create_branch(string $classname, int $length) : array
    {
        $objects = [];
        for ($i = 0; $i < $length; $i++) {
            $object = $this->make_object($classname);
            $object->name = uniqid(__FUNCTION__ . $i);
            if ($i > 0) {
                $object->up = $objects[$i - 1]->id;
            }
            $this->assert_api('create', $object);
            $objects[] = $object;
        }
        return $objects;
    }

    public function test_is_in_tree()
    {
        [$root, $child, $grandchild] = $this->create_branch('midgard_topic', 3);
        [$other] = $this->create_branch('midgard_topic', 1);

        // the ids come from the arguments, not from the object
        $topic = $this->make_object('midgard_topic');
        $this->assertTrue($topic->is_in_tree($root->id, $child->id));
        $this->assertTrue($topic->is_in_tree($root->id, $grandchild->id));
        $this->assertTrue($topic->is_in_tree($child->id, $grandchild->id));

        $this->assertFalse($topic->is_in_tree($root->id, $root->id));
        $this->assertFalse($topic->is_in_tree($grandchild->id, $root->id));
        $this->assertFalse($topic->is_in_tree($root->id, $other->id));
        $this->assertFalse($topic->is_in_tree($other->id, $grandchild->id));

        $this->assertTrue($topic->is_in_tree(0, $root->id));
        $this->assertTrue($topic->is_in_tree(0, $grandchild->id));
        $this->assertFalse($topic->is_in_tree($root->id, 0));
        $this->assertFalse($topic->is_in_tree(0, 0));
        $this->assertFalse($topic->is_in_tree(0, 999999));
        $this->assertFalse($topic->is_in_tree($root->id, 999999));
    }

    public function test_is_in_tree_deleted()
    {
        [$root, $child, $grandchild] = $this->create_branch('midgard_topic', 3);
        $this->assert_api('delete', $grandchild);
        $this->assert_api('delete', $child);

        $this->assertTrue($root->is_in_tree($root->id, $child->id));
        $this->assertTrue($root->is_in_tree($root->id, $grandchild->id));
    }

    public function test_is_in_tree_circular_links()
    {
        [$first, $second, $below] = $this->create_branch('midgard_topic', 3);
        [$other] = $this->create_branch('midgard_topic', 1);

        // first -> second -> first (written directly, since the data might contain it anyway)
        self::$em->createQuery('UPDATE ' . get_class($first) . ' c SET c.up = ?0 WHERE c.id = ?1')
            ->execute([$second->id, $first->id]);

        $this->assertTrue($other->is_in_tree($first->id, $first->id));
        $this->assertTrue($other->is_in_tree($first->id, $below->id));
        $this->assertFalse($other->is_in_tree($other->id, $below->id));
        $this->assertFalse($other->is_in_tree(0, $below->id));
    }

    public function test_is_in_tree_missing_parent()
    {
        [$root, $child] = $this->create_branch('midgard_topic', 2);
        [$other] = $this->create_branch('midgard_topic', 1);
        self::$em->getConnection()->delete(self::$em->getClassMetadata(get_class($root))->getTableName(), ['id' => $root->id]);

        $this->assertTrue($other->is_in_tree($root->id, $child->id));
        $this->assertFalse($other->is_in_tree($other->id, $child->id));
        $this->assertFalse($other->is_in_tree(0, $child->id));
    }

    public function test_is_in_tree_without_upfield()
    {
        $language = $this->make_object('midgard_language');
        $language->name = uniqid(__FUNCTION__);
        $this->assert_api('create', $language);

        $this->assertFalse($language->is_in_tree($language->id, $language->id));
        $this->assertFalse($language->is_in_tree(0, $language->id));
    }

    public function test_has_dependents()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        $topic2 = $this->make_object('midgard_topic');
        $topic2->up = $topic->id;
        $topic2->name = __FUNCTION__;
        $topic2->create();

        $this->assertTrue($topic->has_dependents());
        $this->assert_api('delete', $topic2);
        $this->assertFalse($topic->has_dependents());
    }

    public function test_delete_with_dependents()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        $topic2 = $this->make_object('midgard_topic');
        $topic2->up = $topic->id;
        $topic2->name = __FUNCTION__;
        $topic2->create();

        $this->assert_api('delete', $topic, MGD_ERR_HAS_DEPENDANTS);
        $this->assert_api('delete', $topic2);
        $this->assert_api('delete', $topic);
    }

    public function test_purge_with_dependents()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        $topic2 = $this->make_object('midgard_topic');
        $topic2->up = $topic->id;
        $topic2->name = __FUNCTION__;
        $topic2->create();

        $this->assert_api('purge', $topic, MGD_ERR_HAS_DEPENDANTS);
        $this->assert_api('delete', $topic2);
        $this->assert_api('purge', $topic);
    }

    public function test_purge()
    {
        $initial = $this->count_results('midgard_topic', true);

        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        $id = $topic->id;
        $this->assert_api('purge', $topic);
        $this->assertEquals($initial, $this->count_results('midgard_topic', true));
        $this->assert_api('purge', $topic, MGD_ERR_NOT_EXISTS);

        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__ . ' 2';
        $topic->create();
        $this->assertEquals($id + 1, $topic->id);
    }

    public function test_purge_nonpersistent()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('purge', $topic, MGD_ERR_NOT_EXISTS);
    }

    public function test_get_parent()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $topic->create();
        $child = $this->make_object('midgard_topic');
        $child->up = $topic->id;
        $child->create();
        self::$em->clear();

        $child = self::$em->find($classname, $child->id);
        $parent = $child->get_parent();

        $this->assertInstanceOf($classname, $parent);
        $this->assertEquals($topic->guid, $parent->guid);

        $child->up = $topic->up;
        $this->assert_api('update', $child);

        self::$em->clear();

        $child = self::$em->find($classname, $child->id);
        $parent = $child->get_parent();

        $this->assertNull($parent);
    }

    public function test_childtype()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();

        $article = $this->make_object('midgard_article');
        $this->assert_api('create', $article, MGD_ERR_OBJECT_NO_PARENT);
        $article->topic = $topic->id;
        $this->assert_api('create', $article);

        $article->topic = 0;
        $this->assert_api('update', $article, MGD_ERR_OBJECT_NO_PARENT);
        $article->topic = $topic->id;

        $this->assertEquals($topic->guid, $article->get_parent()->guid);
        $this->assert_api('delete', $topic, MGD_ERR_HAS_DEPENDANTS);
        $this->assert_api('delete', $article);
        $this->assert_api('delete', $topic);
    }

    /**
     * These are more or less random operations to provoke proxy usage in Doctrine
     */
    public function test_associations()
    {
        $sd = $this->make_object('midgard_snippetdir');
        $sd->name = __FUNCTION__;
        $this->assert_api('create', $sd);

        $sn = $this->make_object('midgard_snippet');
        $sn->name = __FUNCTION__;
        $sn->snippetdir = $sd->id;
        //This somehow causes the snippetdir reference oid to become stale
        $sd->get_by_id($sd->id);
        $sd->get_by_guid($sd->guid);

        $this->assert_api('create', $sn);

        $sd2 = $this->make_object('midgard_snippetdir');
        $sd2->name = __FUNCTION__ . '2';
        $this->assert_api('create', $sd2);

        $sn->snippetdir = $sd2->id;
        $this->assert_api('update', $sn);
        $this->assertTrue($sd2->has_dependents());

        $this->assert_api('delete', $sd2, MGD_ERR_HAS_DEPENDANTS);
        $this->assert_api('purge', $sd2, MGD_ERR_HAS_DEPENDANTS);

        $sn->snippetdir = $sd->id;
        $this->assert_api('update', $sn);
        $sd->get_by_id($sd->id);
        $sd->name  = __FUNCTION__ . '1';
        $this->assert_api('update', $sd);

        $this->assertSame($sd->id, $sn->get_parent()->id);
        $this->assertSame(__FUNCTION__ . '1', $sn->get_parent()->name);

        $this->assert_api('delete', $sn);
        $this->assert_api('purge', $sn);
    }

    public function test_association_purge()
    {
        $sd = $this->make_object('midgard_snippetdir');
        $sd->name = __FUNCTION__;
        $this->assert_api('create', $sd);

        $sn = $this->make_object('midgard_snippet');
        $sn->name = __FUNCTION__;
        $sn->snippetdir = $sd->id;
        $this->assert_api('create', $sn);
        $this->assert_api('delete', $sn);
        $sd->get_by_guid($sd->guid);
        $sn->snippetdir = $sd->id;
        $this->assert_api('purge', $sn);
    }

    public function test_parent_purge()
    {
        $sd = $this->make_object('midgard_snippetdir');
        $sd->name = __FUNCTION__;
        $this->assert_api('create', $sd);

        $sd2 = $this->make_object('midgard_snippetdir');
        $sd2->name = __FUNCTION__ . '2';
        $sd2->up = $sd->id;
        $this->assert_api('create', $sd2);
        $this->assert_api('delete', $sd2);
        $this->assert_api('delete', $sd);
        $this->assert_api('purge', $sd); //this line would fail on InnoDB because of foreign key constraint violations
    }

    public function test_undelete_child_of_purged_parent()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $parent = $this->make_object('midgard_topic');
        $parent->name = uniqid(__FUNCTION__);
        $this->assert_api('create', $parent);
        $child = $this->make_object('midgard_topic');
        $child->up = $parent->id;
        $this->assert_api('create', $child);
        $this->assert_api('delete', $child);
        self::$em->clear();

        $qb = new \midgard_query_builder($classname);
        $qb->include_deleted();
        $qb->add_constraint('id', '=', $child->id);
        $child = $qb->execute()[0];
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', '=', $parent->id);
        // this is the same instance as the child's link proxy
        $parent = $qb->execute()[0];

        $this->assert_api('purge', $parent);
        // The child's up link still points to the purged instance, which might trigger
        // "A new entity was found through the relationship..."
        $this->assertTrue($classname::undelete($child->guid), midgard_connection::get_instance()->get_error_string());
    }

    /**
     * Like test_undelete_child_of_purged_parent, but with a plain link and the object managed through
     * direct Doctrine access, so undelete() gets the existing instance with its link to the purged object
     */
    public function test_undelete_managed_object_with_purged_link()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $lang = $this->make_object('midgard_language');
        $lang->name = uniqid(__FUNCTION__);
        $this->assert_api('create', $lang);
        $topic = $this->make_object('midgard_topic');
        $topic->name = uniqid(__FUNCTION__);
        $topic->lang = $lang->id;
        $this->assert_api('create', $topic);
        $this->assert_api('delete', $topic);
        self::$em->clear();

        self::$em->getFilters()->disable('softdelete');
        // managed, holds a proxy for lang
        self::$em->find($classname, $topic->id);
        self::$em->getFilters()->enable('softdelete');
        // this is the same instance as the topic's link proxy
        $lang = self::$em->find(connection::get_fqcn('midgard_language'), $lang->id);

        $this->assert_api('purge', $lang);
        $this->assertTrue($classname::undelete($topic->guid), midgard_connection::get_instance()->get_error_string());
    }

    /**
     * undelete() must only persist the deleted flag, not unsaved changes of an instance managed
     * through direct Doctrine access, and must not discard them in memory
     */
    public function test_undelete_ignores_unsaved_changes_of_managed_object()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $topic->name = uniqid(__FUNCTION__);
        $topic->title = 'orig';
        $this->assert_api('create', $topic);
        $this->assert_api('delete', $topic);
        self::$em->clear();

        self::$em->getFilters()->disable('softdelete');
        $managed = self::$em->find($classname, $topic->id);
        self::$em->getFilters()->enable('softdelete');
        $managed->title = 'This should not be saved';

        $this->assertTrue($classname::undelete($topic->guid), midgard_connection::get_instance()->get_error_string());
        // the unsaved change is kept in memory
        $this->assertSame('This should not be saved', $managed->title);

        self::$em->clear();
        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertFalse($loaded->metadata->deleted);
        $this->assertSame('orig', $loaded->title);
    }

    /**
     * A failed undelete() must not leave the loaded entity managed: a later flush of it
     * (via getReference() in lock()) would hit the parent proxy detached in the meantime
     */
    public function test_undelete_not_deleted_leaves_nothing_managed()
    {
        self::create_user();
        [$parent_id, $child_id] = $this->create_topic_tree(__FUNCTION__);
        $classname = connection::get_fqcn('midgard_topic');

        $child = $this->make_object('midgard_topic', $child_id);
        $this->assertFalse($classname::undelete($child->guid));
        $this->assertFalse(self::$em->getUnitOfWork()->tryGetById($child_id, $classname));

        $this->make_object('midgard_topic', $parent_id);
        $this->assert_api('lock', $child);
    }

    public function test_delete_with_purged_link()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $lang = $this->make_object('midgard_language');
        $lang->name = uniqid(__FUNCTION__);
        $this->assert_api('create', $lang);
        $topic = $this->make_object('midgard_topic');
        $topic->name = uniqid(__FUNCTION__);
        $topic->lang = $lang->id;
        $this->assert_api('create', $topic);
        self::$em->clear();

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', '=', $topic->id);
        $topic = $qb->execute()[0];
        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_language'));
        $qb->add_constraint('id', '=', $lang->id);
        // this is the same instance as the topic's link proxy
        $lang = $qb->execute()[0];

        $this->assert_api('purge', $lang);
        // The link still points to the purged instance, which might trigger
        // "A new entity was found through the relationship..."
        $this->assert_api('delete', $topic);
    }

    public function test_uniquenames()
    {
        $sd = $this->make_object('midgard_snippetdir');
        $sd->name = __FUNCTION__;
        $sd->create();

        $sd2 = $this->make_object('midgard_snippetdir');
        $sd2->name = __FUNCTION__;
        $stat = $sd2->create();
        $this->assertFalse($stat, midgard_connection::get_instance()->get_error_string());

        $sd->delete();

        $this->assert_api('create', $sd2);

        $sd3 = $this->make_object('midgard_snippetdir');
        $sd3->name = __FUNCTION__;
        $this->assert_api('create', $sd3, MGD_ERR_OBJECT_NAME_EXISTS);

        $sd3->up = $sd2->id;
        $this->assert_api('create', $sd3);

        //Empty names don't trigger duplicate error for some reason
        $sd4 = $this->make_object('midgard_snippetdir');
        $this->assert_api('create', $sd4);

        $sd5 = $this->make_object('midgard_snippetdir');
        $this->assert_api('create', $sd5);
    }

    public function test_uniquenames_legacy_empty_up()
    {
        $sd = $this->make_object('midgard_snippetdir');
        $sd->name = __FUNCTION__;
        $this->assert_api('create', $sd);
        $table = self::$em->getClassMetadata(get_class($sd))->getTableName();
        // simulate legacy mgd data
        self::$em->getConnection()->executeStatement('UPDATE ' . $table . ' SET up = 0 WHERE id = ' . $sd->id);

        $sd2 = $this->make_object('midgard_snippetdir');
        $sd2->name = __FUNCTION__;
        $this->assert_api('create', $sd2, MGD_ERR_OBJECT_NAME_EXISTS);
    }

    public function test_uniquenames_update()
    {
        $parent = $this->make_object('midgard_snippetdir');
        $parent->name = __FUNCTION__;
        $this->assert_api('create', $parent);

        $sd = $this->make_object('midgard_snippetdir');
        $sd->name = __FUNCTION__ . '-1';
        $sd->up = $parent->id;
        $this->assert_api('create', $sd);

        $sd2 = $this->make_object('midgard_snippetdir');
        $sd2->name = __FUNCTION__ . '-2';
        $sd2->up = $parent->id;
        $this->assert_api('create', $sd2);

        $this->assert_api('update', $sd2);

        $sd2->name = $sd->name;
        $this->assert_api('update', $sd2, MGD_ERR_OBJECT_NAME_EXISTS);

        $sd2->up = $sd->id;
        $this->assert_api('update', $sd2);
    }

    public function test_uniquenames_update_compares_stored_values()
    {
        $parent = $this->make_object('midgard_snippetdir');
        $parent->name = __FUNCTION__;
        $this->assert_api('create', $parent);

        $other_parent = $this->make_object('midgard_snippetdir');
        $other_parent->name = __FUNCTION__ . '-other';
        $this->assert_api('create', $other_parent);

        $sd = $this->make_object('midgard_snippetdir');
        $sd->name = __FUNCTION__ . '-1';
        $sd->up = $parent->id;
        $this->assert_api('create', $sd);

        $sd3 = $this->make_object('midgard_snippetdir');
        $sd3->name = $sd->name;
        $sd3->up = $other_parent->id;
        $this->assert_api('create', $sd3);

        $sd3_copy = $this->make_object('midgard_snippetdir', $sd3->id);
        $sd3_copy->name = __FUNCTION__ . '-3';
        $this->assert_api('update', $sd3_copy);
        $sd4 = $this->make_object('midgard_snippetdir');
        $sd4->name = $sd->name;
        $sd4->up = $other_parent->id;
        $this->assert_api('create', $sd4);
        // sd4 has taken the name sd3_copy freed, so sd3 can't get it back
        $this->assert_api('update', $sd3, MGD_ERR_OBJECT_NAME_EXISTS);

        $sd3->name = __FUNCTION__ . '-3';
        $this->assert_api('update', $sd3);
        $sd3->name = $sd->name;
        $sd3->up = $parent->id;
        $this->assert_api('update', $sd3, MGD_ERR_OBJECT_NAME_EXISTS);
    }

    public function test_get_by_path()
    {
        $sd = $this->make_object('midgard_snippetdir');
        $sd->name = __FUNCTION__;
        $sd->create();

        $sd2 = $this->make_object('midgard_snippetdir');
        $sd2->up = $sd->id;
        $sd2->name = __FUNCTION__;
        $sd2->create();

        $sn = $this->make_object('midgard_snippet');
        $sn->snippetdir = $sd->id;
        $sn->name = __FUNCTION__ . '-snippet';
        $sn->create();

        $x = $this->make_object('midgard_snippetdir');
        $this->assertTrue($x->get_by_path('/' . $sd->name));
        $this->assertEquals($sd->guid, $x->guid);
        $this->assertFalse(self::$em->getUnitOfWork()->tryGetById($sd->id, get_class($sd)));
        $this->assertTrue($x->get_by_path('/' . $sd->name . '/' . $sd2->name));
        $this->assertEquals($sd2->guid, $x->guid);

        $this->assertFalse($x->get_by_path('/' . $sd->name . '/nonexistent'));
        $this->assertEquals('', $x->guid);

        $this->assertFalse($x->get_by_path('/' . $sd->name . '-notavailable/nonexistent'));
        $this->assertEquals('', $x->guid);

        $x = $this->make_object('midgard_snippet');
        $this->assertTrue($x->get_by_path('/' . $sd->name . '/' . $sn->name));
        $this->assertEquals($sn->guid, $x->guid);
    }

    private function get_topic_with_parameter()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();

        $topic->set_parameter("midcom.core", "test", "some value");

        return $topic;
    }

    public function test_set_parameter()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();

        $stat = $topic->set_parameter("midcom.core", "test", "some value");

        $this->assertTrue($stat, "Failed to set parameter");

        // we should find a parameter with matching parent guid now
        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_parameter'));
        $qb->add_constraint('parentguid', '=', $topic->guid);
        $results = $qb->execute();
        $this->assertCount(1, $results, "Unable to find parameter");
    }

    public function test_parameter_without_parentguid()
    {
        $param = $this->make_object('midgard_parameter');
        $param->domain = 'midcom.core';
        $param->name = 'test';
        $param->value = 'some value';
        $this->assert_api('create', $param, MGD_ERR_OBJECT_NO_PARENT);

        $topic = $this->make_object('midgard_topic');
        $topic->create();
        $param->parentguid = $topic->guid;
        $this->assert_api('create', $param);

        $param->parentguid = '';
        $this->assert_api('update', $param, MGD_ERR_OBJECT_NO_PARENT);
    }

    public function test_set_parameter_unsaved()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assertFalse($topic->set_parameter("midcom.core", "test", "some value"));
        $this->assertEquals(MGD_ERR_OBJECT_NO_PARENT, \midgard_connection::get_instance()->get_error());

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_parameter'));
        $qb->add_constraint('parentguid', '=', '');
        $this->assertCount(0, $qb->execute());
    }

    public function test_parameter()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();

        $stat = $topic->parameter("midcom.core", "test", "some value");
        $this->assertTrue($stat, "Failed to set parameter");

        // we should find a parameter with matching parent guid now
        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_parameter'));
        $qb->add_constraint('parentguid', '=', $topic->guid);
        $results = $qb->execute();
        $this->assertCount(1, $results, "Unable to find parameter");

        $value = $topic->parameter("midcom.core", "test");
        $this->assertEquals('some value', $value);

        $stat = $topic->parameter("midcom.core", "test", null);
        $this->assertTrue($stat, "Failed to delete parameter");

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_parameter'));
        $qb->add_constraint('parentguid', '=', $topic->guid);
        $results = $qb->execute();
        $this->assertCount(0, $results, "Parameter not deleted");
    }

    public function test_get_parameter()
    {
        // try retrieving parameter from non persistent object
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $value = $topic->get_parameter("midcom.core", "test");
        $this->assertFalse($value);

        $topic->create();

        // try getting value of non existant parameter
        $value = $topic->get_parameter("midcom.core", "nonexistant");
        $this->assertNull($value);

        // set count to 1
        $stat = $topic->set_parameter("midcom.core", "count", "1");
        $this->assertTrue($stat);

        // try getting parameter
        // value should be 1
        $value = $topic->get_parameter("midcom.core", "count");
        $this->assertEquals("1", $value);
        // there should be just one parameter
        $params = $topic->list_parameters();
        $this->assertCount(1, $params);

        // set count to 2
        // set the same parameter again, this should overwrite the old
        $stat = $topic->set_parameter("midcom.core", "count", "2");
        $this->assertTrue($stat);

        // try getting parameter
        // value should be 2 this time
        $value = $topic->get_parameter("midcom.core", "count");
        $this->assertEquals("2", $value);
        // there should still be just one parameter
        $params = $topic->list_parameters();
        $this->assertCount(1, $params);

        // set the same parameter again
        // this time use a false value
        // this should delete the parameter
        $stat = $topic->set_parameter("midcom.core", "count", false);
        $this->assertTrue($stat);

        $value = $topic->get_parameter("midcom.core", "count");
        $this->assertNull($value);
        // there should be no parameter left
        $params = $topic->list_parameters();
        $this->assertCount(0, $params);

        // delete attempt on nonexistant parameter should return false
        $stat = $topic->set_parameter("midcom.core", "count", false);
        $this->assertFalse($stat, 'Delete nonexistant parameter should return false');
        $this->assertEquals(MGD_ERR_NOT_EXISTS, midgard_connection::get_instance()->get_error(), 'Unexpected status: ' . midgard_connection::get_instance()->get_error_string());
    }

    public function test_has_parameters()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();

        $this->assertFalse($topic->has_parameters());

        $topic->set_parameter("midcom.core", "test", "some value");
        $this->assertTrue($topic->has_parameters());
    }

    public function test_list_parameters()
    {
        $topic = $this->get_topic_with_parameter();

        // add more parameters
        $topic->set_parameter("midcom.core", "test2", "other value");
        $topic->set_parameter("midcom.test", "test3", "another value");

        $params = $topic->list_parameters("false.domain");
        $this->assertCount(0, $params);

        // don't specify domain => get all
        $params = $topic->list_parameters();
        $this->assertCount(3, $params);

        $params = $topic->list_parameters("midcom.core");
        $this->assertCount(2, $params);

        $params = $topic->list_parameters("midcom.test");
        $this->assertCount(1, $params);

        // verify that we received the correct parameter
        $param = array_pop($params);
        $this->assertEquals("midcom.test", $param->domain);
        $this->assertEquals($topic->guid, $param->parentguid);
        $this->assertEquals("test3", $param->name);
        $this->assertEquals("another value", $param->value);
    }

    public function test_find_parameters()
    {
        $topic = $this->get_topic_with_parameter();

        // add another parameter
        $topic->set_parameter("midcom.test", "test3", "another value");

        // find all
        $params = $topic->find_parameters();
        $this->assertCount(2, $params);

        // find for midcom.core domain only
        $constraints = [
            "domain" => "midcom.core"
        ];
        $params = $topic->find_parameters($constraints);
        $this->assertCount(1, $params);
    }

    public function test_delete_parameters()
    {
        $topic = $this->get_topic_with_parameter();
        $topic->set_parameter("midcom.test", "test3", "another value");

        $params = $topic->find_parameters();
        $this->assertCount(2, $params);

        // use constraint so no params get deleted
        $constraints = [
            "domain" => "false.domain"
        ];
        $count = $topic->delete_parameters($constraints);
        $this->assertEquals(0, $count);

        // delete only core params
        $constraints = [
            "domain" => "midcom.core"
        ];
        $count = $topic->delete_parameters($constraints);
        $this->assertEquals(1, $count);

        // now we should only find one parameter
        $params = $topic->find_parameters();
        $this->assertCount(1, $params);

        // we should find the deleted parameter if we include deleted
        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_parameter'));
        $qb->add_constraint('parentguid', '=', $topic->guid);
        $qb->add_constraint('domain', '=', "midcom.core");
        $qb->include_deleted();
        $results = $qb->execute();
        $this->assertCount(1, $results, "Unable to find parameter");
    }

    public function test_parameters_invalid_constraint()
    {
        $topic = $this->get_topic_with_parameter();
        $topic->set_parameter("midcom.test", "test3", "another value");
        $constraints = ['bogus' => 'x'];

        foreach (['find_parameters', 'delete_parameters', 'purge_parameters'] as $method) {
            try {
                $topic->$method($constraints);
                $this->fail($method . ' did not throw');
            } catch (exception $e) {
                $this->assertSame(MGD_ERR_INVALID_PROPERTY, $e->getCode(), $method);
            }
        }
        $this->assertCount(2, $topic->find_parameters());
    }

    public function test_purge_parameters()
    {
        $topic = $this->get_topic_with_parameter();
        $topic->set_parameter("midcom.test", "test3", "another value");

        $params = $topic->find_parameters();
        $this->assertCount(2, $params);

        // use constraint so no params get deleted
        $constraints = [
            "domain" => "false.domain"
        ];
        $count = $topic->purge_parameters($constraints);
        $this->assertEquals(0, $count);

        // purge only core params
        $constraints = [
            "domain" => "midcom.core"
        ];
        $count = $topic->purge_parameters($constraints);
        $this->assertEquals(1, $count);

        // now we should only find one parameter
        $params = $topic->find_parameters();
        $this->assertCount(1, $params);

        // we should not even find the deleted parameter if we include deleted
        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_parameter'));
        $qb->add_constraint('parentguid', '=', $topic->guid);
        $qb->add_constraint('domain', '=', "midcom.core");
        $qb->include_deleted();
        $results = $qb->execute();
        $this->assertCount(0, $results, "Found a purged parameter");
    }

    public function test_purge_parameters_deleted()
    {
        $topic = $this->get_topic_with_parameter();
        $topic->set_parameter("midcom.test", "test3", "another value");

        $this->assertSame(2, $topic->delete_parameters());
        $this->assertCount(0, $topic->find_parameters());

        $this->assertSame(2, $topic->purge_parameters());

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_parameter'));
        $qb->add_constraint('parentguid', '=', $topic->guid);
        $qb->include_deleted();
        $this->assertCount(0, $qb->execute());
    }

    public function test_new_collector()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $mc = $classname::new_collector('id', 1);
        $this->assertInstanceOf('midgard_collector', $mc);
    }

    public function test_new_query_builder()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $qb = $classname::new_query_builder();
        $this->assertInstanceOf('midgard_query_builder', $qb);
    }

    public function test_set_guid()
    {
        $guid = repligard::generate_guid();
        $topic = $this->make_object('midgard_topic');
        $topic->guid = $guid;
        $this->assertEquals('', $topic->guid);
        $this->assertTrue($topic->set_guid($guid));
        $this->assert_error(MGD_ERR_OK);
        $this->assertEquals($guid, $topic->guid);
        $this->assertTrue($topic->create());
        $this->assertEquals($guid, $topic->guid);
    }

    public function test_set_guid_invalid()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assertFalse($topic->set_guid('bla'));
        $this->assert_error(MGD_ERR_INVALID_PROPERTY_VALUE);
        $this->assertFalse($topic->set_guid(''));
        $this->assert_error(MGD_ERR_INVALID_PROPERTY_VALUE);
        $this->assertSame('', $topic->guid);
    }

    public function test_set_guid_already_set()
    {
        $topic = $this->make_object('midgard_topic');
        $guid = repligard::generate_guid();
        $this->assertTrue($topic->set_guid($guid));
        $this->assertFalse($topic->set_guid(repligard::generate_guid()));
        $this->assert_error(MGD_ERR_INVALID_PROPERTY_VALUE);
        $this->assertSame($guid, $topic->guid);

        $created = $this->make_object('midgard_topic');
        $this->assert_api('create', $created);
        $guid = $created->guid;
        $this->assertFalse($created->set_guid(repligard::generate_guid()));
        $this->assert_error(MGD_ERR_INVALID_PROPERTY_VALUE);
        $this->assertSame($guid, $created->guid);
    }

    public function test_set_guid_does_not_block_reload()
    {
        $first = $this->make_object('midgard_snippetdir');
        $first->name = uniqid('first');
        $this->assert_api('create', $first);
        $second = $this->make_object('midgard_snippetdir');
        $second->name = uniqid('second');
        $this->assert_api('create', $second);

        $topic = $this->make_object('midgard_snippetdir', $first->id);
        $this->assertTrue($topic->get_by_id($second->id));
        $this->assertSame($second->guid, $topic->guid);
        $this->assertTrue($topic->get_by_guid($first->guid));
        $this->assertSame($first->guid, $topic->guid);
        $this->assertTrue($topic->get_by_path('/' . $second->name));
        $this->assertSame($second->guid, $topic->guid);

        $this->assertFalse($topic->get_by_path('/' . uniqid('missing')));
        $this->assertSame('', $topic->guid);
        $this->assertTrue($topic->set_guid(repligard::generate_guid()));
    }

    public function test_lock()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();
        $topic->title = 'This should not be saved'; // change AFTER create
        connection::set_user(null);

        $this->assert_api('lock', $topic, MGD_ERR_ACCESS_DENIED);

        $person = self::create_user();

        $this->assert_api('lock', $topic);
        $this->assertTrue($topic->is_locked());
        $this->assert_api('lock', $topic, MGD_ERR_OBJECT_IS_LOCKED);
        $this->assertEquals($person->guid, $topic->metadata->locker);
        $this->assertEquals(0, $topic->metadata->revision);

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertTrue($loaded->is_locked());
        $this->assertEquals($person->guid, $loaded->metadata->locker);
        $this->verify_unpersisted_changes('midgard_topic', $topic->guid, "title", "");
    }

    /**
     * Creates a parent/child pair of topics and clears the EM
     *
     * @return int[] parent id, child id
     */
    private function create_topic_tree(string $prefix) : array
    {
        $parent = $this->make_object('midgard_topic');
        $parent->name = uniqid($prefix . 'parent');
        $this->assert_api('create', $parent);
        $child = $this->make_object('midgard_topic');
        $child->name = uniqid($prefix . 'child');
        $child->up = $parent->id;
        $this->assert_api('create', $child);
        self::$em->clear();
        return [$parent->id, $child->id];
    }

    private function load_via_qb(int $id) : mgdobject
    {
        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_topic'));
        $qb->add_constraint('id', '=', $id);
        return $qb->execute()[0];
    }

    /**
     * Loading the parent via constructor must not leave a QB-loaded child
     * with a detached link that breaks the child's next flush
     */
    public function test_lock_with_detached_link()
    {
        self::create_user();
        [$parent_id, $child_id] = $this->create_topic_tree(__FUNCTION__);

        $child = $this->load_via_qb($child_id);
        $this->make_object('midgard_topic', $parent_id);

        $this->assert_api('lock', $child);
    }

    /**
     * Same as test_lock_with_detached_link, but with the child managed through direct Doctrine access
     */
    public function test_lock_managed_object_with_detached_link()
    {
        self::create_user();
        [$parent_id, $child_id] = $this->create_topic_tree(__FUNCTION__);

        $child = self::$em->find(connection::get_fqcn('midgard_topic'), $child_id);
        $this->make_object('midgard_topic', $parent_id);

        $this->assert_api('lock', $child);
    }

    /**
     * Same as test_lock_with_detached_link, but lock() is called on another instance of the child
     */
    public function test_lock_other_instance_with_detached_link()
    {
        self::create_user();
        [$parent_id, $child_id] = $this->create_topic_tree(__FUNCTION__);

        $child = $this->make_object('midgard_topic', $child_id);
        $this->load_via_qb($child_id);
        $this->make_object('midgard_topic', $parent_id);

        $this->assert_api('lock', $child);
    }

    /**
     * Child via constructor, parent via QB (the reverse load order)
     */
    public function test_lock_after_qb_load_of_parent()
    {
        self::create_user();
        [$parent_id, $child_id] = $this->create_topic_tree(__FUNCTION__);

        $child = $this->make_object('midgard_topic', $child_id);
        $this->load_via_qb($parent_id);

        $this->assert_api('lock', $child);
    }

    /**
     * lock() must not persist unsaved changes of QB-loaded instances,
     * neither of the locked object itself nor of another instance
     */
    public static function provide_metadata_sequences() : array
    {
        $sequences = [
            ['lock', 'unlock'],
            ['approve', 'unapprove'],
            ['lock', 'approve'],
            ['approve', 'delete'],
            ['lock', 'update'],
        ];
        $data = [];
        foreach ($sequences as [$first, $second]) {
            $data["constructor: $first, $second"] = [$first, $second, false];
            $data["qb: $first, $second"] = [$first, $second, true];
        }
        return $data;
    }

    /**
     * The metadata methods must not leave a managed reference behind, which would
     * end up with a detached link when the parent is loaded via constructor
     */
    #[DataProvider('provide_metadata_sequences')]
    public function test_metadata_sequence_after_parent_load(string $first, string $second, bool $via_qb)
    {
        self::create_user();
        [$parent_id, $child_id] = $this->create_topic_tree(__FUNCTION__);

        $child = $via_qb ? $this->load_via_qb($child_id) : $this->make_object('midgard_topic', $child_id);
        $this->assert_api($first, $child);
        $this->make_object('midgard_topic', $parent_id);
        $this->assert_api($second, $child);
        $classname = connection::get_fqcn('midgard_topic');
        $this->assertFalse(self::$em->getUnitOfWork()->tryGetById($child_id, $classname), 'No managed instance of the child should remain');
    }

    public function test_lock_ignores_unsaved_changes_of_qb_object()
    {
        self::create_user();
        [, $id] = $this->create_topic_tree(__FUNCTION__);

        $topic = $this->load_via_qb($id);
        $topic->title = 'This should not be saved';
        $this->assert_api('lock', $topic);
        $this->assert_api('unlock', $topic);

        $locker = $this->make_object('midgard_topic', $id);
        $other = $this->load_via_qb($id);
        $other->title = 'This should not be saved either';
        $this->assert_api('lock', $locker);

        $loaded = $this->make_object('midgard_topic', $id);
        $this->assertTrue($loaded->is_locked());
        $this->assertSame('', $loaded->title);
        $this->assertEquals(0, $loaded->metadata->revision);
    }

    public function test_unlock()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();
        connection::set_user(null);

        $this->assertFalse($topic->unlock());

        self::create_user();

        $this->assertFalse($topic->unlock());
        $this->assertTrue($topic->lock());
        $this->assertTrue($topic->is_locked());

        $unlocker = self::create_user();
        $this->assertNotEquals($unlocker->guid, $topic->metadata->locker);
        $this->assertTrue($topic->unlock());
        $this->assertFalse($topic->is_locked());
        $this->assertEquals($unlocker->guid, $topic->metadata->locker);
        $this->assertFalse($topic->unlock());

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertFalse($loaded->is_locked());
        $this->assertEquals($unlocker->guid, $loaded->metadata->locker);
        // the DB stores seconds only
        $this->assertEquals($topic->metadata->locked->format('c'), $loaded->metadata->locked->format('c'));
        $this->assertEquals(0, $topic->metadata->revision);
    }

    public function test_approve()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();
        $topic->title = 'This should not be saved'; // change AFTER create
        connection::set_user(null);

        $this->assertFalse($topic->approve());

        $person = self::create_user();

        $topic = $this->make_object('midgard_topic', $topic->id);
        $this->assertTrue($topic->approve());
        $this->assertTrue($topic->is_approved());
        $this->assertFalse($topic->approve());
        $this->assertEquals($person->guid, $topic->metadata->approver);
        $this->assertEquals(0, $topic->metadata->revision);

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertTrue($loaded->is_approved());
        $this->assertEquals(0, $loaded->metadata->revision);
        $this->assertEquals($person->guid, $loaded->metadata->approver);
        $this->verify_unpersisted_changes('midgard_topic', $topic->guid, "title", "");
    }

    public function test_unapprove()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();
        connection::set_user(null);

        $this->assertFalse($topic->unapprove());

        self::create_user();

        $this->assertFalse($topic->unapprove());
        $this->assertTrue($topic->approve());
        $this->assertTrue($topic->is_approved());
        $this->assertTrue($topic->unapprove());
        $this->assertFalse($topic->is_approved());
        $this->assertFalse($topic->unapprove());

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertFalse($loaded->is_approved());
        $this->assertEquals($topic->metadata->approver, $loaded->metadata->approver);
        // the DB stores seconds only
        $this->assertEquals($topic->metadata->approved->format('c'), $loaded->metadata->approved->format('c'));
        $this->assertEquals(0, $topic->metadata->revision);
        $this->assertEquals(0, $loaded->metadata->revision);
    }

    public function test_php_serialize()
    {
        self::create_user();
        $parent = $this->make_object('midgard_topic');
        $this->assert_api('create', $parent);
        $topic = $this->make_object('midgard_topic');
        $topic->up = $parent->id;
        $topic->title = 'old';
        $this->assert_api('create', $topic);
        $this->assertTrue($topic->lock());

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $serialized = serialize($loaded);
        $this->assertStringNotContainsString('ClassMetadata', $serialized);
        $this->assertStringNotContainsString('classmetadata', $serialized);

        $copy = unserialize($serialized);
        $this->assertSame($topic->guid, $copy->guid);
        $this->assertSame($parent->id, $copy->up);
        $this->assertTrue($copy->is_locked());

        $copy->title = 'new';
        $this->assert_api('update', $copy);
        $reloaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertSame('new', $reloaded->title);
        $this->assertSame($parent->id, $reloaded->up);
        $this->assertTrue($reloaded->is_locked());

        $this->assert_api('delete', unserialize(serialize($reloaded)));
        $this->assert_api('purge', unserialize($serialized));
    }

    public function test__debugInfo()
    {
        $topic = $this->make_object('midgard_topic');

        $metadata = new \stdClass;
        $metadata->creator = $topic->metadata->creator;
        $metadata->created = $topic->metadata->created;
        $metadata->revisor = $topic->metadata->revisor;
        $metadata->revised = $topic->metadata->revised;
        $metadata->revision = $topic->metadata->revision;
        $metadata->locker = $topic->metadata->locker;
        $metadata->locked = $topic->metadata->locked;
        $metadata->approver = $topic->metadata->approver;
        $metadata->approved = $topic->metadata->approved;
        $metadata->owner = $topic->metadata->owner;
        $metadata->schedulestart = $topic->metadata->schedulestart;
        $metadata->scheduleend = $topic->metadata->scheduleend;
        $metadata->hidden = $topic->metadata->hidden;
        $metadata->navnoentry = $topic->metadata->navnoentry;
        $metadata->size = $topic->metadata->size;
        $metadata->score = $topic->metadata->score;
        $metadata->published= $topic->metadata->published;
        $metadata->imported = $topic->metadata->imported;
        $metadata->exported = $topic->metadata->exported;
        $metadata->deleted = $topic->metadata->deleted;
        $metadata->islocked = $topic->metadata->islocked;
        $metadata->isapproved = $topic->metadata->isapproved;
        $metadata->authors = $topic->metadata->authors;

        $expected = [
            'id' => $topic->id,
            'guid' => $topic->guid,
            'name' => $topic->name,
            'code' => $topic->code,
            'style' => $topic->style,
            'styleInherit' => $topic->styleInherit,
            'title' => $topic->title,
            'extra' => $topic->extra,
            'description' => $topic->description,
            'score' => $topic->score,
            'floatField' => $topic->floatField,
            'guidField' => $topic->guidField,
            'up' => $topic->up,
            'symlink' => $topic->symlink,
            'lang' => $topic->lang,
            'birthdate' => $topic->birthdate,
            'metadata' => $metadata,
            'component' => ''

        ];
        $this->assertEquals($expected, $topic->__debugInfo());
    }
}
