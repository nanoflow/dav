<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CalDAV\Calendar;

/**
 * CalDAV calendar node with a lazily calculated RFC 6578 sync token.
 *
 * The sabre calendar node reads its sync token from the calendar info array returned by
 * getCalendarsForUser(). That method runs for every calendar request, including the lookup of a
 * single event path, so calculating the token there would render the resources of every calendar
 * on every request. This node asks the backend for the token only when sabre requests it.
 */
class CalendarNode extends Calendar
{
    /**
     * Return the current sync token of this calendar for the requesting user.
     *
     * @return string|null The current sync token, or null if no sync information is available
     */
    public function getSyncToken()
    {
        if ($this->caldavBackend instanceof CalendarBackend) {
            return $this->caldavBackend->getSyncTokenForCalendar((string)$this->calendarInfo['id']);
        }

        return null;
    }

    /**
     * Add the legacy sabre sync-token property to the properties of this node.
     *
     * The calendar info array cannot carry the token without calculating it on every request, so
     * the property is added here when a client explicitly asks for it.
     *
     * @param array<int,string> $requestedProperties Requested property names in clark notation
     * @return array<string,mixed> Property values keyed by clark notation name
     */
    public function getProperties($requestedProperties)
    {
        $response = parent::getProperties($requestedProperties);
        if (in_array('{http://sabredav.org/ns}sync-token', $requestedProperties, true)) {
            $token = $this->getSyncToken();
            if ($token !== null) {
                $response['{http://sabredav.org/ns}sync-token'] = $token;
            }
        }

        return $response;
    }
}
