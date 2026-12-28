<?php
/**
 * CalDAV recurrence resource tests.
 *
 * Admidio materializes a recurring event as a master row plus generated, modified and cancelled
 * rows. CalDAV clients expect one calendar resource per iCalendar UID, so the backend has to fold
 * those rows into the resource of the master and leave the iCal export service to emit RRULE,
 * RECURRENCE-ID and EXDATE on that one resource.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Integration;

use Admidio\Events\Entity\Event;
use Admidio\Events\Service\EventSaveService;
use Admidio\Events\Service\EventService;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\Users\Entity\User;
use AdmidioPlugin\Dav\CalendarBackend;

// The DAV backend uses the sabre/dav library of the plugin.
$pluginAutoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
if (!is_file($pluginAutoload)) {
    throw new \RuntimeException('The sabre/dav library of the DAV plugin is missing - run "composer install" in plugins/dav.');
}
require_once $pluginAutoload;
require_once dirname(__DIR__, 2) . '/src/BackendFunctions.php';
require_once dirname(__DIR__, 2) . '/src/EventRecord.php';
require_once dirname(__DIR__, 2) . '/src/CalendarBackend.php';

class CalendarBackendRecurrenceTest extends DatabaseTestCase
{
    use PermissionContext;

    /**
     * Create the fixture builder for this test.
     * @return AdmidioTestFixture
     */
    protected function getFixture(): AdmidioTestFixture
    {
        return new AdmidioTestFixture($this->getDatabase());
    }

    /**
     * Create an organization, a calendar, and an event administrator whose role may manage events.
     *
     * @param string $shortName Short name of the organization
     * @param string $login Login name of the event administrator
     * @param string $categoryName Name of the event category exposed as a calendar
     * @return array{org: array<string,mixed>, category: array<string,mixed>, user: User}
     */
    private function createCalendarContext(string $shortName, string $login, string $categoryName = 'Calendar'): array
    {
        $fixture = $this->getFixture();
        $org = $fixture->createAndSaveOrganization('DAV ' . $shortName, $shortName);
        $fixture->seedDefaultPreferences($org['org_id']);
        $category = $fixture->createAndSaveCategory($categoryName, 'EVT', $org['org_id']);

        $role = $fixture->createAndSaveRoleWithRights('Event Admins', $org['org_id'], ['rol_events' => 1]);
        $userData = $fixture->createAndSaveUser($login, $login . '@example.local');
        $fixture->assignUserToRole($userData['usr_id'], $role['rol_id']);

        return array(
            'org' => $org,
            'category' => $category,
            'user' => $this->loadUserInOrganization($userData['usr_id'], $org['org_id']),
        );
    }

    /**
     * Build the event form values EventSaveService expects, with optional overrides.
     *
     * @param array<string,mixed> $category Category fixture record with the cat_uuid
     * @param array<string,mixed> $overrides Values that replace or extend the defaults
     * @return array<string,mixed>
     */
    private function eventValues(array $category, array $overrides = array()): array
    {
        return array_merge(array(
            'dat_headline' => 'Recurring meeting',
            'dat_location' => '',
            'dat_all_day' => '0',
            'event_from' => '2030-01-01',
            'event_from_time' => '10:00',
            'event_to' => '2030-01-01',
            'event_to_time' => '11:00',
            'cat_uuid' => $category['cat_uuid'],
            'dat_max_members' => 0,
            'event_participation_possible' => 0,
            'event_deadline' => '',
            'event_deadline_time' => '',
        ), $overrides);
    }

    /**
     * Add the recurrence form values for a finite daily series to the event values.
     *
     * @param array<string,mixed> $values Event form values to extend
     * @param int $count Number of occurrences in the daily series
     * @return array<string,mixed>
     */
    private function dailySeries(array $values, int $count): array
    {
        return array_merge($values, array(
            'event_recurrence_frequency' => 'daily',
            'event_recurrence_interval' => 1,
            'event_recurrence_end_type' => 'count',
            'event_recurrence_count' => $count,
        ));
    }

    /**
     * Read the materialized rows of a series ordered by their start date.
     *
     * @param int $recurrenceId Technical id of the recurrence rule
     * @return array<int,array<string,mixed>>
     */
    private function readSeriesRows(int $recurrenceId): array
    {
        return $this->getDatabase()->queryPrepared(
            'SELECT dat_id, dat_uuid, dat_begin, dat_recurrence_status, dat_recurrence_original_begin
               FROM ' . TBL_EVENTS . '
              WHERE dat_evr_id = ?
           ORDER BY dat_begin',
            array($recurrenceId)
        )->fetchAll();
    }

    /**
     * Test that a series is exposed as one resource carrying RRULE, overrides and cancellations.
     *
     * @testdox A recurring series is one CalDAV resource with its rule, override and EXDATE
     */
    public function testRecurringSeriesIsExposedAsOneResource(): void
    {
        $context = $this->createCalendarContext('davrec1', 'davrec1admin');
        $org = $context['org'];
        $category = $context['category'];
        $user = $context['user'];

        $this->withCurrentUser($user, $org['org_id'], true, function () use ($category) {
            $GLOBALS['gTimezone'] = 'UTC';
            $service = new EventSaveService($this->getDatabase());
            $master = $service->saveData('', $this->dailySeries($this->eventValues($category), 4));
            $rows = $this->readSeriesRows((int)$master->getValue('dat_evr_id'));
            $this->assertCount(4, $rows);

            $modifiedValues = $this->eventValues($category, array(
                'dat_headline' => 'Changed occurrence',
                'event_from' => '2030-01-02',
                'event_from_time' => '14:00',
                'event_to' => '2030-01-02',
                'event_to_time' => '16:00',
            ));
            $service->saveData((string)$rows[1]['dat_uuid'], $modifiedValues, '', false, 'this');
            (new EventService($this->getDatabase()))->deleteData((string)$rows[2]['dat_uuid'], 'this');

            $backend = new CalendarBackend();
            $objects = $backend->getCalendarObjects($category['cat_uuid']);

            $this->assertCount(1, $objects);
            $this->assertSame($rows[0]['dat_uuid'] . '.ics', $objects[0]['uri']);

            $object = $backend->getCalendarObject($category['cat_uuid'], $objects[0]['uri']);
            $this->assertIsArray($object);
            $this->assertSame(2, substr_count($object['calendardata'], 'BEGIN:VEVENT'));
            $this->assertStringContainsString('RRULE:FREQ=DAILY;INTERVAL=1;COUNT=4', $object['calendardata']);
            $this->assertStringContainsString('RECURRENCE-ID:20300102T100000', $object['calendardata']);
            $this->assertStringContainsString('EXDATE:20300103T100000', $object['calendardata']);
            $this->assertStringContainsString('SUMMARY:Changed occurrence', $object['calendardata']);
            $this->assertStringContainsString('UID:' . $rows[0]['dat_uuid'], $object['calendardata']);

            $this->assertNull($backend->getCalendarObject($category['cat_uuid'], $rows[1]['dat_uuid'] . '.ics'));
            $this->assertNull($backend->getCalendarObject($category['cat_uuid'], $rows[2]['dat_uuid'] . '.ics'));
        });
    }

    /**
     * Test that a series whose master occurrence was cancelled stays available.
     *
     * @testdox A cancelled master occurrence is still exported as EXDATE on the series resource
     */
    public function testCancelledMasterOccurrenceKeepsSeriesResource(): void
    {
        $context = $this->createCalendarContext('davrec2', 'davrec2admin');
        $org = $context['org'];
        $category = $context['category'];
        $user = $context['user'];

        $this->withCurrentUser($user, $org['org_id'], true, function () use ($category) {
            $GLOBALS['gTimezone'] = 'UTC';
            $service = new EventSaveService($this->getDatabase());
            $master = $service->saveData('', $this->dailySeries($this->eventValues($category), 3));
            $rows = $this->readSeriesRows((int)$master->getValue('dat_evr_id'));

            (new EventService($this->getDatabase()))->deleteData((string)$rows[0]['dat_uuid'], 'this');
            $this->assertSame('cancelled', (new Event($this->getDatabase(), (int)$rows[0]['dat_id']))->getValue('dat_recurrence_status'));

            $backend = new CalendarBackend();
            $objects = $backend->getCalendarObjects($category['cat_uuid']);

            $this->assertCount(1, $objects);
            $this->assertSame($rows[0]['dat_uuid'] . '.ics', $objects[0]['uri']);

            $object = $backend->getCalendarObject($category['cat_uuid'], $objects[0]['uri']);
            $this->assertIsArray($object);
            $this->assertSame(1, substr_count($object['calendardata'], 'BEGIN:VEVENT'));
            $this->assertStringContainsString('RRULE:FREQ=DAILY;INTERVAL=1;COUNT=3', $object['calendardata']);
            $this->assertStringContainsString('EXDATE:20300101T100000', $object['calendardata']);
        });
    }

    /**
     * Test that editing only the first occurrence does not emit a duplicate exception.
     *
     * @testdox Editing the first occurrence as a single date keeps one master VEVENT without RECURRENCE-ID
     */
    public function testEditedFirstOccurrenceDoesNotDuplicateMaster(): void
    {
        $context = $this->createCalendarContext('davrec3', 'davrec3admin');
        $org = $context['org'];
        $category = $context['category'];
        $user = $context['user'];

        $this->withCurrentUser($user, $org['org_id'], true, function () use ($category) {
            $GLOBALS['gTimezone'] = 'UTC';
            $service = new EventSaveService($this->getDatabase());
            $master = $service->saveData('', $this->dailySeries($this->eventValues($category), 3));
            $rows = $this->readSeriesRows((int)$master->getValue('dat_evr_id'));

            $modifiedValues = $this->eventValues($category, array('dat_headline' => 'Edited first occurrence'));
            $service->saveData((string)$rows[0]['dat_uuid'], $modifiedValues, '', false, 'this');
            $this->assertSame('modified', (new Event($this->getDatabase(), (int)$rows[0]['dat_id']))->getValue('dat_recurrence_status'));

            $backend = new CalendarBackend();
            $object = $backend->getCalendarObject($category['cat_uuid'], $rows[0]['dat_uuid'] . '.ics');

            $this->assertIsArray($object);
            $this->assertSame(1, substr_count($object['calendardata'], 'BEGIN:VEVENT'));
            $this->assertStringNotContainsString('RECURRENCE-ID', $object['calendardata']);
            $this->assertStringContainsString('RRULE:FREQ=DAILY;INTERVAL=1;COUNT=3', $object['calendardata']);
            $this->assertStringContainsString('SUMMARY:Edited first occurrence', $object['calendardata']);
        });
    }

    /**
     * Test that a series occurrence beyond the repository's default ten-year horizon is exported.
     *
     * MySQL timestamps end in January 2038, so this regression can only be materialized before the
     * default horizon reaches that date.
     *
     * @testdox An override beyond the default ten-year listing horizon stays part of the series resource
     */
    public function testOccurrenceBeyondDefaultListingHorizonIsIncluded(): void
    {
        $currentYear = (int)(new \DateTimeImmutable('now'))->format('Y');
        $startYear = $currentYear + 1;
        $count = 11;
        $lastYear = $startYear + $count - 1;
        if ($lastYear > 2038) {
            $this->markTestSkipped('MySQL timestamps end in 2038, which the default horizon already covers.');
        }

        $context = $this->createCalendarContext('davrec4', 'davrec4admin');
        $org = $context['org'];
        $category = $context['category'];
        $user = $context['user'];

        $this->withCurrentUser($user, $org['org_id'], true, function () use ($category, $startYear, $count, $lastYear) {
            $GLOBALS['gTimezone'] = 'UTC';
            $service = new EventSaveService($this->getDatabase());
            $values = $this->eventValues($category, array(
                'event_from' => $startYear . '-01-01',
                'event_to' => $startYear . '-01-01',
            ));
            $values = array_merge($values, array(
                'event_recurrence_frequency' => 'yearly',
                'event_recurrence_interval' => 1,
                'event_recurrence_end_type' => 'count',
                'event_recurrence_count' => $count,
            ));
            $master = $service->saveData('', $values);
            $rows = $this->readSeriesRows((int)$master->getValue('dat_evr_id'));
            $lastRow = $rows[array_key_last($rows)];
            $this->assertSame($lastYear . '-01-01 10:00:00', $lastRow['dat_begin']);

            $modifiedValues = $this->eventValues($category, array(
                'dat_headline' => 'Late override',
                'event_from' => $lastYear . '-01-01',
                'event_from_time' => '14:00',
                'event_to' => $lastYear . '-01-01',
                'event_to_time' => '16:00',
            ));
            $service->saveData((string)$lastRow['dat_uuid'], $modifiedValues, '', false, 'this');

            $backend = new CalendarBackend();
            $object = $backend->getCalendarObject($category['cat_uuid'], $rows[0]['dat_uuid'] . '.ics');

            $this->assertIsArray($object);
            $this->assertStringContainsString('RECURRENCE-ID:' . $lastYear . '0101T100000', $object['calendardata']);
            $this->assertStringContainsString('SUMMARY:Late override', $object['calendardata']);
        });
    }

    /**
     * Test that an occurrence moved to another calendar does not leak or orphan its master.
     *
     * The backend matches the category-scoped core iCal export: a modified occurrence whose master
     * lives in another category is not exposed in the target category, because its UID belongs to
     * the master resource of the source calendar.
     *
     * @testdox An occurrence moved to another calendar does not expose an orphan override there
     */
    public function testOccurrenceMovedToAnotherCalendarIsNotExposedAsOrphan(): void
    {
        $fixture = $this->getFixture();
        $context = $this->createCalendarContext('davrec5', 'davrec5admin');
        $org = $context['org'];
        $sourceCategory = $context['category'];
        $targetCategory = $fixture->createAndSaveCategory('Other calendar', 'EVT', $org['org_id']);
        $user = $context['user'];

        $this->withCurrentUser($user, $org['org_id'], true, function () use ($sourceCategory, $targetCategory) {
            $GLOBALS['gTimezone'] = 'UTC';
            $service = new EventSaveService($this->getDatabase());
            $master = $service->saveData('', $this->dailySeries($this->eventValues($sourceCategory), 3));
            $rows = $this->readSeriesRows((int)$master->getValue('dat_evr_id'));

            $movedValues = $this->eventValues($targetCategory, array(
                'dat_headline' => 'Moved occurrence',
                'event_from' => '2030-01-02',
                'event_to' => '2030-01-02',
            ));
            $service->saveData((string)$rows[1]['dat_uuid'], $movedValues, '', false, 'this');

            $backend = new CalendarBackend();
            $sourceObjects = $backend->getCalendarObjects($sourceCategory['cat_uuid']);
            $targetObjects = $backend->getCalendarObjects($targetCategory['cat_uuid']);

            $this->assertCount(1, $sourceObjects);
            $sourceObject = $backend->getCalendarObject($sourceCategory['cat_uuid'], $sourceObjects[0]['uri']);
            $this->assertIsArray($sourceObject);
            $this->assertStringNotContainsString('Moved occurrence', $sourceObject['calendardata']);
            $this->assertSame(array(), $targetObjects);
            $this->assertNull($backend->getCalendarObject($targetCategory['cat_uuid'], $rows[1]['dat_uuid'] . '.ics'));
        });
    }
}
