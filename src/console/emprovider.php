<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/lgpl.html GNU Lesser General Public License
 */

namespace midgard\portable\console;

use midgard\portable\storage\connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Console\EntityManagerProvider;
use Doctrine\ORM\Tools\Console\EntityManagerProvider\UnknownManagerException;

/**
 * Provides the EntityManager for Doctrine's console commands
 *
 * The config file is only loaded when a command actually needs the EntityManager,
 * so that list and help work without one.
 *
 * @internal
 */
class emprovider implements EntityManagerProvider
{
    public function __construct(private ?string $config = null)
    {
    }

    public function set_config(?string $config) : void
    {
        $this->config = $config;
    }

    /**
     * Returns the config file path set via --config or the default location, if any
     */
    public function find_config() : ?string
    {
        if ($this->config !== null) {
            return $this->config;
        }
        if (defined('OPENPSA_PROJECT_BASEDIR')) {
            $path = OPENPSA_PROJECT_BASEDIR . 'config/midgard-portable.inc.php';
            if (file_exists($path)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * Loads the config file, which is expected to call connection::initialize()
     */
    public static function load_config(string $path) : void
    {
        if (!file_exists($path)) {
            throw new \RuntimeException('Config file ' . $path . ' not found');
        }
        require $path;
    }

    public function getDefaultManager() : EntityManagerInterface
    {
        try {
            return connection::get_em();
        } catch (\Exception) {
            // not initialized yet
        }
        $path = $this->find_config();
        if ($path === null) {
            throw new \RuntimeException('No config file found. Use the --config option to pass its path');
        }
        self::load_config($path);
        return connection::get_em();
    }

    public function getManager(string $name) : EntityManagerInterface
    {
        if ($name !== 'default') {
            throw UnknownManagerException::unknownManager($name, ['default']);
        }
        return $this->getDefaultManager();
    }
}
