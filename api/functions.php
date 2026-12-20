<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

function mgd_version() : string
{
    return '1.10.0+git';
}

function mgd_is_guid($input) : bool
{
    if (!is_string($input)) {
        return false;
    }
    return preg_match('/^[0-9a-f]{21,80}$/D', $input) === 1;
}
