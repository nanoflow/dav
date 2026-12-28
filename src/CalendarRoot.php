<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CalDAV\CalendarRoot as BaseCalendarRoot;

/**
 * CalDAV root collection that creates the plugin's calendar home.
 */
class CalendarRoot extends BaseCalendarRoot
{
    /**
     * Return the calendar home node of a principal.
     *
     * @param array<string,mixed> $principal Principal data from the principal backend
     * @return CalendarHome Calendar home node
     */
    public function getChildForPrincipal(array $principal)
    {
        return new CalendarHome($this->caldavBackend, $principal);
    }
}
