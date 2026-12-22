<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

function mgd_version() : string
{
    $version = ltrim(Composer\InstalledVersions::getPrettyVersion('openpsa/midgard-portable'), 'v');
    if (str_starts_with($version, 'dev-')) {
        // branch checkout, so use the branch alias
        $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);
        $version = $composer['extra']['branch-alias']['dev-master'];
    }
    return $version;
}

function mgd_is_guid($input) : bool
{
    if (!is_string($input)) {
        return false;
    }
    return preg_match('/^[0-9a-f]{21,80}$/D', $input) === 1;
}
