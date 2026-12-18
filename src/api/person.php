<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\api;

use midgard\portable\storage\connection;
use midgard\portable\api\error\exception;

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

    /**
     * Deleting a person deactivates its user accounts
     */
    public function delete() : bool
    {
        if (!parent::delete()) {
            return false;
        }
        foreach ($this->get_users(true) as $user) {
            $user->active = false;
            $user->update();
        }
        exception::ok();
        return true;
    }

    /**
     * Purging a person deletes its user accounts
     */
    public function purge() : bool
    {
        if (!parent::purge()) {
            return false;
        }
        foreach ($this->get_users() as $user) {
            $user->delete();
        }
        exception::ok();
        return true;
    }

    /**
     * @return user[]
     */
    private function get_users(bool $active_only = false) : array
    {
        $criteria = ['person' => $this->guid];
        if ($active_only) {
            $criteria['active'] = true;
        }
        return connection::get_em()
            ->getRepository(connection::get_fqcn('midgard_user'))
            ->findBy($criteria);
    }
}
