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
use Doctrine\DBAL\Types\DateTimeType;
use Doctrine\DBAL\Types\Types;

/**
 * @internal
 */
class datetime extends DateTimeType
{
    public const DEFAULT_DATE = '0001-01-01 00:00:00';

    /**
     * @param ?string $value
     * @return midgard_datetime
     * @throws ConversionException
     */
    public function convertToPHPValue($value, AbstractPlatform $platform)
    {
        if ($value === null) {
            return new midgard_datetime(self::DEFAULT_DATE);
        }
        $val = date_base::createFromFormat($platform->getDateTimeFormatString(), $value);
        if (!$val) {
            throw ConversionException::conversionFailed($value, Types::DATETIME_MUTABLE);
        }
        return new midgard_datetime($val->format('Y-m-d H:i:s'));
    }
}
