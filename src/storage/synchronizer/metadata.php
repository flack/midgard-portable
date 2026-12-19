<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\synchronizer;

use midgard\portable\api\dbobject;
use midgard\portable\api\attachment;
use midgard\portable\api\blob;
use midgard\portable\storage\connection;
use midgard\portable\storage\interfaces\metadata as metadata_interface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Doctrine\DBAL\Types\Types;

/**
 * Fills the metadata fields (created, revised, revision, size, …) of objects being flushed
 *
 * The subscriber decides when the methods run
 *
 * @internal
 */
class metadata
{
    /**
     * For scheduled insertions in onFlush
     */
    public function apply_create(metadata_interface&dbobject $entity, EntityManagerInterface $em) : void
    {
        $cm = $em->getClassMetadata(get_class($entity));
        // bypass __set(), since created and creator are read-only in the API
        $cm->setFieldValue($entity, 'metadata_created', new \midgard_datetime());
        // we copy here instead of creating a new, because otherwise we might have
        // a one second difference if the code runs at the right millisecond
        $entity->metadata_revised = $entity->metadata_created;
        if ($user = connection::get_user()) {
            $cm->setFieldValue($entity, 'metadata_creator', $user->person);
            $entity->metadata_revisor = $user->person;
        }
        $entity->metadata_size = $this->calculate_size($cm, $entity);
        $em->getUnitOfWork()->recomputeSingleEntityChangeSet($cm, $entity);
    }

    /**
     * For scheduled updates in onFlush
     */
    public function apply_update(metadata_interface&dbobject $entity, EntityManagerInterface $em) : void
    {
        $cm = $em->getClassMetadata(get_class($entity));
        $entity->metadata_revised = new \midgard_datetime();
        $entity->metadata_revision++;
        if ($user = connection::get_user()) {
            $entity->metadata_revisor = $user->person;
        }
        $entity->metadata_size = $this->calculate_size($cm, $entity);
        $em->getUnitOfWork()->recomputeSingleEntityChangeSet($cm, $entity);
    }

    private function calculate_size(ClassMetadata $cm, metadata_interface $entity) : int
    {
        $size = 0;
        foreach ($cm->getAssociationNames() as $name) {
            if ($cm->midgard['links_as_entities']) {
                $size += strlen($entity->$name?->id ?? '');
            } else {
                $size += strlen($entity->$name);
            }
        }
        foreach ($cm->getFieldNames() as $name) {
            match ($cm->fieldMappings[$name]['type']) {
                Types::DATETIME_MUTABLE => $size += 19, // Y-m-d H:i:s
                Types::DATE_MUTABLE => $size += 10, // Y-m-d
                default => $size += strlen($entity->$name),
            };
        }
        if ($entity instanceof attachment && $entity->location !== '') {
            $path = (new blob($entity))->get_path();
            // Theoretically the blob can be written more than once in the same request,
            // so we can't trust the stat cache, see https://bugs.php.net/bug.php?id=72666
            if (PHP_VERSION_ID < 80319 || (PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 80405)) {
                clearstatcache();
            }
            if (is_file($path)) {
                $size += filesize($path);
            }
        }
        return $size;
    }
}
