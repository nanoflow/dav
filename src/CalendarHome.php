<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CalDAV\CalendarHome as BaseCalendarHome;
use Sabre\CalDAV\Schedule\Outbox;
use Sabre\DAV\Exception\NotFound;

/**
 * Calendar home that builds this plugin's calendar nodes.
 *
 * The sabre base class constructs its own Calendar objects, which cannot calculate the sync token
 * lazily. When calendar participation responses are enabled the home also exposes the scheduling
 * outbox and an empty read-only scheduling inbox that the RFC 6638 principal properties point to.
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
        if ($this->isSchedulingEnabled()) {
            if ($name === 'inbox') {
                return new ScheduleInboxNode($this->principalInfo['uri']);
            }
            if ($name === 'outbox') {
                return new Outbox($this->principalInfo['uri']);
            }
        }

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

        if ($this->isSchedulingEnabled()) {
            $calendars[] = new ScheduleInboxNode($this->principalInfo['uri']);
            $calendars[] = new Outbox($this->principalInfo['uri']);
        }

        return $calendars;
    }

    /**
     * Whether the scheduling children should be part of this calendar home.
     *
     * @return bool True if the calendar backend enables participation responses
     */
    private function isSchedulingEnabled(): bool
    {
        return $this->caldavBackend instanceof CalendarBackend
            && $this->caldavBackend->isSchedulingEnabled();
    }
}
