<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\filter;

use midgard\portable\storage\interfaces\metadata;
use Doctrine\ORM\Mapping\ClassMetaData;
use Doctrine\ORM\Query\Filter\SQLFilter;

/**
 * @internal
 */
class softdelete extends SQLFilter
{
    public function addFilterConstraint(ClassMetadata $targetEntity, $targetTableAlias)
    {
        if (!$targetEntity->reflClass->implementsInterface(metadata::class)) {
            return "";
        }
        return $targetTableAlias . '.' . metadata::DELETED_FIELD . ' = 0';
    }
}
