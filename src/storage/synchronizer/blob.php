<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\synchronizer;

use midgard\portable\api;
use midgard\portable\api\error\exception;
use midgard_connection;

/**
 * Deletes the blob files of attachments removed through the UnitOfWork,
 * once the flush is committed
 *
 * The subscriber decides when the methods run
 *
 * @internal
 */
class blob
{
    /**
     * Locations of attachments removed in the current flush
     *
     * @var string[]
     */
    private array $pending = [];

    /**
     * At the start of onFlush: drops what a failed flush left behind.
     * Its rows were rolled back, so its files must stay
     */
    public function reset() : void
    {
        $this->pending = [];
    }

    /**
     * For scheduled deletions in onFlush, while the row is still there.
     * An uninitialized proxy must be loaded first, with the softdelete filter off
     * (see subscriber::on_remove()): loading it on access would fail for deleted objects
     */
    public function track_remove(api\dbobject $entity) : void
    {
        if ($entity instanceof api\attachment && $entity->location !== '') {
            $this->pending[] = $entity->location;
        }
    }

    /**
     * For postFlush, which runs after the commit (unlike postRemove), so that a rollback
     * doesn't lose the files. A failure is logged by purge(). It also sets the connection error,
     * but objectmanager::purge() resets that afterwards, so Midgard API callers don't see it
     *
     * @todo If the caller wraps the flush in an outer transaction, the flush only commits a
     * nested level, so this runs while the outer transaction can still roll back the delete.
     * DBAL has no after-commit hook; getTransactionNestingLevel() > 0 would at least detect it
     */
    public function purge_pending() : void
    {
        $locations = $this->pending;
        $this->pending = [];
        foreach ($locations as $location) {
            self::purge($location);
        }
    }

    /**
     * Remove the blob file at the given location
     *
     * @param bool $allow_empty Treat a missing location or file as success instead of an error
     */
    public static function purge(string $location, bool $allow_empty = true) : bool
    {
        if ($location === '') {
            if ($allow_empty) {
                return true;
            }
            new exception('Blob location is not set', exception::INTERNAL);
            return false;
        }
        $path = midgard_connection::get_instance()->config->blobdir . DIRECTORY_SEPARATOR . $location;
        if (!is_file($path)) {
            if ($allow_empty) {
                return true;
            }
            new exception('Blob file ' . $path . ' does not exist', exception::INTERNAL);
            return false;
        }
        error_clear_last();
        if (!@unlink($path)) {
            $reason = error_get_last()['message'] ?? 'unlink(' . $path . ') failed';
            exception::internal(new \RuntimeException('Could not delete blob file: ' . $reason));
            return false;
        }
        exception::ok();
        return true;
    }
}
