<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test\schema;

use midgard\portable\mgdschema\property;
use midgard\portable\mgdschema\type;
use SimpleXMLElement;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class propertyTest extends TestCase
{
    public function test_set()
    {
        $type = new type(new SimpleXMLElement('<test />'));
        $property = new property($type, 'test', 'test');
        $this->assertEquals('test', $property->name);
        $this->assertEquals('test', $property->field);
        $this->assertEquals('test', $property->dbtype);
        $property->set('dbtype', 'test2');
        $property->set('type', 'test3');
        $property->set('link', 'midgard_topic:id');
        $this->assertEquals('test2', $property->dbtype);
        $this->assertIsArray($property->link);
        $this->assertArrayHasKey('target', $property->link);
        $this->assertArrayHasKey('field', $property->link);
        $this->assertEquals('midgard_topic', $property->link['target']);
        $this->assertEquals('id', $property->link['field']);
    }

    public function test_index_guid()
    {
        $type = new type(new SimpleXMLElement('<test />'));
        $property = new property($type, 'test', 'guid');
        $this->assertTrue($property->index);

        $type = new type(new SimpleXMLElement('<test />'));
        $property = new property($type, 'guid', 'guid');
        $this->assertFalse($property->index);
    }

    public function test_index_noidlink()
    {
        $type = new type(new SimpleXMLElement('<test />'));
        $property = new property($type, 'test', 'string');
        $property->set('link', 'midgard_person:guid');
        $this->assertTrue($property->index);
    }

    public static function provider_flag() : array
    {
        return [
            'index yes' => ['index', 'yes', true],
            'index true' => ['index', 'true', true],
            'index no' => ['index', 'no', false],
            'index false' => ['index', 'false', false],
            'unique yes' => ['unique', 'yes', true],
            'unique true' => ['unique', 'true', true],
            'unique false' => ['unique', 'false', false],
        ];
    }

    #[DataProvider('provider_flag')]
    public function test_flag(string $attribute, string $value, bool $expected)
    {
        $type = new type(new SimpleXMLElement('<test />'));
        $property = new property($type, 'test', 'string');
        $property->set($attribute, $value);
        $this->assertSame($expected, $property->$attribute);
    }

    public function test_default_unset()
    {
        $type = new type(new SimpleXMLElement('<test />'));
        $property = new property($type, 'test', 'string');
        $this->assertNull($property->default);
    }

    public static function provider_default() : array
    {
        return [
            'string' => ['string', 'abc', 'abc'],
            'empty string' => ['string', '', ''],
            'numeric string stays string' => ['string', '5', '5'],
            'text' => ['text', 'abc', 'abc'],
            'integer' => ['integer', '5', 5],
            'negative integer' => ['integer', '-5', -5],
            'unsigned integer' => ['unsigned integer', '7', 7],
            'float' => ['float', '1.5', 1.5],
            'float without decimals' => ['float', '1', 1.0],
            'boolean true' => ['boolean', 'true', true],
            'boolean yes' => ['boolean', 'yes', true],
            'boolean 1' => ['boolean', '1', true],
            'boolean false' => ['boolean', 'false', false],
            'boolean 0' => ['boolean', '0', false],
            'bool alias' => ['bool', 'true', true],
            'datetime' => ['datetime', '2000-01-01 12:00:00', '2000-01-01 12:00:00'],
        ];
    }

    #[DataProvider('provider_default')]
    public function test_default(string $proptype, string $value, $expected)
    {
        $type = new type(new SimpleXMLElement('<test />'));
        $property = new property($type, 'test', $proptype);
        $property->set('default', $value);
        $this->assertSame($expected, $property->default);
    }
}
