<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CalDAV\Calendar;
use Sabre\CalDAV\CalendarObject;
use Sabre\DAV\Exception\NotFound;

/**
 * CalDAV calendar node with a lazily calculated RFC 6578 sync token.
 *
 * The sabre calendar node reads its sync token from the calendar info array returned by
 * getCalendarsForUser(). That method runs for every calendar request, including the lookup of a
 * single event path, so calculating the token there would render the resources of every calendar
 * on every request. This node asks the backend for the token only when sabre requests it.
 *
 * Calendar objects carry the narrow write-content privilege only when the event has participation
 * data, so participation responses stay limited to events that offer them.
 */
class CalendarNode extends Calendar
{
    /**
     * Return the ACL of this calendar with the narrow write permission for participation responses.
     *
     * The collection advertises write-content while scheduling responses are enabled because
     * clients derive the availability of the scheduling reply UI from the calendar privileges.
     * Calendar objects restrict the privilege again to events that really carry participation
     * data, see getChildACLForObject().
     *
     * @return array<int,array<string,string|bool>> ACE list
     */
    public function getACL()
    {
        return $this->addSchedulingWritePrivilege(parent::getACL());
    }

    /**
     * Add write-content for the calendar owner when scheduling responses are enabled.
     *
     * @param array<int,array<string,string|bool>> $acl ACL of the calendar node
     * @return array<int,array<string,string|bool>> Extended ACL
     */
    private function addSchedulingWritePrivilege(array $acl): array
    {
        if ($this->caldavBackend instanceof CalendarBackend && $this->caldavBackend->isSchedulingEnabled()) {
            $acl[] = array(
                'privilege' => '{DAV:}write-content',
                'principal' => $this->getOwner(),
                'protected' => true,
            );
        }

        return $acl;
    }

    /**
     * Return a calendar object with the ACL of its own participation data.
     *
     * @param string $name Filename of the calendar object
     * @return CalendarObject Calendar object node
     * @throws NotFound If the calendar object does not exist
     */
    public function getChild($name)
    {
        $object = $this->caldavBackend->getCalendarObject($this->calendarInfo['id'], $name);
        if (!$object) {
            throw new NotFound('Calendar object not found');
        }

        return $this->createChildNode($object);
    }

    /**
     * Return all calendar objects with the ACL of their own participation data.
     *
     * @return array<int,CalendarObject> Calendar object nodes
     */
    public function getChildren()
    {
        $children = array();
        foreach ($this->caldavBackend->getCalendarObjects($this->calendarInfo['id']) as $object) {
            $children[] = $this->createChildNode($object);
        }

        return $children;
    }

    /**
     * Return the requested calendar objects with the ACL of their own participation data.
     *
     * @param array<int,string> $paths Filenames of the calendar objects
     * @return array<int,CalendarObject> Calendar object nodes
     */
    public function getMultipleChildren(array $paths)
    {
        $children = array();
        foreach ($this->caldavBackend->getMultipleCalendarObjects($this->calendarInfo['id'], $paths) as $object) {
            if ($object) {
                $children[] = $this->createChildNode($object);
            }
        }

        return $children;
    }

    /**
     * Create a calendar object node with the ACL for its participation data.
     *
     * @param array<string,mixed> $objectData Calendar object data of the backend
     * @return CalendarObject Calendar object node
     */
    private function createChildNode(array $objectData): CalendarObject
    {
        $objectData['acl'] = $this->getChildACLForObject((string)$objectData['uri']);

        return new CalendarObject($this->caldavBackend, $this->calendarInfo, $objectData);
    }

    /**
     * Return the ACL of one calendar object.
     *
     * The read-only base ACL comes from the calendar. The narrow write-content privilege for
     * participation responses is added only when the event exports scheduling data.
     *
     * @param string $objectUri Filename of the calendar object
     * @return array<int,array<string,string|bool>> ACE list
     */
    private function getChildACLForObject(string $objectUri): array
    {
        $acl = parent::getChildACL();
        if ($this->caldavBackend instanceof CalendarBackend
            && $this->caldavBackend->isSchedulingEnabled()
            && $this->caldavBackend->isCalendarObjectParticipationWritable((string)$this->calendarInfo['id'], $objectUri)) {
            $acl[] = array(
                'privilege' => '{DAV:}write-content',
                'principal' => $this->getOwner(),
                'protected' => true,
            );
        }

        return $acl;
    }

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
