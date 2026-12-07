<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\test;

use midgard\portable\command\application;
use midgard\portable\storage\connection;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

class applicationTest extends testcase
{
    private function run_app(array $input, int $expected = Command::SUCCESS) : string
    {
        $app = new application;
        $app->setAutoExit(false);
        $app->setCatchExceptions(false);
        $tester = new ApplicationTester($app);
        $this->assertSame($expected, $tester->run($input));
        return $tester->getDisplay();
    }

    /**
     * Makes the next command load the config file itself, like in a fresh process
     */
    private static function reset_connection()
    {
        (new \ReflectionProperty(connection::class, 'instance'))->setValue(null, null);
    }

    private function prepare_groups()
    {
        self::prepare_connection('membership/');
        $tool = new SchemaTool(self::$em);
        $classes = self::$em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($classes);
        $tool->createSchema($classes);

        foreach (['visible', 'deleted'] as $name) {
            $group = $this->make_object('midgard_group');
            $group->name = $name;
            $this->assert_api('create', $group);
        }
        $this->assert_api('delete', $group);
    }

    public function test_list()
    {
        self::reset_connection();
        $output = $this->run_app(['command' => 'list']);
        $this->assertStringContainsString('schema', $output);

        // listing must not initialize()
        $this->expectExceptionMessage('Not initialized');
        connection::get_em();
    }

    public function test_config_option()
    {
        self::reset_connection();
        $output = $this->run_app([
            'command' => 'orm:mapping:describe',
            'entityName' => 'applicationCommandTest\\midgard_group',
            '--config' => __DIR__ . '/__files/application_config.php'
        ]);
        $this->assertStringContainsString('applicationCommandTest\midgard_group', $output);
        $this->assertStringContainsString('"grp"', $output);
    }

    public function test_missing_config()
    {
        self::reset_connection();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not found');
        $this->run_app([
            'command' => 'orm:info',
            '--config' => __DIR__ . '/__files/nonexistent.php'
        ]);
    }

    public function test_info()
    {
        self::prepare_connection('membership/');
        $output = $this->run_app(['command' => 'orm:info']);
        $this->assertStringContainsString('[OK]', $output);
        $this->assertStringContainsString('midgard_group', $output);
    }

    public function test_run_dql_hides_deleted()
    {
        $this->prepare_groups();
        $output = $this->run_app([
            'command' => 'orm:run-dql',
            'dql' => 'SELECT g.name FROM ' . connection::get_fqcn('midgard_group') . ' g'
        ]);
        $this->assertStringContainsString('visible', $output);
        $this->assertStringNotContainsString('deleted', $output);
    }

    public function test_run_sql()
    {
        $this->prepare_groups();
        $output = $this->run_app([
            'command' => 'dbal:run-sql',
            'sql' => 'SELECT name FROM grp ORDER BY id'
        ]);
        $this->assertStringContainsString('visible', $output);
        $this->assertStringContainsString('deleted', $output);
    }
}
