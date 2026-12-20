<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\interfaces;

/**
 * @internal
 */
interface metadata
{
    const DELETED_FIELD = 'metadata_deleted';

    /**
     * Read-only fields ignored by update(). They are set internally
     * when a corresponding function is called (delete/create/approve etc.)
     */
    const READONLY_FIELDS = [
        self::DELETED_FIELD,
        'metadata_creator', 'metadata_created',
        'metadata_locker', 'metadata_locked', 'metadata_islocked',
        'metadata_approver', 'metadata_approved', 'metadata_isapproved',
        'metadata_imported', 'metadata_exported',
    ];
}
