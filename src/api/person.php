<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\api;

/**
 * @property integer $id Local non-replication-safe database identifier
 * @property-read string $guid
 * @property string $firstname First name of the person
 * @property string $lastname Last name of the person
 */
class person extends mgdobject
{
    private int $id = 0;

    protected string $guid = '';

    protected $firstname = '';

    protected $lastname = '';
}
