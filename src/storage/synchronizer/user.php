<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\synchronizer;

use midgard\portable\api;
use midgard\portable\storage\connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Makes user accounts follow their person's lifecycle: deleting a person deactivates
 * its accounts, purging it removes them
 *
 * The accounts are changed with DQL inside the person's flush transaction, so they are
 * committed or rolled back together with it. Managed instances are updated after the commit
 *
 * The subscriber decides when the methods run
 *
 * @internal
 */
class user
{
    private const DEACTIVATE = 1;
    private const REMOVE = 2;

    /**
     * Account changes to write once the person's own query has run
     *
     * @var \WeakMap<api\person, array{0: int, 1: string}> action and person guid
     */
    private \WeakMap $pending;

    /**
     * Guids of persons whose accounts were deactivated in the current flush
     *
     * @var string[]
     */
    private array $deactivated = [];

    /**
     * Accounts removed in the current flush
     *
     * @var array<int, string> id => guid
     */
    private array $removed = [];

    public function __construct()
    {
        $this->pending = new \WeakMap;
    }

    /**
     * At the start of onFlush: drops what a failed flush left behind.
     * Its changes were rolled back, so managed instances must stay as they are
     */
    public function reset() : void
    {
        $this->deactivated = [];
        $this->removed = [];
    }

    /**
     * For scheduled updates in onFlush
     *
     * @param array $changeset The entity's change set from the UnitOfWork
     */
    public function track_update(api\dbobject $entity, array $changeset) : void
    {
        if (   $entity instanceof api\person
            && isset($changeset['metadata_deleted'])
            && !$changeset['metadata_deleted'][0]
            && $changeset['metadata_deleted'][1]) {
            $this->pending[$entity] = [self::DEACTIVATE, $entity->guid];
        }
    }

    /**
     * For scheduled deletions in onFlush, while the row is still there.
     * An uninitialized proxy must be loaded first, with the softdelete filter off
     * (see subscriber::on_remove()): loading it on access would fail for deleted objects
     */
    public function track_remove(api\dbobject $entity) : void
    {
        if ($entity instanceof api\person) {
            $this->pending[$entity] = [self::REMOVE, $entity->guid];
        }
    }

    /**
     * For postUpdate/postRemove: they run inside the flush transaction (unlike onFlush),
     * so the change is committed or rolled back together with the person itself
     */
    public function write_pending(api\dbobject $entity, EntityManagerInterface $em) : void
    {
        if (!isset($this->pending[$entity])) {
            return;
        }
        [$action, $guid] = $this->pending[$entity];
        unset($this->pending[$entity]);
        $classname = connection::get_fqcn('midgard_user');

        if ($action === self::DEACTIVATE) {
            $em->createQueryBuilder()
                ->update($classname, 'u')
                ->set('u.active', ':active')
                ->where('u.person = :person')
                ->andWhere('u.active = :was_active')
                ->setParameter('active', false)
                ->setParameter('was_active', true)
                ->setParameter('person', $guid)
                ->getQuery()
                ->execute();
            $this->deactivated[] = $guid;
            return;
        }

        $accounts = $em->createQueryBuilder()
            ->select('u.id, u.guid')
            ->from($classname, 'u')
            ->where('u.person = :person')
            ->setParameter('person', $guid)
            ->getQuery()
            ->getArrayResult();

        if (!empty($accounts)) {
            $em->createQueryBuilder()
                ->delete($classname, 'u')
                ->where('u.id IN (:ids)')
                ->setParameter('ids', array_column($accounts, 'id'))
                ->getQuery()
                ->execute();
            repligard::update_db($em, array_column($accounts, 'guid'), repligard::ACTION_PURGE);
            $this->removed += array_column($accounts, 'guid', 'id');
        }
    }

    /**
     * For postFlush, after the commit, so that a rollback doesn't leave managed instances
     * out of sync: deactivated accounts get active = false, removed ones are detached
     */
    public function sync_em(EntityManagerInterface $em) : void
    {
        $deactivated = $this->deactivated;
        $removed = $this->removed;
        $this->reset();
        if (empty($deactivated) && empty($removed)) {
            return;
        }

        $uow = $em->getUnitOfWork();
        $rootname = $em->getClassMetadata(connection::get_fqcn('midgard_user'))->rootEntityName;

        if (!empty($deactivated)) {
            foreach ($uow->getIdentityMap()[$rootname] ?? [] as $account) {
                // an uninitialized proxy loads the current values anyway
                if (   !$uow->isUninitializedObject($account)
                    && $account->active
                    && in_array($account->person, $deactivated, true)) {
                    $account->active = false;
                    $uow->setOriginalEntityProperty(spl_object_id($account), 'active', false);
                }
            }
        }

        if (!empty($removed)) {
            repligard::sync_em($em, array_values($removed), repligard::ACTION_PURGE);
            foreach (array_keys($removed) as $id) {
                if ($account = $uow->tryGetById($id, $rootname)) {
                    $em->detach($account);
                }
            }
        }
    }
}
