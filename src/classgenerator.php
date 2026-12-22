<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable;

use midgard\portable\mgdschema\manager;
use midgard\portable\mgdschema\type;
use midgard\portable\mgdschema\translator;
use midgard\portable\api\mgdobject;
use midgard\portable\api\user;
use midgard\portable\api\parameter;
use midgard\portable\api\person;
use midgard\portable\api\repligard;
use midgard\portable\api\attachment;
use midgard\portable\api\metadata;
use midgard\portable\storage\type\datetime;

/**
 * @internal
 */
class classgenerator
{
    /**
     * Core types that have more/different features than mgdobject
     */
    private const BASE_CLASSES = [
        'midgard_user' => 'base_user',
        'midgard_person' => 'base_person',
        'midgard_parameter' => 'base_parameter',
        'midgard_repligard' => 'base_repligard',
        'midgard_attachment' => 'base_attachment',
    ];

    private string $output = '';

    private readonly string $filename;

    private readonly manager $manager;

    private bool $dev_mode = false;

    public function __construct(manager $manager, string $filename, bool $dev_mode = false)
    {
        $this->manager = $manager;
        $this->filename = $filename;
        $this->dev_mode = $dev_mode;
    }

    private function add_line(string $line, bool $force_break = false)
    {
        $this->output .= $line;
        if ($force_break || $this->dev_mode) {
            $this->output .= "\n";
        } else {
            $this->output .= ' ';
        }
    }

    public function write(string $namespace = '')
    {
        $types = $this->manager->get_types();
        uasort($types, function (type $a, type $b) {
            return strnatcmp($this->get_base_class($a), $this->get_base_class($b));
        });

        $this->add_line('<?php');

        if (!empty($namespace)) {
            $this->add_line('namespace ' . $namespace . ';');
            $this->add_line('use ' . mgdobject::class . ' as midgard_object;');
            $this->add_line('use midgard_datetime;');
        }
        $this->add_line('use ' . user::class . ' as base_user;');
        $this->add_line('use ' . person::class . ' as base_person;');
        $this->add_line('use ' . parameter::class . ' as base_parameter;');
        $this->add_line('use ' . repligard::class . ' as base_repligard;');
        $this->add_line('use ' . attachment::class . ' as base_attachment; ');
        $this->add_line('use ' . metadata::class . ' as midgard_metadata; ');

        foreach ($types as $type) {
            $this->convert_type($type);
        }

        $this->register_aliases($namespace);

        // has to be in the same directory, rename() is only atomic within the same filesystem
        $tmpfile = $this->filename . '.' . bin2hex(random_bytes(12));

        if (   file_put_contents($tmpfile, $this->output) === false
            || !rename($tmpfile, $this->filename)) {
            @unlink($tmpfile);
            throw new \RuntimeException('Could not write ' . $this->filename);
        }
    }

    private function get_base_class(type $type) : string
    {
        return self::BASE_CLASSES[$type->name] ?? $type->extends;
    }

    private function register_aliases(string $namespace)
    {
        $prefix = $this->get_class_prefix($namespace);

        foreach ($this->manager->get_types() as $type) {
            if (   $prefix !== ''
                && !class_exists($type->name)) {
                $this->add_line('class_alias( "' . $prefix . $type->name . '", "' . $type->name . '");');
            }
        }

        foreach ($this->manager->get_inherited_mapping() as $child => $parent) {
            $this->add_line('class_alias( "' . $prefix . $parent . '", "' . $prefix . $child . '");');
            if (   $prefix !== ''
                && !class_exists($child)) {
                $this->add_line('class_alias( "' . $prefix . $parent . '", "' . $child . '");');
            }
        }
    }

    private function get_class_prefix(string $namespace) : string
    {
        if ($namespace === '') {
            return '';
        }
        return str_replace('\\', '\\\\', $namespace) . '\\\\';
    }

