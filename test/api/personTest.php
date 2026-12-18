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
