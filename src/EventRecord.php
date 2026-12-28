<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Admidio\Events\Entity\Event;

/**
 * Event entity that exposes the database row it was loaded from.
 *
 * The core iCal export service works on event database records. The CalDAV backend needs the same
 * row for the master of a recurring series even when the event repository hides it, for example
 * after the first occurrence was cancelled. Reading it through the core entity keeps the
 * organization check of {@see Event} intact.
 */
final class EventRecord extends Event
{
    /**
     * The raw columns of the loaded event, including the joined category columns.
     * @return array<string,mixed>
     */
    public function getDatabaseRow(): array
    {
        return $this->dbColumns;
    }
}
