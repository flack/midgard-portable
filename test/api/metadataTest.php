<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test;

use midgard\portable\api\person;

class metadataTest extends testcase
{
    private person $person;

    public static function setupBeforeClass() : void
    {
        parent::setupBeforeClass();

        $classes = self::get_metadata([
            'midgard_topic',
            'midgard_article',
            'midgard_user',
            'midgard_person',
            'midgard_repligard',
        ]);
        $tool = new \Doctrine\ORM\Tools\SchemaTool(self::$em);
        $tool->dropSchema($classes);
        $tool->createSchema($classes);
    }

    protected function setUp() : void
    {
        $this->person = self::create_user();
    }

    public function test_alternate_fieldname()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();

        $this->assertFalse($topic->metadata->navnoentry);

        $topic->metadata->navnoentry = true;
        $this->assert_api('update', $topic);

        $topic = $this->make_object('midgard_topic', $topic->guid);
        $this->assertTrue($topic->metadata->navnoentry);
    }

    public function test_isset()
    {
        $topic = $this->make_object('midgard_topic');

        $this->assertTrue(isset($topic->metadata->published));
        $this->assertFalse(isset($topic->metadata->something));
    }

    public function test_create()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();

        $this->assertNotEquals('0000-01-01 00:00:00', $topic->metadata->created->format('Y-m-d H:i:s'));
        $this->assertEquals($topic->metadata->created->format('Y-m-d H:i:s'), $topic->metadata->revised->format('Y-m-d H:i:s'));
        $this->assertEquals($this->person->guid, $topic->metadata->creator);
        $this->assertEquals($topic->metadata->creator, $topic->metadata->revisor);

        self::$em->clear();

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertEquals($topic->metadata->created->format('Y-m-d H:i:s'), $loaded->metadata->created->format('Y-m-d H:i:s'));
    }

    public function test_update()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $topic->create();

        // Backdate the timestamps, so that update() is guaranteed to set a later revised time
        $past = '2000-01-01 00:00:00';
        self::$em->getConnection()->executeStatement(
            'UPDATE topic SET metadata_created = ?, metadata_revised = ? WHERE id = ?',
            [$past, $past, $topic->id]
        );
        $topic = $this->make_object('midgard_topic', $topic->id);
        $this->assertEquals($past, $topic->metadata->revised->format('Y-m-d H:i:s'));

        $person = self::create_user();

        $topic->name = __FUNCTION__ . '2';
        $topic->update();

        $this->assertGreaterThan(strtotime($past . ' UTC'), (int) $topic->metadata->revised->format('U'));
        $this->assertEquals($past, $topic->metadata->created->format('Y-m-d H:i:s'));
        $this->assertEquals(1, $topic->metadata->revision);

        self::$em->clear();

        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertEquals($topic->metadata->revision, $loaded->metadata->revision);
        $this->assertEquals($person->guid, $loaded->metadata->revisor);
        $this->assertEquals(309, $topic->metadata->size);
        $this->assertEquals(309, $loaded->metadata->size);
    }

    public function test_update_size()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $this->assert_api('create', $topic);
        $initial = $topic->metadata->size;

        // with the metadata helper initialized
        $loaded = $this->make_object('midgard_topic', $topic->id);
        $this->assertSame($initial, $loaded->metadata->size);
        $loaded->title = str_repeat('x', 100);
        $this->assert_api('update', $loaded);
        $first = $loaded->metadata->size;
        $this->assertGreaterThanOrEqual($initial + 100, $first);
        $this->assertSame($first, $this->make_object('midgard_topic', $topic->id)->metadata->size);

        // without the metadata helper initialized
        $loaded = $this->make_object('midgard_topic', $topic->id);
        $loaded->title = str_repeat('x', 200);
        $this->assert_api('update', $loaded);
        $second = $loaded->metadata->size;
        $this->assertSame($first + 100, $second);
        $this->assertSame($second, $this->make_object('midgard_topic', $topic->id)->metadata->size);
    }

    public function test_delete()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->name = __FUNCTION__;
        $stat = $topic->create();
        $this->assertTrue($stat, \midgard_connection::get_instance()->get_error_string());
        $stat = $topic->delete();
        $this->assertTrue($stat, \midgard_connection::get_instance()->get_error_string());

        $this->assertNotEquals('0000-01-01 00:00:00', $topic->metadata->revised->format('Y-m-d H:i:s'));
        $this->assertEquals(1, $topic->metadata->revision, 'Unexpected revision number');
        $this->assertTrue($topic->metadata->deleted);
        // the deleted flag and the revision count towards the size
        $this->assertEquals(309, $topic->metadata->size);
        self::$em->getFilters()->disable('softdelete');
        $size = self::$em->getConnection()->fetchOne('SELECT metadata_size FROM ' . self::$em->getClassMetadata(get_class($topic))->getTableName() . ' WHERE id = ' . $topic->id);
        self::$em->getFilters()->enable('softdelete');
        $this->assertEquals(309, $size);
    }
}
