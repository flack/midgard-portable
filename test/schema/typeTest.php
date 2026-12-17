<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test\schema;

use midgard\portable\mgdschema\type;
use SimpleXMLElement;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class typeTest extends TestCase
{
    public static function provider_flag() : array
    {
        return [
            'metadata true' => ['metadata', 'has_metadata', 'true', true],
            'metadata yes' => ['metadata', 'has_metadata', 'yes', true],
            'metadata false' => ['metadata', 'has_metadata', 'false', false],
            'metadata no' => ['metadata', 'has_metadata', 'no', false],
            'links_as_entities true' => ['links_as_entities', 'links_as_entities', 'true', true],
            'links_as_entities yes' => ['links_as_entities', 'links_as_entities', 'yes', true],
            'links_as_entities false' => ['links_as_entities', 'links_as_entities', 'false', false],
        ];
    }

    #[DataProvider('provider_flag')]
    public function test_flag(string $attribute, string $field, string $value, bool $expected)
    {
        $node = new SimpleXMLElement('<type name="test" ' . $attribute . '="' . $value . '" />');
        $type = new type($node->attributes());
        $this->assertSame($expected, $type->$field);
    }

    public function test_flag_defaults()
    {
        $type = new type((new SimpleXMLElement('<type name="test" />'))->attributes());
        $this->assertTrue($type->has_metadata);
        $this->assertFalse($type->links_as_entities);
    }
}
