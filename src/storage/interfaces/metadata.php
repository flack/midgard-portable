<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\interfaces;

interface metadata
{
    const DELETED_FIELD = 'metadata_deleted';

    /**
     * These can only be changed by (un)delete(), (un)approve() and (un)lock()
     */
    const READONLY_FIELDS = [self::DELETED_FIELD, 'metadata_isapproved', 'metadata_islocked'];
}
