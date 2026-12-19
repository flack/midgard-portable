<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage;

use midgard\portable\storage\interfaces\metadata;
use midgard\portable\api\dbobject;
use midgard\portable\api\repligard;
use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\Events;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\Persistence\Event\LifecycleEventArgs;

/**
 * @internal
 */
class subscriber implements EventSubscriber
{
    private synchronizer\repligard $repligard;

    private synchronizer\metadata $metadata;

    private synchronizer\blob $blob;

    private synchronizer\user $user;

    public function __construct()
    {
        $this->repligard = new synchronizer\repligard;
        $this->metadata = new synchronizer\metadata;
        $this->blob = new synchronizer\blob;
        $this->user = new synchronizer\user;
    }

    public function onFlush(OnFlushEventArgs $args)
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $this->blob->reset();
        $this->user->reset();

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            $this->on_create($entity, $em);
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            $this->on_update($entity, $em);
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            $this->on_remove($entity, $em);
        }
    }

    private function on_create(dbobject $entity, EntityManagerInterface $em)
    {
        $cm = $em->getClassMetadata(get_class($entity));
        if (   !($entity instanceof repligard)
            && empty($entity->guid)) {
            $entity->set_guid(connection::generate_guid());
            $em->getUnitOfWork()->recomputeSingleEntityChangeSet($cm, $entity);
        }
        $this->repligard->track_create($entity, $em);

        if ($entity instanceof metadata) {
            $this->metadata->apply_create($entity, $em);
        }
    }

    private function on_update(dbobject $entity, EntityManagerInterface $em)
    {
        if ($entity instanceof metadata) {
            $changeset = $em->getUnitOfWork()->getEntityChangeSet($entity);
            // before the revision is incremented
            $this->repligard->track_update($entity, $changeset);
            $this->user->track_update($entity, $changeset);
            $this->metadata->apply_update($entity, $em);
        }
    }

    private function on_remove(dbobject $entity, EntityManagerInterface $em)
    {
        if ($entity instanceof repligard) {
            return;
        }
        // Load an uninitialized proxy while its row is still there
        $uow = $em->getUnitOfWork();
        if ($uow->isUninitializedObject($entity)) {
            $filters = $em->getFilters();
            if ($was_enabled = $filters->isEnabled('softdelete')) {
                $filters->disable('softdelete');
            }
            try {
                $uow->initializeObject($entity);
            } finally {
                if ($was_enabled) {
                    $filters->enable('softdelete');
                }
            }
        }
        $this->repligard->track_remove($entity);
        $this->blob->track_remove($entity);
        $this->user->track_remove($entity);
    }

    public function postFlush(PostFlushEventArgs $args)
    {
        $this->blob->purge_pending();
        $this->user->sync_em($args->getObjectManager());
    }

    public function postUpdate(LifecycleEventArgs $args)
    {
        $this->repligard->write_pending($args->getObject(), $args->getObjectManager());
        $this->user->write_pending($args->getObject(), $args->getObjectManager());
    }

    public function postRemove(LifecycleEventArgs $args)
    {
        $this->repligard->write_pending($args->getObject(), $args->getObjectManager());
        $this->user->write_pending($args->getObject(), $args->getObjectManager());
    }

    public function getSubscribedEvents()
    {
        return [
            Events::onFlush,
            Events::postFlush,
            Events::postUpdate,
            Events::postRemove
        ];
    }
}