    private function convert_type(type $type)
    {
        $this->begin_class($type);
        $objects = $this->write_properties($type);

        $this->write_constructor($objects);

        $this->write_parent_getter($type);

        $this->end_class();
    }

    private function write_properties(type $type) : array
    {
        $objects = [];

        foreach ($type->get_properties() as $name => $property) {
            if ($name == 'guid') {
                continue;
            }
            $line = ' protected $' . $name;
            $default = null;
            switch (translator::to_constant($property->type)) {
                case translator::TYPE_BOOLEAN:
                    $default = 'false';
                    break;
                case translator::TYPE_FLOAT:
                    $default = '0.0';
                    break;
                case translator::TYPE_UINT:
                    if ($name == $type->primaryfield) {
                        // no default value for identifier, because otherwise, Doctrine will think it's a detached entity
                        break;
                    }
                case translator::TYPE_INT:
                    $default = '0';
                    break;
                case translator::TYPE_GUID:
                case translator::TYPE_STRING:
                case translator::TYPE_LONGTEXT:
                    $default = "''";
                    break;
                case translator::TYPE_TIMESTAMP:
                    $objects[$name] = 'new midgard_datetime(' . var_export($property->default ?? datetime::DEFAULT_DATE, true) . ')';
                    break;
            }
            if (   $default !== null
                   // we need to skip working links because in this case, Doctrine expects objects as values
                && !$property->link) {
                $line .= ' = ' . ($property->default !== null ? var_export($property->default, true) : $default);
            }
            $this->add_line($line . ';');
        }
        return $objects;
    }

    private function write_constructor(array $objects)
    {
        if (!empty($objects)) {
            $this->add_line('public function __construct($id = null) {');
            foreach ($objects as $name => $code) {
                $this->add_line('$this->' . $name . ' = ' . $code . ';');
            }
            $this->add_line('parent::__construct($id);');
            $this->add_line('}');
        }
    }

    private function write_parent_getter(type $type)
    {
        $candidates = [];

        if (!empty($type->upfield)) {
            $candidates[] = $type->upfield;
        }
        if (!empty($type->parentfield)) {
            $candidates[] = $type->parentfield;
        }
        if (empty($candidates)) {
            return;
        }

        $this->add_line('public function get_parent() {');
        $this->add_line(' return $this->load_parent(' . var_export($candidates, true) . ');');
        $this->add_line('}');
    }

    private function write_annotations(type $type)
    {
        $this->add_line('/**', true);
        $properties = $type->get_properties();
        foreach ($type->field_aliases as $alias => $target) {
            $properties[$alias] = clone $properties[$target];
            $properties[$alias]->description = 'Alias for ' . $target;
        }
        // guid is documented in the base classes (read-only in dbobject, writable in repligard)
        unset($properties['guid']);
        foreach ($properties as $name => $property) {
            if (!str_starts_with($property->name, 'metadata_')) {
                $line = translator::to_phptype($property->type) . ' $' . $name;
                if ($property->description) {
                    $line .= ' ' . trim($property->description);
                }
                $this->add_line(' * @property ' . $line, true);
            }
        }
        foreach ($type->get_mixins() as $name => $mixin) {
            $this->add_line(' * @property ' . $mixin->name . ' $' . $name, true);
        }
        $this->add_line('*/', true);
    }

    private function begin_class(type $type)
    {
        $this->write_annotations($type);
        $this->add_line('class ' . $type->name . ' extends ' . $this->get_base_class($type));
        $mixins = $type->get_mixins();
        $interfaces = array_filter(array_map(function (string $name) {
            if (interface_exists('\\midgard\\portable\\storage\\interfaces\\' . $name)) {
                return '\\midgard\\portable\\storage\\interfaces\\' . $name;
            }
            return false;
        }, array_keys($mixins)));

        if (!empty($interfaces)) {
            $this->add_line(' implements ' . implode(', ', $interfaces));
        }
        $this->add_line('{');
    }

    private function end_class()
    {
        $this->add_line('}');
    }
}
