<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test;

use midgard\portable\storage\connection;

class personTest extends testcase
{
    public static function setupBeforeClass() : void
    {
        self::prepare_connection('membership/');

        $tool = new \Doctrine\ORM\Tools\SchemaTool(self::$em);
        $factory = self::$em->getMetadataFactory();
        $classes = $factory->getAllMetadata();
        $tool->dropSchema($classes);
        $tool->createSchema($classes);
    }

    public function test_membership()
    {
        $person = $this->make_object('midgard_person');
        $this->assertTrue($person->create());
        $grp = $this->make_object('midgard_group');
        $this->assertTrue($grp->create());

        $member = $this->make_object('midgard_member');
        $member->uid = $person->id;
        $member->gid = $grp->id;
        $this->assertTrue($member->create());

        self::$em->clear();

        $member = $this->make_object('midgard_member', $member->id);
        $person = $this->make_object('midgard_person', $person->id);
        $this->assertEquals($person->id, $member->uid);

        $parent = $member->get_parent();
        $this->assertIsObject($parent);
        $this->assertEquals($grp->guid, $parent->guid);

        $this->assertTrue($grp->has_dependents());

        $this->assertTrue($person->delete());
        $this->assertTrue($person->purge());
        $member = $this->make_object('midgard_member', $member->id);
        $this->assert_api('delete', $member);
    }

    public function test_delete_deactivates_users()
    {
        $person = $this->make_object('midgard_person');
        $this->assertTrue($person->create());
        $other = $this->make_object('midgard_person');
        $this->assertTrue($other->create());

        $user = $this->make_user($person, __FUNCTION__ . '1');
        $user2 = $this->make_user($person, __FUNCTION__ . '2');
        $other_user = $this->make_user($other, __FUNCTION__ . '3');

        $this->assert_api('delete', $person);
        self::$em->clear();

        $this->assertFalse($this->load_user($user->guid)->active);
        $this->assertFalse($this->load_user($user2->guid)->active);
        $this->assertTrue($this->load_user($other_user->guid)->active);
    }

    public function test_purge_deletes_users()
    {
        $person = $this->make_object('midgard_person');
        $this->assertTrue($person->create());
        $other = $this->make_object('midgard_person');
        $this->assertTrue($other->create());

        $user = $this->make_user($person, __FUNCTION__ . '1');
        $other_user = $this->make_user($other, __FUNCTION__ . '2');

        $this->assert_api('purge', $person);
        self::$em->clear();

        $this->assertNull($this->load_user($user->guid));
        $this->assertTrue($this->load_user($other_user->guid)->active);
    }

    public function test_purge_deleted_deletes_users()
    {
        $person = $this->make_object('midgard_person');
        $this->assertTrue($person->create());
        $user = $this->make_user($person, __FUNCTION__);

        $this->assert_api('delete', $person);
        $this->assert_api('purge', $person);
        self::$em->clear();

        $this->assertNull($this->load_user($user->guid));
    }

    public function test_doctrine_delete_deactivates_users()
    {
        $person = $this->make_object('midgard_person');
        $this->assert_api('create', $person);
        $user = $this->make_user($person, __FUNCTION__);

        $managed = self::$em->find(get_class($person), $person->id);
        self::$em->getClassMetadata(get_class($person))->setFieldValue($managed, 'metadata_deleted', true);
        self::$em->flush();

        $this->assertFalse($this->is_active($user->guid));
    }

    public function test_doctrine_remove_deletes_users()
    {
        $person = $this->make_object('midgard_person');
        $this->assert_api('create', $person);
        $user = $this->make_user($person, __FUNCTION__);

        self::$em->remove(self::$em->find(get_class($person), $person->id));
        self::$em->flush();

        $this->assertNull($this->is_active($user->guid));
        $action = self::$em->getConnection()->fetchOne('SELECT object_action FROM repligard WHERE guid = ?', [$user->guid]);
        $this->assertEquals(MGD_OBJECT_ACTION_PURGE, $action);
    }

    public function test_delete_updates_managed_user()
    {
        $person = $this->make_object('midgard_person');
        $this->assert_api('create', $person);
        $user = $this->make_user($person, __FUNCTION__);
        $managed = self::$em->find(get_class($user), $user->id);
        $this->assertTrue($managed->active);

        $this->assert_api('delete', $person);
        $this->assertFalse($managed->active);

        // a later flush of the managed instance doesn't reactivate the account
        $managed->login = __FUNCTION__ . '_changed';
        self::$em->flush();
        self::$em->detach($managed);
        $this->assertFalse($this->is_active($user->guid));
    }

