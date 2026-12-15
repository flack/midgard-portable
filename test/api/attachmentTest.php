<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test;

use midgard_connection;
use midgard\portable\api\error\exception;
use midgard\portable\storage\connection;

class attachmentTest extends testcase
{
    public static function setupBeforeClass() : void
    {
        parent::setupBeforeClass();
        $tool = new \Doctrine\ORM\Tools\SchemaTool(self::$em);
        $factory = self::$em->getMetadataFactory();
        $classes = $factory->getAllMetadata();
        $tool->dropSchema($classes);
        $tool->createSchema($classes);

        midgard_connection::get_instance()->config->create_blobdir();
    }

    public function test_create()
    {
        $att = $this->make_object('midgard_attachment');

        $this->assertFalse($att->create());

        $topic = $this->make_object('midgard_topic');
        $topic->create();

        $att->parentguid = $topic->guid;
        $this->assertTrue($att->create(), midgard_connection::get_instance()->get_error_string());
    }

    public function test_has_attachments()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();

        $this->assertFalse($topic->has_attachments());

        $att = $this->make_object('midgard_attachment');
        $att->parentguid = $topic->guid;
        $att->create();

        $this->assertTrue($topic->has_attachments());
    }

    public function test_list_attachments()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();

        $this->assertEquals([], $topic->list_attachments());

        $att = $this->make_object('midgard_attachment');
        $att->parentguid = $topic->guid;
        $att->create();

        $attachments = $topic->list_attachments();
        $this->assertCount(1, $attachments);
        $this->assertEquals($attachments[0]->guid, $att->guid);
    }

    public function test_attachments_invalid_constraint()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();
        $topic->create_attachment('one');
        $topic->create_attachment('two');
        $constraints = ['bogus' => 'x'];

        foreach (['find_attachments', 'delete_attachments', 'purge_attachments'] as $method) {
            try {
                $topic->$method($constraints);
                $this->fail($method . ' did not throw');
            } catch (exception $e) {
                $this->assertSame(MGD_ERR_INVALID_PROPERTY, $e->getCode(), $method);
            }
        }
        $this->assertCount(2, $topic->find_attachments());
    }

    public function test_purge_attachments_deleted()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();
        $topic->create_attachment('one');
        $topic->create_attachment('two');
        $topic->create_attachment('three');

        $this->assertSame(1, $topic->delete_attachments(['name' => 'one']));
        $this->assertCount(2, $topic->find_attachments());

        $this->assertSame(0, $topic->purge_attachments(['name' => 'bogus']));
        $this->assertSame(2, $topic->purge_attachments(['name' => 'one']) + $topic->purge_attachments(['name' => 'two']));
        $this->assertCount(1, $topic->find_attachments());

        $topic->delete_attachments();
        $this->assertSame(1, $topic->purge_attachments());

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_attachment'));
        $qb->add_constraint('parentguid', '=', $topic->guid);
        $qb->include_deleted();
        $this->assertCount(0, $qb->execute());
    }

    public function test_purge_attachments_repligard()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();
        $one = $topic->create_attachment('one');
        $two = $topic->create_attachment('two');
        $two->delete();

        // load the repligard entries, so that they are managed by the entity manager
        $classname = connection::get_fqcn('midgard_repligard');
        foreach ([$one->guid, $two->guid] as $guid) {
            $this->assertNotNull(self::$em->find($classname, $guid));
        }

        $this->assertSame(2, $topic->purge_attachments());
        $this->assertSame(MGD_ERR_OK, midgard_connection::get_instance()->get_error());

        foreach ([$one->guid, $two->guid] as $guid) {
            $qb = new \midgard_query_builder($classname);
            $qb->add_constraint('guid', '=', $guid);
            $results = $qb->execute();
            $this->assertCount(1, $results);
            $this->assertEquals(MGD_OBJECT_ACTION_PURGE, $results[0]->object_action, $guid);

            $raw = self::$em->getConnection()->fetchOne(
                'SELECT object_action FROM repligard WHERE guid = ?', [$guid]
            );
            $this->assertEquals(MGD_OBJECT_ACTION_PURGE, $raw, $guid);
        }
    }

    public function test_create_attachment()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();

        $this->assertEquals([], $topic->list_attachments());
        $att = $topic->create_attachment('name');
        $this->assertEquals(MGD_ERR_OK, midgard_connection::get_instance()->get_error());
        $this->assertInstanceOf(connection::get_fqcn('midgard_attachment'), $att);

        $att = $topic->create_attachment('name');
        $this->assertEquals(MGD_ERR_OBJECT_NAME_EXISTS, midgard_connection::get_instance()->get_error());
        $this->assertNull($att);

        $attachments = $topic->list_attachments();
        $this->assertCount(1, $attachments);
        $this->assertSame('', $attachments[0]->location);
    }

    public function test_create_attachment_unsaved()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assertNull($topic->create_attachment('name'));
        $this->assertEquals(MGD_ERR_OBJECT_NO_PARENT, midgard_connection::get_instance()->get_error());

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_attachment'));
        $qb->add_constraint('parentguid', '=', '');
        $this->assertCount(0, $qb->execute());
    }
}
