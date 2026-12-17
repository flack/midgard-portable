<?php
/**
 * @author CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @copyright CONTENT CONTROL http://www.contentcontrol-berlin.de/
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\type;

use midgard_datetime;
use DateTime as date_base;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\DateType;
use Doctrine\DBAL\Types\Types;

/**
 * Hydrates date columns as midgard_datetime, like datetime does for datetime columns
 *
 * @internal
 */
class date extends DateType
{
    /**
     * @param ?string $value
     * @return midgard_datetime
     * @throws ConversionException
     */
    public function convertToPHPValue($value, AbstractPlatform $platform)
    {
        if ($value === null) {
            return new midgard_datetime(datetime::DEFAULT_DATE);
        }
        // '!' resets to midnight
        $val = date_base::createFromFormat('!' . $platform->getDateFormatString(), $value);
        if (!$val) {
            throw ConversionException::conversionFailed($value, Types::DATE_MUTABLE);
        }
        return new midgard_datetime($val->format('Y-m-d H:i:s'));
    }
}
