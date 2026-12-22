<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test;

use Composer\InstalledVersions;

class functionsTest extends testcase
{
    public function test_mgd_version()
    {
        // consumers use the first four characters as major.minor
        $this->assertMatchesRegularExpression('/^\d+\.\d+\./', mgd_version());

        if (str_starts_with(InstalledVersions::getPrettyVersion('openpsa/midgard-portable'), 'dev-')) {
            $composer = json_decode(file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);
            $this->assertSame($composer['extra']['branch-alias']['dev-master'], mgd_version());
        }
    }

    public function test_mgd_is_guid()
    {
        $this->assertFalse(mgd_is_guid(123));
        $this->assertFalse(mgd_is_guid(null));
        $this->assertTrue(mgd_is_guid('f0000000000000000000000000000000000f'));
        $this->assertFalse(mgd_is_guid('hi'));
        $this->assertFalse(mgd_is_guid('xf0000000000000000000000000000000000f'));
        $this->assertTrue(mgd_is_guid('f0000000000000000000000000000000000ff0000000000000000000000000000000000f'));
        $this->assertTrue(mgd_is_guid(str_repeat('a', 21)));
        $this->assertFalse(mgd_is_guid(str_repeat('a', 20)));
        $this->assertTrue(mgd_is_guid(str_repeat('a', 80)));
        $this->assertFalse(mgd_is_guid(str_repeat('a', 81)));
        $this->assertFalse(mgd_is_guid('f0000000000000000000000000000000000f!junk'));
        $this->assertFalse(mgd_is_guid("f0000000000000000000000000000000000f\n"));
    }
}
