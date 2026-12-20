<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\api;

use midgard\portable\storage\synchronizer;

/**
 * @property string $guid
 * @property string $typename
 * @property integer $object_action
 */
class repligard extends dbobject
{
    protected $typename = '';

    protected $object_action = synchronizer\repligard::ACTION_NONE;
}
