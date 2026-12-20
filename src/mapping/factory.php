<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */
namespace midgard\portable\mapping;

use Doctrine\ORM\Mapping\ClassMetadataFactory;

/**
 * @internal
 */
class factory extends ClassMetadataFactory
{
    protected function newClassMetadataInstance($className)
    {
        return new classmetadata($className);
    }
}