    public function test_purge_detaches_managed_user()
    {
        $person = $this->make_object('midgard_person');
        $this->assert_api('create', $person);
        $user = $this->make_user($person, __FUNCTION__);
        $managed = self::$em->find(get_class($user), $user->id);
        $repligard = self::$em->find(connection::get_fqcn('midgard_repligard'), $user->guid);

        $this->assert_api('purge', $person);
        $this->assertFalse(self::$em->contains($managed));
        $this->assertEquals(MGD_OBJECT_ACTION_PURGE, $repligard->object_action);
        self::$em->detach($repligard);
    }

    public function test_doctrine_remove_deletes_users_created_in_same_flush()
    {
        $person = $this->make_object('midgard_person');
        $this->assert_api('create', $person);

        $user = $this->make_object('midgard_user');
        $user->authtype = 'Legacy';
        $user->login = __FUNCTION__;
        $user->active = true;
        $user->person = $person->guid;
        self::$em->persist($user);
        // insertions run before deletions, so the account exists when its person's accounts are removed
        self::$em->remove(self::$em->find(get_class($person), $person->id));
        self::$em->flush();

        $this->assertNotEmpty($user->guid);
        $this->assertNull($this->is_active($user->guid));
        $this->assertFalse(self::$em->contains($user));
        $action = self::$em->getConnection()->fetchOne('SELECT object_action FROM repligard WHERE guid = ?', [$user->guid]);
        $this->assertEquals(MGD_OBJECT_ACTION_PURGE, $action);
    }

    public function test_delete_rollback_keeps_users()
    {
        $person = $this->make_object('midgard_person');
        $this->assert_api('create', $person);
        $user = $this->make_user($person, __FUNCTION__);
        $managed = self::$em->find(get_class($user), $user->id);

        // a failed flush closes its EntityManager, so use a second one on the same connection.
        // It shares the event manager, and with it the subscriber
        $evm = self::$em->getEventManager();
        $em = new \Doctrine\ORM\EntityManager(self::$em->getConnection(), self::$em->getConfiguration(), $evm);
        // registered after the subscriber, so it runs after the accounts were deactivated
        $failing = new class {
            public function postUpdate()
            {
                throw new \RuntimeException('postUpdate failed');
            }
        };
        $evm->addEventListener([\Doctrine\ORM\Events::postUpdate], $failing);
        try {
            // only instances of the flushing EntityManager are synced
            $failed_managed = $em->find(get_class($user), $user->id);
            $copy = $em->find(get_class($person), $person->id);
            $em->getClassMetadata(get_class($person))->setFieldValue($copy, 'metadata_deleted', true);
            try {
                $em->flush();
                $this->fail('flush should have failed');
            } catch (\RuntimeException $e) {
                $this->assertSame('postUpdate failed', $e->getMessage());
            }
        } finally {
            $evm->removeEventListener([\Doctrine\ORM\Events::postUpdate], $failing);
        }

        $this->assertTrue($failed_managed->active, 'managed instances are only synced after the commit');

        $table = self::$em->getConnection()->createSchemaManager()->introspectTable('midgard_user');
        if (   $table->hasOption('engine')
            && in_array($table->getOption('engine'), ['MyISAM', 'Aria'], true)) {
            $this->markTestSkipped('no transactions, so nothing is rolled back');
        }
        $this->assertTrue($this->is_active($user->guid), 'the deactivation was rolled back');

        // the next flush doesn't apply the failed flush's changes to managed instances
        $other = $this->make_object('midgard_person');
        $this->assert_api('create', $other);
        $this->assertTrue($managed->active);
        self::$em->detach($managed);
    }

    /**
     * @return ?bool null if the account doesn't exist
     */
    private function is_active(string $guid) : ?bool
    {
        $active = self::$em->getConnection()->fetchOne('SELECT active FROM midgard_user WHERE guid = ?', [$guid]);
        return $active === false ? null : (bool) $active;
    }

    private function make_user($person, string $login)
    {
        $user = $this->make_object('midgard_user');
        $user->authtype = 'Legacy';
        $user->login = $login;
        $user->active = true;
        $user->set_person($person);
        $this->assert_api('create', $user);
        return $user;
    }

    private function load_user(string $guid)
    {
        return self::$em->getRepository(connection::get_fqcn('midgard_user'))->findOneBy(['guid' => $guid]);
    }
}
