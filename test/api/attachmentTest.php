<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test;

use midgard_connection;
use midgard\portable\api\blob;
use midgard\portable\api\error\exception;
use midgard\portable\storage\connection;
use Monolog\Handler\TestHandler;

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

    public function test_purge_blob()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $att = $topic->create_attachment(__FUNCTION__);
        $blob = new blob($att);
        $this->assertTrue($blob->write_content('X'));
        $this->assert_api('update', $att);
        $path = $blob->get_path();

        // soft delete keeps the file, so that the attachment can be undeleted
        $this->assert_api('delete', $att);
        $this->assertFileExists($path);

        $this->assert_api('purge', $att);
        $this->assertFileDoesNotExist($path);
    }

    public function test_purge_blob_failure()
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can delete files in read-only directories');
        }
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $att = $topic->create_attachment(__FUNCTION__);
        $blob = new blob($att);
        $this->assertTrue($blob->write_content('X'));
        $this->assert_api('update', $att);
        $path = $blob->get_path();

        // synchronizer\blob deletes the file after the flush, and objectmanager::purge()
        // resets the error afterwards, so the failure is only logged
        $log = new TestHandler;
        connection::log()->pushHandler($log);
        chmod(dirname($path), 0555);
        try {
            $this->assert_api('purge', $att);
        } finally {
            chmod(dirname($path), 0777);
            connection::log()->popHandler();
        }
        $this->assertFileExists($path);
        $this->assertTrue($log->hasCriticalThatPasses(
            fn($record) => str_contains($record['context']['exception']->getMessage(), 'Could not delete blob file')
                && str_contains($record['context']['exception']->getMessage(), $path)
        ));
        unlink($path);

        $qb = new \midgard_query_builder(connection::get_fqcn('midgard_attachment'));
        $qb->add_constraint('guid', '=', $att->guid);
        $qb->include_deleted();
        $this->assertCount(0, $qb->execute(), 'the record is purged regardless');
    }

    public function test_purge_without_blob()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $att = $topic->create_attachment(__FUNCTION__);
        $this->assert_api('purge', $att);
        $this->assertSame('', $att->location);
    }

    private function create_attachment_with_blob(string $name) : array
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $att = $topic->create_attachment($name);
        $blob = new blob($att);
        $this->assertTrue($blob->write_content('X'));
        $this->assert_api('update', $att);
        return [$att, $blob->get_path()];
    }

    public function test_doctrine_remove_purges_blob()
    {
        [$att, $path] = $this->create_attachment_with_blob(__FUNCTION__);

        $managed = self::$em->find(get_class($att), $att->id);
        self::$em->remove($managed);
        self::$em->flush();
        $this->assertFileDoesNotExist($path);
    }

    public function test_doctrine_remove_proxy_purges_blob()
    {
        [$att, $path] = $this->create_attachment_with_blob(__FUNCTION__);

        $proxy = self::$em->getReference(get_class($att), $att->id);
        $this->assertTrue(self::$em->getUnitOfWork()->isUninitializedObject($proxy));
        self::$em->remove($proxy);
        self::$em->flush();
        $this->assertFileDoesNotExist($path);
    }

    public function test_doctrine_remove_rollback_keeps_blob()
    {
        [$att, $path] = $this->create_attachment_with_blob(__FUNCTION__);

        // a failed flush closes its EntityManager, so use a second one on the same connection.
        // It shares the event manager, and with it the subscriber
        $evm = self::$em->getEventManager();
        $em = new \Doctrine\ORM\EntityManager(self::$em->getConnection(), self::$em->getConfiguration(), $evm);
        // runs inside the transaction, after the DELETE
        $failing = new class {
            public function postRemove()
            {
                throw new \RuntimeException('postRemove failed');
            }
        };
        $evm->addEventListener([\Doctrine\ORM\Events::postRemove], $failing);
        try {
            $em->remove($em->find(get_class($att), $att->id));
            try {
                $em->flush();
                $this->fail('flush should have failed');
            } catch (\RuntimeException $e) {
                $this->assertSame('postRemove failed', $e->getMessage());
            }
        } finally {
            $evm->removeEventListener([\Doctrine\ORM\Events::postRemove], $failing);
        }
        $this->assertFileExists($path);

        // the next flush doesn't purge the failed flush's files
        $other = $this->make_object('midgard_topic');
        $this->assert_api('create', $other);
        $this->assertFileExists($path);

        $table = self::$em->getConnection()->createSchemaManager()->introspectTable('blobs');
        if (   $table->hasOption('engine')
            && in_array($table->getOption('engine'), ['MyISAM', 'Aria'], true)) {
            // no transactions, so the row stays deleted and the file is left behind
            $this->assertNull(self::$em->find(get_class($att), $att->id));
            unlink($path);
            return;
        }
        $this->assertNotNull(self::$em->find(get_class($att), $att->id), 'the delete was rolled back');
        $this->assert_api('purge', $att);
        $this->assertFileDoesNotExist($path);
    }

    public function test_purge_attachments_blob()
    {
        $topic = $this->make_object('midgard_topic');
        $this->assert_api('create', $topic);
        $paths = [];
        foreach (['one', 'two', 'three'] as $name) {
            $att = $topic->create_attachment($name);
            $blob = new blob($att);
            $this->assertTrue($blob->write_content($name));
            $this->assert_api('update', $att);
            $paths[$name] = $blob->get_path();
        }

        $this->assertSame(1, $topic->purge_attachments(['name' => 'one']));
        $this->assertFileDoesNotExist($paths['one']);
        $this->assertFileExists($paths['two']);

        $this->assertSame(1, $topic->purge_attachments(['name' => 'two'], false));
        $this->assertFileExists($paths['two']);
        unlink($paths['two']);

        $topic->create_attachment('empty');
        $this->assertSame(2, $topic->purge_attachments());
        $this->assertFileDoesNotExist($paths['three']);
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

    public function test_delete_attachments_batch()
    {
        $topic = $this->make_object('midgard_topic');
        $topic->create();
        $one = $topic->create_attachment('one');
        $two = $topic->create_attachment('two');
        $three = $topic->create_attachment('three');
        $three->delete();

        // load the repligard entries and one attachment, so that they are managed by the entity manager
        $classname = connection::get_fqcn('midgard_repligard');
        foreach ([$one->guid, $two->guid] as $guid) {
            $this->assertNotNull(self::$em->find($classname, $guid));
        }
        $managed = self::$em->find(get_class($one), $one->id);

        $this->assertSame(2, $topic->delete_attachments());
        $this->assertSame(MGD_ERR_OK, midgard_connection::get_instance()->get_error());
        $this->assertFalse(self::$em->contains($managed));
        $this->assertCount(0, $topic->find_attachments());

        foreach ([$one, $two] as $att) {
            $qb = new \midgard_query_builder($classname);
            $qb->add_constraint('guid', '=', $att->guid);
            $results = $qb->execute();
            $this->assertCount(1, $results);
            $this->assertEquals(MGD_OBJECT_ACTION_DELETE, $results[0]->object_action, $att->guid);

            $raw = self::$em->getConnection()->fetchOne(
                'SELECT object_action FROM repligard WHERE guid = ?', [$att->guid]
            );
            $this->assertEquals(MGD_OBJECT_ACTION_DELETE, $raw, $att->guid);

            $qb = new \midgard_query_builder(get_class($att));
            $qb->add_constraint('guid', '=', $att->guid);
            $qb->include_deleted();
            $results = $qb->execute();
            $this->assertTrue($results[0]->metadata->deleted);
            $this->assertSame($att->metadata->revision + 1, $results[0]->metadata->revision);
            $this->assertGreaterThanOrEqual($att->metadata->revised->format('U'), $results[0]->metadata->revised->format('U'));
        }

        // already deleted, so it's not touched
        $qb = new \midgard_query_builder(get_class($three));
        $qb->add_constraint('guid', '=', $three->guid);
        $qb->include_deleted();
        $this->assertSame($three->metadata->revision, $qb->execute()[0]->metadata->revision);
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
