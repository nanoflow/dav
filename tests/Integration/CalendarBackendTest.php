<?php
/**
 * CalDAV backend tests outside the recurrence-specific cases.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Integration;

use AdmidioPlugin\Dav\CalendarBackend;
use AdmidioPlugin\Dav\Tests\Support\DavTestCase;
use Sabre\CalDAV\Plugin;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\DAV\Exception\NotImplemented;

require_once dirname(__DIR__) . '/Support/DavTestCase.php';

/**
 * Calendar backend with a fixed set of plugin settings.
 */
final class ConfiguredCalendarBackend extends CalendarBackend
{
    /**
     * @param array<string,mixed> $settings Values normally returned by the plugin registry
     */
    public function __construct(private readonly array $settings)
    {
    }

    /**
     * Return the configured plugin settings without reading the registry.
     * @return array<string,mixed>
     */
    protected function getSettingValues(): array
    {
        return $this->settings;
    }
}

class CalendarBackendTest extends DavTestCase
{
    /**
     * Test the calendar list of a user with one visible and one restricted event category.
     *
     * @testdox Calendars expose the visible event categories as read-only VEVENT collections
     */
    public function testCalendarsForUserExposeVisibleCategories(): void
    {
        $org = $this->createOrganization('davcal1');
        $admin = $this->createUser($org, 'davcaladmin');
        $viewer = $this->createUser($org, 'davcalviewer');
        $other = $this->createUser($org, 'davcalother');

        $adminRole = $this->createRole($org, 'Event Administrators', array('rol_events' => 1));
        $viewerRole = $this->createRole($org, 'Calendar viewers');
        $otherRole = $this->createRole($org, 'Other viewers');
        $this->getFixture()->assignUserToRole((int)$admin['usr_id'], (int)$adminRole['rol_id']);
        $this->getFixture()->assignUserToRole((int)$viewer['usr_id'], (int)$viewerRole['rol_id']);
        $this->getFixture()->assignUserToRole((int)$other['usr_id'], (int)$otherRole['rol_id']);

        $visibleCategory = $this->createEventCategory($org, 'Team &amp; Friends', array((int)$viewerRole['rol_id']));
        $hiddenCategory = $this->createEventCategory($org, 'Other calendar', array((int)$otherRole['rol_id']));
        $this->createEvent($org, $admin, $visibleCategory, 'Team meeting');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($visibleCategory, $hiddenCategory, $viewer) {
            $calendars = (new CalendarBackend())->getCalendarsForUser($this->principalUri((string)$viewer['usr_login_name']));

            $this->assertCount(1, $calendars);
            $calendar = $calendars[0];
            $this->assertSame($visibleCategory['cat_uuid'], $calendar['id']);
            $this->assertSame($visibleCategory['cat_uuid'], $calendar['uri']);
            $this->assertSame('principals/' . $viewer['usr_login_name'], $calendar['principaluri']);
            $this->assertSame('Team & Friends', $calendar['{DAV:}displayname']);
            $this->assertSame(1, $calendar['{http://sabredav.org/ns}read-only']);
            $this->assertSame($visibleCategory['cat_uuid'], $calendar['{http://apple.com/ns/ical/}calendar-order']);
            $this->assertInstanceOf(SupportedCalendarComponentSet::class, $calendar['{' . Plugin::NS_CALDAV . '}supported-calendar-component-set']);
            $this->assertSame(array('VEVENT'), $calendar['{' . Plugin::NS_CALDAV . '}supported-calendar-component-set']->getValue());
            $this->assertNotContains($hiddenCategory['cat_uuid'], array_column($calendars, 'id'));
        });
    }

    /**
     * Test unknown and inactive principals do not receive calendars.
     *
     * @testdox Unknown and inactive principals receive no calendars
     */
    public function testUnknownAndInactivePrincipalsReceiveNoCalendars(): void
    {
        $org = $this->createOrganization('davcal2');
        $inactive = $this->createUser($org, 'davcalinactive', null, false);
        $backend = new CalendarBackend();

        $this->assertSame(array(), $backend->getCalendarsForUser('principals/does-not-exist'));
        $this->assertSame(array(), $backend->getCalendarsForUser($this->principalUri((string)$inactive['usr_login_name'])));
    }

    /**
     * Test listing, reading and not-found behaviour of standalone event resources.
     *
     * @testdox A standalone event is one readable calendar object and unknown URIs are not found
     */
    public function testCalendarObjectsAndStandaloneEvent(): void
    {
        $org = $this->createOrganization('davcal3');
        $admin = $this->createUser($org, 'davcal3admin');
        $viewer = $this->createUser($org, 'davcal3viewer');
        $adminRole = $this->createRole($org, 'Event Administrators', array('rol_events' => 1));
        $viewerRole = $this->createRole($org, 'Calendar viewers');
        $this->getFixture()->assignUserToRole((int)$admin['usr_id'], (int)$adminRole['rol_id']);
        $this->getFixture()->assignUserToRole((int)$viewer['usr_id'], (int)$viewerRole['rol_id']);
        $category = $this->createEventCategory($org, 'Calendar', array((int)$viewerRole['rol_id']));
        $otherCategory = $this->createEventCategory($org, 'Other', array((int)$viewerRole['rol_id']));
        $event = $this->createEvent($org, $admin, $category, 'Team meeting', '2030-02-03 09:00:00', '2030-02-03 10:30:00');
        $otherEvent = $this->createEvent($org, $admin, $otherCategory, 'Other meeting');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($category, $event, $otherEvent) {
            $backend = new CalendarBackend();
            $objects = $backend->getCalendarObjects($category['cat_uuid']);

            $this->assertCount(1, $objects);
            $this->assertSame((int)$event->getValue('dat_id'), (int)$objects[0]['id']);
            $this->assertSame($event->getValue('dat_uuid') . '.ics', $objects[0]['uri']);
            $this->assertSame('vevent', $objects[0]['component']);
            $this->assertGreaterThan(0, $objects[0]['lastmodified']);

            $object = $backend->getCalendarObject($category['cat_uuid'], $objects[0]['uri']);
            $this->assertIsArray($object);
            $this->assertSame((int)$event->getValue('dat_id'), (int)$object['id']);
            $this->assertStringContainsString('BEGIN:VEVENT', $object['calendardata']);
            $this->assertStringContainsString('UID:' . $event->getValue('dat_uuid'), $object['calendardata']);
            $this->assertStringContainsString('SUMMARY:Team meeting', $object['calendardata']);
            $this->assertStringNotContainsString('RRULE:', $object['calendardata']);

            $this->assertNull($backend->getCalendarObject($category['cat_uuid'], 'missing.ics'));
            $this->assertNull($backend->getCalendarObject($category['cat_uuid'], $otherEvent->getValue('dat_uuid') . '.ics'));
            $this->assertSame(array(), $backend->getCalendarObjects('missing-calendar-uuid'));
        });
    }

    /**
     * Test that an empty calendar returns no objects and an unknown object is not found.
     *
     * @testdox An empty calendar has no objects and unknown object URIs are not found
     */
    public function testEmptyCalendarReturnsNoObjects(): void
    {
        $org = $this->createOrganization('davcale');
        $viewer = $this->createUser($org, 'davcaleviewer');
        $category = $this->createEventCategory($org, 'Empty calendar');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($category) {
            $backend = new CalendarBackend();
            $this->assertSame(array(), $backend->getCalendarObjects($category['cat_uuid']));
            $this->assertNull($backend->getCalendarObject($category['cat_uuid'], 'missing.ics'));
        });
    }

    /**
     * Test that a category the user may not see exposes neither its calendar nor its objects.
     *
     * @testdox An invisible event category leaks no calendars or objects
     */
    public function testInvisibleCategoryLeaksNothing(): void
    {
        $org = $this->createOrganization('davcal4');
        $admin = $this->createUser($org, 'davcal4admin');
        $viewer = $this->createUser($org, 'davcal4viewer');
        $adminRole = $this->createRole($org, 'Event Administrators', array('rol_events' => 1));
        $otherRole = $this->createRole($org, 'Restricted viewers');
        $this->getFixture()->assignUserToRole((int)$admin['usr_id'], (int)$adminRole['rol_id']);
        $category = $this->createEventCategory($org, 'Restricted calendar', array((int)$otherRole['rol_id']));
        $event = $this->createEvent($org, $admin, $category, 'Restricted meeting');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($category, $event) {
            $backend = new CalendarBackend();
            $this->assertSame(array(), $backend->getCalendarsForUser($this->principalUri('davcal4viewer')));
            $this->assertSame(array(), $backend->getCalendarObjects($category['cat_uuid']));
            $this->assertNull($backend->getCalendarObject($category['cat_uuid'], $event->getValue('dat_uuid') . '.ics'));
        });
    }

    /**
     * Test that the category selection restricts the offered calendars and their objects.
     *
     * @testdox The calendar category selection restricts offered calendars and hides unselected ones
     */
    public function testCalendarCategorySelection(): void
    {
        $org = $this->createOrganization('davcal5');
        $admin = $this->createUser($org, 'davcal5admin');
        $viewer = $this->createUser($org, 'davcal5viewer');
        $adminRole = $this->createRole($org, 'Event Administrators', array('rol_events' => 1));
        $viewerRole = $this->createRole($org, 'Calendar viewers');
        $this->getFixture()->assignUserToRole((int)$admin['usr_id'], (int)$adminRole['rol_id']);
        $this->getFixture()->assignUserToRole((int)$viewer['usr_id'], (int)$viewerRole['rol_id']);
        $selectedCategory = $this->createEventCategory($org, 'Selected calendar', array((int)$viewerRole['rol_id']));
        $hiddenCategory = $this->createEventCategory($org, 'Unselected calendar', array((int)$viewerRole['rol_id']));
        $selectedEvent = $this->createEvent($org, $admin, $selectedCategory, 'Selected meeting');
        $hiddenEvent = $this->createEvent($org, $admin, $hiddenCategory, 'Unselected meeting');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($selectedCategory, $hiddenCategory, $selectedEvent, $hiddenEvent, $viewer) {
            $backend = new ConfiguredCalendarBackend(array(
                'dav_calendar_categories' => array((int)$selectedCategory['cat_id'])
            ));
            $calendars = $backend->getCalendarsForUser($this->principalUri((string)$viewer['usr_login_name']));

            $this->assertCount(1, $calendars);
            $this->assertSame($selectedCategory['cat_uuid'], $calendars[0]['id']);
            $this->assertSame(array(), $backend->getCalendarObjects($hiddenCategory['cat_uuid']));
            $this->assertNull($backend->getCalendarObject($hiddenCategory['cat_uuid'], $hiddenEvent->getValue('dat_uuid') . '.ics'));
            $this->assertNull($backend->getSyncTokenForCalendar($hiddenCategory['cat_uuid']));
            $this->assertCount(1, $backend->getCalendarObjects($selectedCategory['cat_uuid']));
            $this->assertIsArray($backend->getCalendarObject($selectedCategory['cat_uuid'], $selectedEvent->getValue('dat_uuid') . '.ics'));

            $defaults = (new CalendarBackend())->getCalendarsForUser($this->principalUri((string)$viewer['usr_login_name']));
            $this->assertCount(2, $defaults);
        });
    }

    /**
     * Test the read-only contract of the CalDAV backend.
     *
     * @testdox The CalDAV backend refuses every write operation
     */
    public function testWriteOperationsAreNotImplemented(): void
    {
        $backend = new CalendarBackend();
        $propPatch = new \Sabre\DAV\PropPatch(array());

        $operations = array(
            'calendar creation' => function () use ($backend) {
                $backend->createCalendar('principals/user', 'calendar', array());
            },
            'calendar deletion' => function () use ($backend) {
                $backend->deleteCalendar('calendar');
            },
            'calendar object creation' => function () use ($backend) {
                $backend->createCalendarObject('calendar', 'event.ics', 'BEGIN:VCALENDAR');
            },
            'calendar object update' => function () use ($backend) {
                $backend->updateCalendarObject('calendar', 'event.ics', 'BEGIN:VCALENDAR');
            },
            'calendar object deletion' => function () use ($backend) {
                $backend->deleteCalendarObject('calendar', 'event.ics');
            },
            'calendar update' => function () use ($backend, $propPatch) {
                $backend->updateCalendar('calendar', $propPatch);
            },
        );

        foreach ($operations as $label => $operation) {
            try {
                $operation();
                $this->fail($label . ' must be refused.');
            } catch (NotImplemented $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }
}
