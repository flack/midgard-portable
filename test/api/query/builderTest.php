<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test;


use midgard\portable\storage\connection;
use PHPUnit\Framework\Attributes\DataProvider;

class midgard_query_builderTest extends testcase
{
    public static function setupBeforeClass() : void
    {
        parent::setupBeforeClass();
        $classes = self::get_metadata([
            'midgard_topic',
            'midgard_parameter',
            'midgard_article',
            'midgard_language',
            'midgard_repligard',
            'midgard_person',
            'midgard_user'
        ]);
        $tool = new \Doctrine\ORM\Tools\SchemaTool(self::$em);
        $tool->dropSchema($classes);
        $tool->createSchema($classes);
    }

    /**
     * creates three topics for testing
     */
    private function _create_topics(string $name_prefix) : array
    {
        $topics = [];

        $topics[0] = $this->make_object('midgard_topic');
        $topics[0]->name = 'A_' . $name_prefix . 'testOne';
        $topics[0]->create();

        $topics[1] = $this->make_object('midgard_topic');
        $topics[1]->up = $topics[0]->id;
        $topics[1]->name = 'B_' . $name_prefix . 'testTwo';
        $topics[1]->create();

        $topics[2] = $this->make_object('midgard_topic');
        $topics[2]->up = $topics[1]->id;
        $topics[2]->name = 'C_' . $name_prefix . 'testThree';
        $topics[2]->create();

        return $topics;
    }

