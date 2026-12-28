<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CalDAV\CalendarHome as BaseCalendarHome;
use Sabre\DAV\Exception\NotFound;

/**
 * Calendar home that builds this plugin's calendar nodes.
 *
 * The sabre base class constructs its own Calendar objects, which cannot calculate the sync token
 * lazily. The plugin only uses the calendar tree of the base class, so the special scheduling,
 * notification and subscription children do not apply here.
 */
class CalendarHome extends BaseCalendarHome
{
    /**
     * Return a calendar node by its URI.
     *
     * @param string $name Calendar URI (the category UUID)
     * @return CalendarNode Calendar node
     * @throws NotFound If the requesting user has no visible calendar with this URI
     */
    public function getChild($name)
    {
        foreach ($this->caldavBackend->getCalendarsForUser($this->principalInfo['uri']) as $calendar) {
            if ($calendar['uri'] === $name) {
                return new CalendarNode($this->caldavBackend, $calendar);
            }
        }

        throw new NotFound('Node with name \'' . $name . '\' could not be found');
    }

    /**
     * Return all visible calendars of the principal as plugin calendar nodes.
     *
     * @return CalendarNode[] Calendar nodes
     */
    public function getChildren()
    {
        $calendars = array();
        foreach ($this->caldavBackend->getCalendarsForUser($this->principalInfo['uri']) as $calendar) {
            $calendars[] = new CalendarNode($this->caldavBackend, $calendar);
        }

        return $calendars;
    }
}
