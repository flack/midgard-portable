<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test;

use midgard\portable\driver;
use midgard\portable\classgenerator;
use midgard\portable\mgdschema\exception;
use midgard\portable\mgdschema\property;
use midgard\portable\mgdschema\type;
use PHPUnit\Framework\Attributes\DataProvider;
use midgard\portable\mapping\classmetadata;

class driverTest extends testcase
{
    public function test_getAllClassNames()
    {
        $ns = uniqid(__CLASS__ . '\\' . __FUNCTION__);
        $d = sys_get_temp_dir();
        $driver = new driver([TESTDIR . '__files/'], $d, $ns);
        $classnames = $driver->getAllClassNames();
        $this->assertIsArray($classnames);
        $this->assertCount(12, $classnames);
    }

    public function test_loadMetadataForClass()
    {
        $ns = uniqid(__CLASS__ . '\\' . __FUNCTION__);
        $d = sys_get_temp_dir();
        $driver = new driver([TESTDIR . '__files/'], $d, $ns);
        $metadata = new classmetadata($ns . '\\midgard_topic');
        $driver->loadMetadataForClass($ns . '\\midgard_topic', $metadata);

        $this->assertArrayHasKey('metadata_deleted', $metadata->fieldMappings);
        $this->assertArrayHasKey('score', $metadata->fieldMappings);

        $mapping = $metadata->fieldMappings['metadata_approved'];
        $this->assertEquals("datetime", $mapping["type"]);
        $this->assertEquals("0001-01-01 00:00:00", $mapping["options"]["default"]);
    }

    public function test_load_schema_defaults()
    {
        $ns = uniqid(__CLASS__ . '\\' . __FUNCTION__);
        $d = sys_get_temp_dir();
        $driver = new driver([TESTDIR . '__files/defaults/'], $d, $ns);
        $metadata = new classmetadata($ns . '\\default_values');
        $driver->loadMetadataForClass($ns . '\\default_values', $metadata);
        $mappings = $metadata->fieldMappings;

        $this->assertSame('untitled', $mappings['title']['options']['default']);
        $this->assertSame(5, $mappings['counter']['options']['default']);
        $this->assertSame(7, $mappings['ucounter']['options']['default']);
        $this->assertTrue($mappings['flag']['options']['default']);
        $this->assertSame(1.5, $mappings['ratio']['options']['default']);
        $this->assertSame('2000-01-01 12:00:00', $mappings['birthdate']['options']['default']);
        $this->assertArrayNotHasKey('default', $mappings['body']['options'] ?? []);
        $this->assertSame('', $mappings['nodefault']['options']['default']);
        $this->assertArrayNotHasKey('default', $mappings['id']['options']);
    }

    #[DataProvider('provider_unsupported_dbtypes')]
    public function test_unsupported_dbtypes(string $dbtype)
    {
        $type = new type(new \SimpleXMLElement('<type name="test" table="test"/>'));
        $property = new property($type, 'test', 'string');
        $property->set('dbtype', $dbtype);

        $driver = new driver([], sys_get_temp_dir(), uniqid(__CLASS__ . '\\' . __FUNCTION__));
        $this->expectException(exception::class);
        (new \ReflectionMethod($driver, 'parse_dbtype'))->invoke($driver, $property);
    }

    public static function provider_unsupported_dbtypes()
    {
        return [
            ["set('auth')"],
            ["enum('a','b')"],
            ['varchar(13) binary'],
            ['varchar(13) collate utf8_bin'],
        ];
    }

    public function test_duplicate_tablenames()
    {
        $ns = uniqid(__CLASS__ . '\\' . __FUNCTION__);
        $d = sys_get_temp_dir();
        $driver = new driver([TESTDIR . '__files/duplicate_tablenames/'], $d, $ns);
        $classgenerator = new classgenerator($driver->get_manager(), $d . '/mgdschema_classes.php');
        $classgenerator->write($ns);
        include $d . '/mgdschema_classes.php';

        $classname = $ns . '\\midgard_member';
        $classname = get_class(new $classname);
        $metadata_member = new classmetadata($classname);
        $driver->loadMetadataForClass($classname, $metadata_member);
        $this->assertEquals('gid', $metadata_member->midgard['parentfield']);

        $classname = $ns . '\\midgard_group';
        $classname = get_class(new $classname);
        $metadata_group = new classmetadata($classname);
        $driver->loadMetadataForClass($classname, $metadata_group);

        $this->assertCount(2, $metadata_group->midgard['childtypes']);
    }
}