    public function test_iterate()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);
        $this->assert_api('delete', $topics[2]);
        $initial = $this->count_results('midgard_topic');
        $found = 0;

        $qb = new \midgard_query_builder($classname);
        foreach ($qb->iterate() as $result) {
            $found++;
        }

        $this->assertEquals($found, $initial);
    }

    public function test_execute()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $initial = $this->count_results('midgard_topic');

        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();
        self::$em->clear();

        $qb = new \midgard_query_builder($classname);
        $qb->add_order('id', 'DESC'); // out new object is the last one, i.e. the one with the highest ID
        $results = $qb->execute();
        $this->assertIsArray($results);
        $this->assertCount($initial + 1, $results);
        $this->assertIsObject($results[0]);
        $this->assertEquals($classname, get_class($results[0]));
        $this->assertEquals($topic->metadata->created->format('Y-m-d H:i:s'), $results[0]->metadata->created->format('Y-m-d H:i:s'));
    }

    /**
     * Each execute() returns independent instances, like loading via constructor
     */
    public function test_execute_returns_detached_results()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->title = 'orig';
        $this->assert_api('create', $topic);
        self::$em->clear();

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', '=', $topic->id);
        $first = $qb->execute()[0];
        $this->assertFalse(self::$em->contains($first));
        $first->title = 'unsaved';

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', '=', $topic->id);
        $second = $qb->execute()[0];
        $this->assertNotSame($first, $second);
        $this->assertSame('orig', $second->title);

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertSame('orig', $loaded->title);
    }

    public function test_include_deleted()
    {
        $classname = connection::get_fqcn('midgard_topic');

        $topic = $this->make_object('midgard_topic');;
        $topic->name = __FUNCTION__;
        $topic->create();
        $topic->delete();

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', '=', $topic->id);
        $results = $qb->execute();
        $this->assertCount(0, $results);

        $qb = new \midgard_query_builder($classname);
        $qb->include_deleted();
        $qb->add_constraint('id', '=', $topic->id);
        $results = $qb->execute();
        $this->assertCount(1, $results);
    }

    public function test_include_deleted_filter_restored_after_exception()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $filters = self::$em->getFilters();

        $queries = [
            'execute' => function (\midgard_query_builder $qb) {
                $qb->set_offset(-1);
                $qb->execute();
            },
            'iterate' => function (\midgard_query_builder $qb) {
                $qb->set_offset(-1);
                iterator_to_array($qb->iterate());
            },
            'count' => function (\midgard_query_builder $qb) {
                $qb->set_offset(1);
                $qb->count();
            },
            'collector' => function () use ($classname) {
                $mc = new \midgard_collector($classname);
                $mc->include_deleted();
                $mc->set_offset(-1);
                $mc->execute();
            },
        ];

        foreach ($queries as $label => $query) {
            $qb = new \midgard_query_builder($classname);
            $qb->include_deleted();
            $thrown = false;
            try {
                $query($qb);
            } catch (\Exception) {
                $thrown = true;
            }
            $this->assertTrue($thrown, $label . ': expected an exception');
            $this->assertTrue($filters->isEnabled('softdelete'), $label . ': softdelete filter was left disabled');
        }
    }

    public function test_set_limit_negative()
    {
        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_topic'));
        $this->expectException(\InvalidArgumentException::class);
        $qb->set_limit(-1);
    }

    public function test_set_limit_zero()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();

        $qb = new \midgard_query_builder($classname);
        $qb->set_limit(0);
        $this->assertSame([], $qb->execute());
    }

    public function test_add_order()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);

        // test order desc
        $qb = new \midgard_query_builder($classname);
        $stat = $qb->add_order('name', 'DESC');
        $this->assertTrue($stat);
        $results = $qb->execute();
        $first = array_shift($results);
        $this->assertEquals($topics[2]->name, $first->name);

        // test order ASC
        $qb = new \midgard_query_builder($classname);
        $qb->add_order('name', 'ASC');
        $results = $qb->execute();
        $first = array_shift($results);
        $this->assertEquals($topics[0]->name, $first->name);

        // test two orders
        $qb = new \midgard_query_builder($classname);
        $qb->add_order('name', 'DESC');
        $qb->add_order('id', 'ASC');
        $results = $qb->execute();
        $first = array_shift($results);
        $this->assertEquals($topics[2]->name, $first->name);

        // test invalid orders
        $this->assertFalse($qb->add_order('name', 'xxx'));
        $this->assertFalse($qb->add_order('xxx', 'ASC'));

        // test order with guid link field
        self::$em->clear();

        $this->purge_all('midgard_person');

        $person = $this->make_object('midgard_person');
        $person->firstname = "John";
        $person->create();

        $person2 = $this->make_object('midgard_person');
        $person2->firstname = "Bob";
        $person2->create();

        $this->purge_all('midgard_user');

        $user = $this->make_object('midgard_user');
        $user->authtype = 'Legacy';
        $user->person = $person->guid;
        $user->create();

        $user2 = $this->make_object('midgard_user');
        $user2->authtype = 'Legacy';
        $user2->person = $person2->guid;
        $user2->create();

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_user'));
        $stat = $qb->add_order('person.firstname', 'ASC');
        $this->assertTrue($stat);

        $results = $qb->execute();
        $this->assertCount(2, $results);
        $first = array_shift($results);

        // first result should be user2 (Bob)
        $this->assertEquals($user2->id, $first->id);
    }

    public function test_add_constraint_with_property()
    {
        self::$em->clear();
        $this->purge_all('midgard_topic');

        $topic = $this->make_object('midgard_topic');
        $topic->name = "A_" . __FUNCTION__ . "testOne";
        $topic->extra = $topic->name;
        $topic->create();

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_topic'));
        $this->assertTrue($qb->add_constraint_with_property('name', '=', 'extra'));
        $results = $qb->execute();

        $this->assertCount(1, $results);
        $this->assertEquals($topic->id, $results[0]->id);
    }

    public function test_add_constraint_with_property_invalid_operator()
    {
        self::$em->clear();
        $this->purge_all('midgard_topic');

        $topic = $this->make_object('midgard_topic');
        $topic->name = "A_" . __FUNCTION__;
        $topic->extra = "B_" . __FUNCTION__;
        $topic->create();

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_topic'));
        $this->assertFalse($qb->add_constraint_with_property('name', '', 'extra'));
        $this->assertFalse($qb->add_constraint_with_property('name', '!=', 'extra'));
        $this->assertFalse($qb->add_constraint_with_property('name', 'IN', 'extra'));
        $this->assertTrue($qb->add_constraint_with_property('name', '=', 'extra'));
        $this->assertSame([], $qb->execute());

        $mc = new \midgard_collector(connection::get_fqcn('midgard_topic'), 'id', $topic->id);
        $this->assertFalse($mc->add_constraint_with_property('name', 'xxx', 'extra'));
    }

    public function test_add_constraint()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');

        // test single constraint
        $topic = $this->make_object('midgard_topic');
        $topic->name = "A_" . __FUNCTION__ . "testOne";
        $topic->extra = "special";
        $topic->create();

        $qb = new \midgard_query_builder($classname);
        $stat = $qb->add_constraint('guid', '=', $topic->guid);
        $this->assertTrue($stat);
        $results = $qb->execute();

        $this->assertCount(1, $results);
        $this->assertEquals($topic->id, $results[0]->id);

        // test metadata constraint
        $topic2 = $this->make_object('midgard_topic');
        $topic2->name = "B_" . __FUNCTION__ . "testTwo";
        $topic2->metadata->score = 7;
        $topic2->extra = "";
        $topic2->create();
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('metadata.score', '=', 7);
        $results = $qb->execute();

        $this->assertCount(1, $results);
        $this->assertEquals($topic2->id, $results[0]->id);

        // test constraint on join field
        $topic3 = $this->make_object('midgard_topic');
        $topic3->name = "C_" . __FUNCTION__ . "testThee";
        $topic3->metadata->score = 7;
        $topic3->extra = "special";
        $topic3->up = $topic2->id;
        $topic3->create();

        // this should find topic3
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '=', $topic2->id);
        $results = $qb->execute();

        $this->assertCount(1, $results);
        $this->assertEquals($topic3->id, $results[0]->id);

        // test multiple constraints
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('metadata.score', '=', 7);
        $qb->add_constraint('extra', '=', 'special');
        $results = $qb->execute();

        $this->assertCount(1, $results);
        $this->assertEquals($topic3->id, $results[0]->id);

        // test join
        // create two languages and link them to the topics
        // then we query for topics with a certain language id
        $lang = $this->make_object('midgard_language');
        $lang->name = "german";
        $lang->code = "de";
        $lang->metadata->score = 7;
        $lang->create();

        $lang2 = $this->make_object('midgard_language');
        $lang2->name = "english";
        $lang2->code = "en";
        $lang2->create();

        $topic->lang = $lang->id;
        $topic->update();

        $topic2->lang = $lang->id;
        $topic2->update();

        $topic3->lang = $lang2->id;
        $topic3->update();

        // we should find just one topic (topic3) for lang2
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('lang.id', '=', $lang2->id);
        $results = $qb->execute();

        $this->assertCount(1, $results);
        $this->assertEquals($topic3->id, $results[0]->id);

        // test with join (with metadata)
        $qb = new \midgard_query_builder($classname);
        // this should find the german topics (topic1+topic2)
        $qb->add_constraint("lang.metadata.score", "=", 7);
        $qb->add_order("name");
        $results = $qb->execute();

        $this->assertCount(2, $results);
        $this->assertEquals($topic->id, $results[0]->id);
        $this->assertEquals($topic2->id, $results[1]->id);
    }

    public function test_add_constraint_nonexistant()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $qb = new \midgard_query_builder($classname);
        $this->assertFalse($qb->add_constraint('xxx', '=', 0));
        $this->assertFalse($qb->add_constraint('metadata.xxx', '=', 0));
        $this->assertFalse($qb->add_constraint('up.xxx', '=', 0));
    }

    public function test_add_constraint_invalid_operator()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $qb = new \midgard_query_builder($classname);
        $this->assertFalse($qb->add_constraint('id', '', 0));
        $this->assertFalse($qb->add_constraint('id', '!=', 0));
        $this->assertFalse($qb->add_constraint('id', 'xxx', 0));
    }

    public function test_add_constraint_parameter()
    {
        $classname_t = connection::get_fqcn('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);
        $topics[0]->set_parameter('test_domain', 'test', 'test_value');

        $qb = new \midgard_query_builder($classname_t);
        $this->assertTrue($qb->add_constraint('parameter.domain', '=', 'test_domain'));
        $this->assertTrue($qb->add_constraint('parameter.name', '=', 'test'));
        $this->assertTrue($qb->add_constraint('parameter.value', '=', 'test_value'));

        $results = $qb->execute();
        $this->assertCount(1, $results);
    }

    public function test_add_constraint_double_join()
    {
        $classname_t = connection::get_fqcn('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);

        $qb = new \midgard_query_builder($classname_t);
        $qb->begin_group('OR');
            $qb->add_constraint('up.guid', '=', $topics[0]->guid);
            $qb->add_constraint('up.up.guid', '=', $topics[0]->guid);
        $qb->end_group();

        $results = $qb->execute();
        $this->assertCount(2, $results);
    }

    public function test_add_order_double_join()
    {
        $this->purge_all('midgard_article');
        $this->purge_all('midgard_topic');

        // parent names sort opposite to child names, so ordering by the
        // wrong join (topic.name instead of topic.up.name) gives a different result
        $topics = [];
        foreach (['parent_z' => 'child_a', 'parent_a' => 'child_z', '' => 'child_m'] as $parent_name => $child_name) {
            $parent = null;
            if ($parent_name) {
                $parent = $this->make_object('midgard_topic');
                $parent->name = $parent_name;
                $this->assert_api('create', $parent);
            }
            $child = $this->make_object('midgard_topic');
            $child->name = $child_name;
            $child->up = $parent?->id ?? 0;
            $this->assert_api('create', $child);

            $article = $this->make_object('midgard_article');
            $article->name = 'in_' . $child_name;
            $article->topic = $child->id;
            $this->assert_api('create', $article);
        }

        $classname = connection::get_fqcn('midgard_article');

        $qb = new \midgard_query_builder($classname);
        $this->assertTrue($qb->add_order('topic.up.name', 'ASC'));
        // child_m's topic has no parent: the left join keeps it, with NULL sorting first
        $this->assertSame(['in_child_m', 'in_child_z', 'in_child_a'], array_column($qb->execute(), 'name'));

        $qb = new \midgard_query_builder($classname);
        $this->assertTrue($qb->add_order('topic.up.name', 'DESC'));
        $this->assertSame(['in_child_a', 'in_child_z', 'in_child_m'], array_column($qb->execute(), 'name'));
    }

    public function test_add_constraint_double_collection_join()
    {
        $classname_t = connection::get_fqcn('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);
        $topics[0]->set_parameter('test_domain', 'test', 'test1');
        $topics[1]->set_parameter('test_domain', 'test', 'test2');

        $qb = new \midgard_query_builder($classname_t);
        $qb->add_constraint('parameter.value', '=', 'test2');
        $qb->add_constraint('up.parameter.value', '=', 'test1');

        $results = $qb->execute();
        $this->assertCount(1, $results);
        $this->assertEquals($topics[1]->guid, $results[0]->guid);
    }

    public function test_limit()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $this->_create_topics(__FUNCTION__);

        $qb = new \midgard_query_builder($classname);
        $qb->set_limit(1);

        $results = $qb->execute();
        $this->assertCount(1, $results);
    }

    public function test_offset()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);

        // get second entry
        $qb = new \midgard_query_builder($classname);
        $qb->add_order('name', 'ASC');
        $qb->set_offset(1);
        $qb->set_limit(1);
        $results = $qb->execute();
        $result = array_shift($results);
        $this->assertEquals($topics[1]->name, $result->name);

        // get third entry
        $qb = new \midgard_query_builder($classname);
        $qb->add_order('name', 'ASC');
        $qb->set_offset(2);
        $qb->set_limit(1);
        $results = $qb->execute();
        $result = array_shift($results);
        $this->assertEquals($topics[2]->name, $result->name);
    }

    public function test_grouping()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $extra = 'buildertest';
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__ . 'testOne';
        $topic->extra = $extra;
        $topic->create();

        $topic2 = $this->make_object('midgard_topic');
        $topic2->name = __FUNCTION__ . 'testTwo';
        $topic2->extra = $extra;
        $topic2->create();

        $topic3 = $this->make_object('midgard_topic');
        $topic3->name = __FUNCTION__ . 'testThree';
        $topic3->extra = $extra;
        $topic3->create();

        //should return no results
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('name', '=', $topic->name);
        $qb->add_constraint('name', '=', $topic2->name);

        $results = $qb->execute();
        $this->assertCount(0, $results);

        //should return topic + topic2
        $qb = new \midgard_query_builder($classname);
        $qb->begin_group('OR');
        $qb->add_constraint('name', '=', $topic->name);
        $qb->add_constraint('name', '=', $topic2->name);
        $qb->end_group();

        $results = $qb->execute();
        $this->assertCount(2, $results);

        //should only return topic
        $qb = new \midgard_query_builder($classname);
        $qb->begin_group('OR');
        $qb->add_constraint('name', '=', $topic->name);
        $qb->begin_group('AND');
        $qb->add_constraint('name', '=', $topic2->name);
        $qb->add_constraint('name', '=', $topic3->name);
        $qb->end_group();
        $qb->end_group();

        $results = $qb->execute();
        $this->assertCount(1, $results);

        //should only return topic2
        $qb = new \midgard_query_builder($classname);
        $qb->begin_group('OR');
        $qb->add_constraint('name', '=', $topic->name);
        $qb->add_constraint('name', '=', $topic2->name);
        $qb->end_group();
        $qb->begin_group('OR');
        $qb->add_constraint('name', '=', $topic2->name);
        $qb->add_constraint('name', '=', $topic3->name);
        $qb->end_group();

        $results = $qb->execute();

        $this->assertCount(1, $results);

        //should return topic + topic2
        $qb = new \midgard_query_builder($classname);
        $qb->begin_group('OR');
        $qb->add_constraint('name', '=', $topic->name);
        $qb->begin_group('AND');
        $qb->add_constraint('name', '=', $topic2->name);
        $qb->add_constraint('extra', '=', $extra);
        $qb->end_group();
        $qb->end_group();

        $results = $qb->execute();

        $this->assertCount(2, $results);

        //should return topic3+topic2
        $qb = new \midgard_query_builder($classname);
        $qb->begin_group('AND');
        $qb->add_constraint('extra', '=', $extra);
        $qb->begin_group('OR');
        $qb->add_constraint('name', '=', $topic2->name);
        $qb->add_constraint('name', '=', $topic3->name);
            //$qb->end_group();
        //$qb->end_group();

        $results = $qb->execute();

        $this->assertCount(2, $results);
    }

    public function test_count()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);
        $orig_topic_count = count($topics);

        // count all results
        $qb = new \midgard_query_builder($classname);
        $qb_count = $qb->count();
        $this->assertEquals($orig_topic_count, $qb_count);

        // the qb should not be broken now.. try receiving the results that have been counted
        $results = $qb->execute();
        $this->assertCount($orig_topic_count, $results);

        // count with constraint
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint("guid", "=", $topics[0]->guid);
        $qb_count = $qb->count();
        $this->assertEquals(1, $qb_count);

        // test count with a soft-deleted topic
        $topic = array_pop($topics);
        $topic->delete();

        // count undeleted results
        self::$em->clear();
        $qb = new \midgard_query_builder($classname);
        $qb_count = $qb->count();

        $this->assertEquals($orig_topic_count - 1, $qb_count);

        // count all results
        self::$em->clear();
        $qb = new \midgard_query_builder($classname);
        $qb->include_deleted();
        $qb_count = $qb->count();

        $this->assertEquals($orig_topic_count, $qb_count);
    }

    public function test_select_is_not_accumulated()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);

        $qb = new \midgard_query_builder($classname);
        $this->assertCount(count($topics), $qb->execute());
        $this->assertCount(count($topics), $qb->execute());
        $this->assertSame(['c'], array_map('strval', $qb->get_doctrine()->getDQLPart('select')));
        $this->assertSame(count($topics), $qb->count());
        $this->assertCount(count($topics), $qb->execute());
        $this->assertSame(['c'], array_map('strval', $qb->get_doctrine()->getDQLPart('select')));
    }

    public function test_construct_with_invalid_class()
    {
        $classname = connection::get_fqcn('midgard_topic');
        $this->expectException(\Doctrine\Persistence\Mapping\MappingException::class);
        new \midgard_query_builder($classname . " ceci n'est pas une class");
    }

    public function test_empty_group()
    {
        $this->purge_all('midgard_topic');
        self::$em->clear();

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_topic'));
        $qb->begin_group('OR');
        $qb->end_group();
        $this->assertEquals(0, $qb->count());
    }

    public function test_useless_end_group()
    {
        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_topic'));
        $this->assertFalse($qb->end_group());
    }

    public function test_invalid_begin_group()
    {
        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_topic'));
        $this->assertFalse($qb->begin_group('XX'));
    }

    public function test_null_constraints()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');
        $topic = $this->make_object('midgard_topic');
        $topic->name = uniqid(__FUNCTION__);
        $this->assert_api('create', $topic);
        self::$em->clear();

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '<>', 0);
        $this->assertEquals(0, $qb->count(), "We should not find any topics");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '>', 0);
        $this->assertEquals(0, $qb->count(), "We should not find any topics");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'NOT IN', [0]);
        $this->assertEquals(0, $qb->count(), "We should not find any topics");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '<', 1);
        $this->assertEquals(1, $qb->count(), "We should find one topic");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '<=', 1);
        $this->assertEquals(1, $qb->count(), "We should find one topic");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '>=', 0);
        $this->assertEquals(1, $qb->count(), "We should find one topic");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '<>', 1);
        $this->assertEquals(1, $qb->count(), "We should find one topic");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'NOT IN', [1]);
        $this->assertEquals(1, $qb->count(), "We should find one topic");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'IN', [1, 0]);
        $this->assertEquals(1, $qb->count(), "We should find one topic");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '=', 0);
        $this->assertEquals(1, $qb->count(), "We should find one topic");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '=', '0');
        $this->assertEquals(1, $qb->count(), "We should find one topic");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'IN', [0]);
        $this->assertEquals(1, $qb->count(), "We should find one topic");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'NOT IN', [1, 0]);
        $this->assertEquals(0, $qb->count(), "We should not find any topics");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '<=', 0);
        $this->assertEquals(1, $qb->count(), "We should find one topic");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '<', 0);
        $this->assertEquals(0, $qb->count(), "We should not find any topics");

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', '=', 0);
        $results = $qb->execute();
        $this->assertSame(0, $results[0]->up);
    }

    public function test_in_constraint()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);
        self::$em->clear();

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', 'IN', [$topics[0]->id, $topics[1]->id]);
        $this->assertEquals(2, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', 'NOT IN', [$topics[0]->id, $topics[1]->id]);
        $results = $qb->execute();
        $this->assertCount(1, $results);
        $this->assertEquals($topics[2]->id, $results[0]->id);

        $qb = new \midgard_query_builder($classname);
        // Array with string key is what collector normally returns
        $qb->add_constraint('id', 'IN', [$topics[0]->guid => $topics[0]->id]);
        $this->assertEquals(1, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'NOT IN', [$topics[0]->id, $topics[1]->id]);
        $results = $qb->execute();
        $this->assertCount(1, $results);
        $this->assertEquals($topics[0]->id, $results[0]->id);

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'IN', [$topics[0]->up]);
        $results = $qb->execute();
        $this->assertCount(1, $results);
        $this->assertEquals($topics[0]->id, $results[0]->id);
    }

    public function test_empty_in_constraint()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);
        self::$em->clear();

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', 'IN', []);
        $this->assertEquals(0, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'IN', []);
        $this->assertEquals(0, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up.name', 'IN', []);
        $this->assertEquals(0, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $qb->begin_group('OR');
            $qb->add_constraint('up', 'IN', []);
            $qb->add_constraint('id', '=', $topics[0]->id);
        $qb->end_group();
        $this->assertEquals(1, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('id', 'NOT IN', []);
        $this->assertEquals(3, $qb->count());

        // includes the topic with empty up link
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'NOT IN', []);
        $this->assertEquals(3, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up.name', 'NOT IN', []);
        $this->assertEquals(3, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $this->assertFalse($qb->add_constraint('nonexistent', 'NOT IN', []));
        $this->assertFalse($qb->add_constraint('up.nonexistent', 'NOT IN', []));
        $this->assertFalse($qb->add_constraint('nonexistent.name', 'NOT IN', []));
    }

    public function test_intree_constraint()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);

        $article_class = connection::get_fqcn('midgard_article');

        $article = $this->make_object('midgard_article');
        $article->topic = $topics[2]->id;
        $article->create();
        self::$em->clear();

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'INTREE', $topics[0]->id);
        $this->assertEquals(2, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'INTREE', $topics[1]->id);
        $results = $qb->execute();
        $this->assertCount(1, $results);
        $this->assertEquals($topics[2]->id, $results[0]->id);

        $qb = new \midgard_query_builder($article_class);
        $qb->add_constraint('topic', 'INTREE', $topics[0]->id);
        $results = $qb->execute();
        $this->assertCount(1, $results);
        $this->assertEquals($article->id, $results[0]->id);

        $qb = new \midgard_query_builder($article_class);
        $qb->add_constraint('topic.up', 'INTREE', $topics[0]->id);
        $results = $qb->execute();
        $this->assertCount(1, $results);
        $this->assertEquals($article->id, $results[0]->id);
    }

    public function test_intree_empty()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);
        self::$em->clear();

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('up', 'INTREE', []);
        $this->assertEquals(0, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $qb->begin_group('OR');
            $qb->add_constraint('up', 'INTREE', []);
            $qb->add_constraint('id', '=', $topics[0]->id);
        $qb->end_group();
        $this->assertEquals(1, $qb->count());

        // like IN [], an empty INTREE never reaches the DQL function, so the field is not checked
        $qb = new \midgard_query_builder($classname);
        $this->assertTrue($qb->add_constraint('name', 'INTREE', []));
        $this->assertEquals(0, $qb->count());
    }

    private function create_forest() : array
    {
        $this->purge_all('midgard_topic');
        $structure = [
            'a' => 0,
                'a1' => 'a',
                    'a1x' => 'a1',
                'a2' => 'a',
            'b' => 0,
                'b1' => 'b',
            'c' => 0
        ];
        $topics = [];
        foreach ($structure as $name => $up) {
            $topics[$name] = $this->make_object('midgard_topic');
            $topics[$name]->name = $name;
            if ($up) {
                $topics[$name]->up = $topics[$up]->id;
            }
            $this->assert_api('create', $topics[$name]);
        }
        self::$em->clear();
        return $topics;
    }

    private function intree(string $classname, string $field, $value) : array
    {
        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint($field, 'INTREE', $value);
        $names = array_column($qb->execute(), 'name');
        sort($names);
        return $names;
    }

    public function test_intree_multiple_ids()
    {
        extract($this->create_forest());
        $class = get_class($a);

        $this->assertSame(['a1', 'a1x', 'a2', 'b1'], $this->intree($class, 'up', [$a->id, $b->id]));
        $this->assertSame(['a1x', 'b1'], $this->intree($class, 'up', [$a1->id, $b->id]));
        $this->assertSame(['b1'], $this->intree($class, 'up', [$b->id, $c->id]));
    }

    public function test_intree_include_deleted()
    {
        extract($this->create_forest());
        $class = get_class($a);
        $this->assert_api('delete', $a1x);
        $this->assert_api('delete', $a1);
        self::$em->clear();

        $this->assertSame(['a2'], $this->intree($class, 'up', $a->id));

        $qb = new \midgard_query_builder($class);
        $qb->include_deleted();
        $qb->add_constraint('up', 'INTREE', $a->id);
        $names = array_column($qb->execute(), 'name');
        sort($names);
        $this->assertSame(['a1', 'a1x', 'a2'], $names);

        // include_deleted() applies to the whole query, also when called after the constraint
        $qb = new \midgard_query_builder($class);
        $qb->add_constraint('up', 'INTREE', $a->id);
        $qb->include_deleted();
        $names = array_column($qb->execute(), 'name');
        sort($names);
        $this->assertSame(['a1', 'a1x', 'a2'], $names);
    }

    public function test_intree_dql()
    {
        extract($this->create_forest());
        $class = get_class($a);
        $names = function (string $where, array $parameters = []) use ($class) : array {
            $qb = self::$em->createQueryBuilder()
                ->select('c.name')
                ->from($class, 'c')
                ->where($where)
                ->orderBy('c.name');
            foreach ($parameters as $name => $value) {
                $qb->setParameter($name, $value);
            }
            return array_column($qb->getQuery()->getScalarResult(), 'name');
        };

        $this->assertSame(['a1', 'a1x', 'a2'], $names('INTREE(c.up, :ids) = 1', ['ids' => [$a->id]]));
        $this->assertSame(['a1x', 'b1'], $names('INTREE(c.up, :ids) = 1', ['ids' => [$a1->id, $b->id]]));
        $this->assertSame(['a1x'], $names('INTREE(c.up, ' . $a1->id . ') = 1'));
        $this->assertSame(['a1x', 'c'], $names('INTREE(c.up, :ids) = 1 OR c.name = :name', ['ids' => [$a1->id], 'name' => 'c']));
        $this->assertSame(['a1x', 'a2'], $names('INTREE(c.up, :ids) = 1 AND c.name <> :name', ['ids' => [$a->id], 'name' => 'a1']));
        // like NOT IN, links that are empty (NULL) match neither INTREE nor NOT INTREE
        $this->assertSame(['b1'], $names('NOT INTREE(c.up, :ids) = 1', ['ids' => [$a->id]]));
        $this->assertSame([], $names('INTREE(c.up, :ids) = 1', ['ids' => []]));

        $this->assert_api('delete', $a1x);
        $this->assertSame(['a1', 'a2'], $names('INTREE(c.up, :ids) = 1', ['ids' => [$a->id]]));
    }

    public function test_intree_dql_link_without_up_field()
    {
        $qb = self::$em->createQueryBuilder()
            ->select('c.id')
            ->from(connection::get_fqcn('midgard_topic'), 'c')
            ->where('INTREE(c.lang, 1) = 1');
        $this->expectException(\midgard_error_exception::class);
        $this->expectExceptionMessage('INTREE requires a link to a type with an up field');
        $qb->getQuery()->getSQL();
    }

    public function test_intree_multiple_constraints()
    {
        extract($this->create_forest());
        $class = get_class($a);
        $names = function (\midgard_query_builder $qb) : array {
            $names = array_column($qb->execute(), 'name');
            sort($names);
            return $names;
        };

        // AND: only objects that are in both trees
        $qb = new \midgard_query_builder($class);
        $qb->add_constraint('up', 'INTREE', $a->id);
        $qb->add_constraint('up', 'INTREE', $a1->id);
        $this->assertSame(['a1x'], $names($qb));
        $this->assertSame(1, $qb->count());

        $qb = new \midgard_query_builder($class);
        $qb->add_constraint('up', 'INTREE', $a->id);
        $qb->add_constraint('up', 'INTREE', $b->id);
        $this->assertSame([], $names($qb));

        // OR: objects in either tree
        $qb = new \midgard_query_builder($class);
        $qb->begin_group('OR');
            $qb->add_constraint('up', 'INTREE', $a1->id);
            $qb->add_constraint('up', 'INTREE', $b->id);
        $qb->end_group();
        $this->assertSame(['a1x', 'b1'], $names($qb));
        $this->assertSame(2, $qb->count());

        // mixed with other constraints
        $qb = new \midgard_query_builder($class);
        $qb->begin_group('OR');
            $qb->add_constraint('up', 'INTREE', $a->id);
            $qb->add_constraint('name', '=', 'c');
        $qb->end_group();
        $qb->add_constraint('up', 'INTREE', [$a1->id, $a2->id, $c->id]);
        $this->assertSame(['a1x'], $names($qb));

        // raw DQL
        $result = self::$em->createQueryBuilder()
            ->select('c.name')
            ->from($class, 'c')
            ->where('INTREE(c.up, :first) = 1 OR INTREE(c.up, :second) = 1')
            ->andWhere('INTREE(c.up, :all) = 1')
            ->orderBy('c.name')
            ->setParameter('first', [$a1->id])
            ->setParameter('second', [$b->id])
            ->setParameter('all', [$a->id, $b->id])
            ->getQuery()
            ->getScalarResult();
        $this->assertSame(['a1x', 'b1'], array_column($result, 'name'));
    }

    public function test_intree_overlapping_ids()
    {
        extract($this->create_forest());
        $class = get_class($a);

        // a1 is below a: its subtree must not show up twice
        $this->assertSame(['a1', 'a1x', 'a2'], $this->intree($class, 'up', [$a->id, $a1->id]));
        $this->assertSame(['a1', 'a1x', 'a2'], $this->intree($class, 'up', [$a1->id, $a->id]));
        $this->assertSame(['a1', 'a1x', 'a2'], $this->intree($class, 'up', [$a->id, $a->id]));

        $qb = new \midgard_query_builder($class);
        $qb->add_constraint('up', 'INTREE', [$a->id, $a1->id]);
        $this->assertSame(3, $qb->count());
    }

    public function test_intree_circular_links()
    {
        extract($this->create_forest());
        $class = get_class($a);

        // a1 -> a1x -> a1 (the API doesn't allow this, but the data might contain it anyway)
        self::$em->createQuery('UPDATE ' . $class . ' c SET c.up = ?0 WHERE c.id = ?1')
            ->execute([$a1x->id, $a1->id]);

        $this->assertSame(['a1', 'a1x'], $this->intree($class, 'up', $a1->id));
        $this->assertSame(['a2'], $this->intree($class, 'up', $a->id));
    }

    public function test_intree_multiple_ids_link_to_other_type()
    {
        extract($this->create_forest());
        $this->purge_all('midgard_article');
        $class = connection::get_fqcn('midgard_article');
        foreach (['a1x', 'a2', 'b', 'c'] as $name) {
            $article = $this->make_object('midgard_article');
            $article->name = 'in_' . $name;
            $article->topic = $$name->id;
            $this->assertTrue($article->create());
        }
        self::$em->clear();

        $this->assertSame(['in_a1x', 'in_a2', 'in_b'], $this->intree($class, 'topic', [$a->id, $b->id]));
        $this->assertSame(['in_a1x', 'in_c'], $this->intree($class, 'topic', [$a1->id, $c->id]));
        $this->assertSame(['in_a1x', 'in_a2'], $this->intree($class, 'topic.up', [$a->id, $b->id]));
    }

    public static function provider_intree_invalid_field()
    {
        return [
            'no link' => ['midgard_topic', 'name', \Doctrine\ORM\Query\QueryException::class],
            'link to type without up field' => ['midgard_topic', 'lang', \midgard_error_exception::class],
            'link through other type' => ['midgard_article', 'topic.lang', \midgard_error_exception::class],
        ];
    }

    #[DataProvider('provider_intree_invalid_field')]
    public function test_intree_invalid_field(string $class, string $field, string $exception)
    {
        // the field is only validated when the query is built
        $qb = new \midgard_query_builder(connection::get_fqcn($class));
        $this->assertTrue($qb->add_constraint($field, 'INTREE', 1));
        $this->expectException($exception);
        $qb->execute();
    }

    public function test_empty_link_constraint()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');

        $topic = $this->make_object('midgard_topic');
        $topic->name = "A_" . __FUNCTION__ . "testOne";
        $topic->extra = "special";
        $topic->create();

        $qb = new \midgard_query_builder($classname);
        $stat = $qb->add_constraint('up', '=', 0);
        $this->assertTrue($stat);
        $this->assertEquals(1, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $stat = $qb->add_constraint('up', '=', $topic->up);
        $this->assertTrue($stat);
        $this->assertEquals(1, $qb->count());

        $qb = new \midgard_query_builder($classname);
        $stat = $qb->add_constraint('up', '<>', 0);
        $this->assertTrue($stat);
        $this->assertEquals(0, $qb->count());

        $topic2 = $this->make_object('midgard_topic');
        $topic2->name = "A_" . __FUNCTION__ . "testTwo";
        $topic2->up = $topic->id;
        $topic2->create();

        $qb = new \midgard_query_builder($classname);
        $stat = $qb->add_constraint('up', '<>', 0);
        $this->assertTrue($stat);
        $this->assertEquals(1, $qb->count());
    }

    public function test_aliased_fieldname()
    {
        self::$em->clear();
        $classname = connection::get_fqcn('midgard_topic');
        $this->purge_all('midgard_topic');
        $topics = $this->_create_topics(__FUNCTION__);

        $cm = self::$em->getClassMetadata($classname);
        $cm->midgard['field_aliases'] = ['name_alias' => 'name'];

        $qb = new \midgard_query_builder($classname);
        $qb->add_constraint('name_alias', '=', $topics[0]->name);
        $this->assertEquals(1, $qb->count());
    }
}
