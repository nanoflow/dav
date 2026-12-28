<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CalDAV\Plugin as CalDAVPlugin;
use Sabre\CalDAV\Schedule\IInbox;
use Sabre\DAV\Collection;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAVACL\ACLTrait;

/**
 * Read-only scheduling inbox of a principal.
 *
 * Admidio does not deliver iTIP invitations into the DAV store: events are projected from the
 * event categories. The collection still has to exist because CalDAV clients expect the
 * schedule-inbox-URL advertised on the principal to resolve to a collection. It stays empty.
 */
final class ScheduleInboxNode extends Collection implements IInbox
{
    use ACLTrait;

    /**
     * @param string $principalUri Principal URI that owns this inbox
     */
    public function __construct(private readonly string $principalUri)
    {
    }

    /**
     * Return the name of the scheduling inbox collection.
     *
     * @return string Collection name
     */
    public function getName()
    {
        return 'inbox';
    }

    /**
     * Return no children; Admidio does not store scheduling objects in the inbox.
     *
     * @return array<int,mixed> Empty list
     */
    public function getChildren()
    {
        return array();
    }

    /**
     * A scheduling inbox has no addressable entries.
     *
     * @param string $name Requested child name
     * @return mixed Never returns
     * @throws NotFound Always
     */
    public function getChild($name)
    {
        throw new NotFound('Scheduling objects are not stored in this inbox');
    }

    /**
     * No child of the scheduling inbox exists.
     *
     * @param string $name Requested child name
     * @return bool Always false
     */
    public function childExists($name)
    {
        return false;
    }

    /**
     * Return the result of a calendar-query on the empty scheduling inbox.
     *
     * @param array<string,mixed> $filters Calendar query filters
     * @return array<int,string> Always an empty list
     */
    public function calendarQuery(array $filters)
    {
        return array();
    }

    /**
     * Return the principal that owns this inbox.
     *
     * @return string Principal URI
     */
    public function getOwner()
    {
        return $this->principalUri;
    }

    /**
     * Return the read-only access control list of the inbox.
     *
     * @return array<int,array<string,string|bool>> ACE list
     */
    public function getACL()
    {
        $caldav = '{' . CalDAVPlugin::NS_CALDAV . '}';

        return array(
            array(
                'privilege' => '{DAV:}read',
                'principal' => $this->getOwner(),
                'protected' => true,
            ),
            array(
                'privilege' => $caldav . 'schedule-deliver',
                'principal' => $this->getOwner(),
                'protected' => true,
            ),
            array(
                'privilege' => $caldav . 'schedule-deliver',
                'principal' => $this->getOwner() . '/calendar-proxy-write',
                'protected' => true,
            ),
        );
    }
}
