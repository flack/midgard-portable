<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

class midgard_datetime extends DateTime
{
    public function __construct($time = 'now', $timezone = null)
    {
        parent::__construct($time, $timezone ?? new DateTimeZone('UTC'));
    }

    public function __toString()
    {
        return $this->format('c');
    }
}
