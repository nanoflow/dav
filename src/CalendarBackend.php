<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Admidio\Categories\Entity\Category;
use Admidio\Events\Repository\EventRecurrenceRepository;
use Admidio\Events\Repository\EventRepository;
use Admidio\Events\Service\EventICalExportService;
use Admidio\Infrastructure\Language;

use Sabre\CalDAV\Backend\AbstractBackend;
use Sabre\CalDAV\Plugin;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\DAV\Exception\NotImplemented;

/**
 * Admidio CalDAV backend.
 *
 * This backend is used to connect Sabre DAV to Admidio. Every event category the requesting
 * user may see is exposed as a calendar; the calendar objects are the iCal representations
 * of its events, built by the same export service that answers the iCal download of Admidio
 * itself. The id of a calendar is the UUID of its event category.
 *
 * A recurring event is materialized in adm_events as a master row plus generated, modified and
 * cancelled rows. CalDAV expects one calendar object resource per iCalendar UID, so the rows of
 * one recurrence are folded into the resource of its master here. The export service then turns
 * that complete row set into one resource with the recurring master VEVENT (RRULE),
 * RECURRENCE-ID overrides and EXDATE cancellations.
 */
class CalendarBackend extends AbstractBackend
{
    use BackendFunctions;

    /**
     * Calendar objects of the current DAV request, keyed by calendar id and object uri. Sabre asks
     * for the listing first and then for each object, so the grouped recurrence rows are cached
     * for the request instead of being rebuilt for every single object.
     * @var array<string, array<string, array{eventRow: array<string,mixed>, eventRecords: array<int,array<string,mixed>>}>>
     */
    private array $calendarObjects = array();

    /**
     * Returns a list of calendars for a principal.
     *
     * Every project is an array with the following keys:
     *  * id, a unique id that will be used by other functions to modify the
     *    calendar. This can be the same as the uri or a database key.
     *  * uri. This is just the 'base uri' or 'filename' of the calendar.
     *  * principaluri. The owner of the calendar. Almost always the same as
     *    principalUri passed to this method.
     *
     * Furthermore it can contain webdav properties in clark notation. A very
     * common one is '{DAV:}displayname'.
     *
     * Many clients also require:
     * {urn:ietf:params:xml:ns:caldav}supported-calendar-component-set
     * For this property, you can just return an instance of
     * Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet.
     *
     * If you return {http://sabredav.org/ns}read-only and set the value to 1,
     * ACL will automatically be put in read-only mode.
     *
     * @param string $principalUri
     *
     * @return array
     */
    public function getCalendarsForUser($principalUri)
    {
        global $gDb;

        $user = $this->getUserByLoginName($this->getLoginNameFromPrincipalUri($principalUri));
        if ($user === null) {
            return [];
        }

        $user->checkRolesRight();
        $visibleCalendarIds = $user->getAllVisibleCategories('EVT');

        $calendars = [];
        foreach ($visibleCalendarIds as $categoryNumericId) {
            $calendar = new Category($gDb, $categoryNumericId);
            $calendarId = $calendar->getValue('cat_uuid', 'database');
            // The default categories keep their names as translation IDs in the database;
            // only the translation turns them into text. Sabre XML-escapes the result itself,
            // and legacy values keep HTML entities, which the DAV clients would show literally.
            $calendarName = $this->decodeHtmlEntities(
                Language::translateIfTranslationStrId($calendar->getValue('cat_name', 'database'))
            );

            $calendars[] = [
                'id' => $calendarId,
                'uri' => $calendarId,
                "{DAV:}displayname" => $calendarName,
                'principaluri' => $principalUri,
                '{http://sabredav.org/ns}read-only' => 1,
                '{' . Plugin::NS_CALDAV . '}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VEVENT']),
                '{http://apple.com/ns/ical/}calendar-order' => $calendarId,
            ];
        }
        return $calendars;
    }

    /**
     * Creates a new calendar for a principal.
     *
     * If the creation was a success, an id must be returned that can be used
     * to reference this calendar in other methods, such as updateCalendar.
     *
     * @param string $principalUri
     * @param string $calendarUri
     *
     * @return string
     */
    public function createCalendar($principalUri, $calendarUri, array $properties)
    {
        throw new NotImplemented('Adding calendars is not supported');
    }

    /**
     * Updates properties for a calendar.
     *
     * Calendars are projections of the Admidio event categories, so their properties are managed
     * in Admidio. The sabre abstract backend would silently ignore the patch; the read-only
     * contract of this server refuses it instead.
     *
     * @param mixed $calendarId
     * @param \Sabre\DAV\PropPatch $propPatch
     * @return void
     */
    public function updateCalendar($calendarId, \Sabre\DAV\PropPatch $propPatch)
    {
        throw new NotImplemented('Updating calendars is not supported');
    }

    /**
     * Delete a calendar and all it's objects.
     *
     * @param mixed $calendarId
     */
    public function deleteCalendar($calendarId)
    {
        throw new NotImplemented('Deleting calendars is not supported');
    }

    /**
     * Returns all calendar objects within a calendar.
     *
     * Every item contains an array with the following keys:
     *   * calendardata - The iCalendar-compatible calendar data
     *   * uri - a unique key which will be used to construct the uri. This can
     *     be any arbitrary string, but making sure it ends with '.ics' is a
     *     good idea. This is only the basename, or filename, not the full
     *     path.
     *   * lastmodified - a timestamp of the last modification time
     *   * etag - An arbitrary string, surrounded by double-quotes. (e.g.:
     *   '  "abcdef"')
     *   * size - The size of the calendar objects, in bytes.
     *   * component - optional, a string containing the type of object, such
     *     as 'vevent' or 'vtodo'. If specified, this will be used to populate
     *     the Content-Type header.
     *
     * Note that the etag is optional, but it's highly encouraged to return for
     * speed reasons.
     *
     * The calendardata is also optional. If it's not returned
     * 'getCalendarObject' will be called later, which *is* expected to return
     * calendardata.
     *
     * If neither etag or size are specified, the calendardata will be
     * used/fetched to determine these numbers. If both are specified the
     * amount of times this is needed is reduced by a great degree.
     *
     * @param mixed $calendarId
     *
     * @return array
     */
    public function getCalendarObjects($calendarId)
    {
        $result = array();

        foreach ($this->getCalendarObjectData((string)$calendarId) as $objectUri => $object) {
            $result[] = array(
                'id' => $object['eventRow']['dat_id'],
                'uri' => $objectUri,
                'lastmodified' => $this->getLastModifiedTimestamp($object['eventRecords']),
                'component' => 'vevent',
            );
        }

        return $result;
    }

    /**
     * Returns information from a single calendar object, based on it's object
     * uri.
     *
     * The object uri is only the basename, or filename and not a full path.
     *
     * The returned array must have the same keys as getCalendarObjects. The
     * 'calendardata' object is required here though, while it's not required
     * for getCalendarObjects.
     *
     * This method must return null if the object did not exist.
     *
     * @param mixed  $calendarId
     * @param string $objectUri
     *
     * @return array|null
     */
    public function getCalendarObject($calendarId, $objectUri)
    {
        global $gDb, $gTimezone;

        $calendarObjects = $this->getCalendarObjectData((string)$calendarId);
        if (!isset($calendarObjects[$objectUri])) {
            // The uri no longer identifies a known object. Generated occurrences of a recurring
            // event are not separate resources any more; their data belongs to the master object.
            return null;
        }

        $object = $calendarObjects[$objectUri];
        $calendarData = (string) (new EventICalExportService($gDb, $gTimezone))->createCalendar($object['eventRecords']);

        return [
            'id' => $object['eventRow']['dat_id'],
            'uri' => $objectUri,
            'lastmodified' => $this->getLastModifiedTimestamp($object['eventRecords']),
            'calendardata' => $calendarData,
            'component' => 'vevent',
        ];
    }

    /**
     * Creates a new calendar object.
     *
     * The object uri is only the basename, or filename and not a full path.
     *
     * It is possible return an etag from this function, which will be used in
     * the response to this PUT request. Note that the ETag must be surrounded
     * by double-quotes.
     *
     * However, you should only really return this ETag if you don't mangle the
     * calendar-data. If the result of a subsequent GET to this object is not
     * the exact same as this request body, you should omit the ETag.
     *
     * @param mixed  $calendarId
     * @param string $objectUri
     * @param string $calendarData
     *
     * @return string|null
     */
    public function createCalendarObject($calendarId, $objectUri, $calendarData)
    {
        throw new NotImplemented('Creating calendar objects is not supported');
    }

    /**
     * Updates an existing calendarobject, based on it's uri.
     *
     * The object uri is only the basename, or filename and not a full path.
     *
     * It is possible return an etag from this function, which will be used in
     * the response to this PUT request. Note that the ETag must be surrounded
     * by double-quotes.
     *
     * However, you should only really return this ETag if you don't mangle the
     * calendar-data. If the result of a subsequent GET to this object is not
     * the exact same as this request body, you should omit the ETag.
     *
     * @param mixed  $calendarId
     * @param string $objectUri
     * @param string $calendarData
     *
     * @return string|null
     */
    public function updateCalendarObject($calendarId, $objectUri, $calendarData)
    {
        throw new NotImplemented('Updating calendar objects is not supported');
    }

    /**
     * Deletes an existing calendar object.
     *
     * The object uri is only the basename, or filename and not a full path.
     *
     * @param mixed  $calendarId
     * @param string $objectUri
     */
    public function deleteCalendarObject($calendarId, $objectUri)
    {
        throw new NotImplemented('Deleting calendar objects is not supported');
    }

    /**
     * Build the calendar objects of one calendar, one object per iCalendar UID.
     *
     * Recurring events are materialized in adm_events as a master row plus generated, modified
     * and cancelled rows. CalDAV expects one resource per UID, so all occurrences of a recurrence
     * are folded into the resource of its master. The core export service turns that complete row
     * set into the master VEVENT with RRULE, the RECURRENCE-ID overrides and the EXDATE
     * cancellations.
     *
     * Standalone events become one object each, exactly like before recurring events existed.
     *
     * @param string $calendarId UUID of the event category
     * @return array<string, array{eventRow: array<string,mixed>, eventRecords: array<int,array<string,mixed>>}>
     */
    private function getCalendarObjectData(string $calendarId): array
    {
        if (isset($this->calendarObjects[$calendarId])) {
            return $this->calendarObjects[$calendarId];
        }

        $objects = array();
        $recurrenceRows = array();

        foreach ($this->findEvents($calendarId)->getDataSet()['recordset'] as $eventRecord) {
            $recurrenceId = (int)($eventRecord['dat_evr_id'] ?? 0);

            if ($recurrenceId === 0) {
                $objects[$this->getObjectUri($eventRecord)] = array(
                    'eventRow' => $eventRecord,
                    'eventRecords' => array($eventRecord),
                );
                continue;
            }

            $recurrenceRows[$recurrenceId][] = $eventRecord;
        }

        foreach ($recurrenceRows as $recurrenceId => $rows) {
            $masterRecord = $this->findRecurrenceMasterRecord($recurrenceId, $rows, $calendarId);
            if ($masterRecord === null) {
                continue;
            }

            $objects[$this->getObjectUri($masterRecord)] = array(
                'eventRow' => $masterRecord,
                'eventRecords' => $this->collectRecurrenceRecords($masterRecord, $rows),
            );
        }

        $this->calendarObjects[$calendarId] = $objects;

        return $objects;
    }

    /**
     * Find the master row of a materialized recurrence inside one calendar.
     *
     * The master is normally part of the visible rows. When it is hidden (for example because the
     * first occurrence was cancelled) the recurrence rule points to its id, and the event entity
     * is read directly - but only if the master still belongs to the requested calendar.
     *
     * A recurrence whose master lives in another category (a single occurrence can be moved to
     * another calendar) is not exposed here. Its UID belongs to the other calendar; exposing it
     * would either leak the master event or create a duplicate UID in this collection.
     *
     * @param int $recurrenceId Technical id of the recurrence rule
     * @param array<int,array<string,mixed>> $rows Visible rows of this recurrence in this calendar
     * @param string $calendarId UUID of the event category
     * @return array<string,mixed>|null
     */
    private function findRecurrenceMasterRecord(int $recurrenceId, array $rows, string $calendarId): ?array
    {
        global $gDb;

        $masterId = 0;
        foreach ($rows as $row) {
            if ((string)($row['dat_recurrence_status'] ?? '') === 'master') {
                $masterId = (int)$row['dat_id'];
                break;
            }
        }

        if ($masterId === 0) {
            $recurrence = (new EventRecurrenceRepository($gDb))->readById($recurrenceId);
            if ($recurrence !== null) {
                $masterId = (int)$recurrence->getValue('evr_dat_id_master');
            }
        }

        if ($masterId > 0) {
            foreach ($rows as $row) {
                if ((int)$row['dat_id'] === $masterId) {
                    return $this->normalizeMasterRecord($row);
                }
            }

            $hiddenMaster = $this->readEventRecord($masterId);
            if ($hiddenMaster === null || (string)($hiddenMaster['cat_uuid'] ?? '') !== $calendarId) {
                return null;
            }

            return $this->normalizeMasterRecord($hiddenMaster);
        }

        // A series without a resolvable rule should not exist. Fall back to its first visible row
        // so the occurrences stay available instead of silently disappearing.
        return $this->normalizeMasterRecord($rows[0]);
    }

    /**
     * Mark the selected row as the master for the export.
     *
     * Editing only the first occurrence of a series changes the status of the master row itself to
     * "modified". Exporting that status would emit the row once as recurring master and a second
     * time as a RECURRENCE-ID exception with the same UID and start. The stored row is untouched;
     * only the copy handed to the export service is normalized.
     *
     * @param array<string,mixed> $record Event record of the master occurrence
     * @return array<string,mixed>
     */
    private function normalizeMasterRecord(array $record): array
    {
        $record['dat_recurrence_status'] = 'master';

        return $record;
    }

    /**
     * Build the record set the core export service needs for one recurring series.
     *
     * Cancelled rows are missing from the repository result; the export service reads them itself
     * to create the EXDATE list. Generated rows and modified overrides are passed along, the export
     * service decides which of them become part of the resource.
     *
     * @param array<string,mixed> $masterRecord Master record of the recurrence
     * @param array<int,array<string,mixed>> $rows Visible rows of the same recurrence
     * @return array<int,array<string,mixed>>
     */
    private function collectRecurrenceRecords(array $masterRecord, array $rows): array
    {
        $records = array($masterRecord);

        foreach ($rows as $row) {
            if ((int)$row['dat_id'] !== (int)$masterRecord['dat_id']) {
                $records[] = $row;
            }
        }

        return $records;
    }

    /**
     * Read an event row through the core entity, including rows the event repository hides.
     *
     * This is needed for a recurrence whose master is cancelled: the remaining generated
     * occurrences are visible, so the series must still be exported with its RRULE and the
     * cancelled first occurrence as EXDATE.
     *
     * @param int $eventId Technical id of the event
     * @return array<string,mixed>|null
     */
    private function readEventRecord(int $eventId): ?array
    {
        global $gDb;

        $event = new EventRecord($gDb);
        if (!$event->readDataById($eventId)) {
            return null;
        }

        return $event->getDatabaseRow();
    }

    /**
     * The DAV object uri of an event resource.
     * @param array<string,mixed> $eventRecord The event row that owns the resource
     * @return string
     */
    private function getObjectUri(array $eventRecord): string
    {
        return (string)$eventRecord['dat_uuid'] . '.ics';
    }

    /**
     * The modification timestamp of a calendar resource.
     *
     * A recurring resource contains the master and all of its exceptions, so the newest change of
     * any of those rows is the modification time of the resource.
     *
     * @param array<int,array<string,mixed>> $eventRecords Records of the resource
     * @return int
     */
    private function getLastModifiedTimestamp(array $eventRecords): int
    {
        $lastModified = 0;

        foreach ($eventRecords as $eventRecord) {
            $timestamp = strtotime((string)(($eventRecord['dat_timestamp_change'] ?? '') ?: ($eventRecord['dat_timestamp_create'] ?? '')));
            if ($timestamp !== false && $timestamp > $lastModified) {
                $lastModified = $timestamp;
            }
        }

        return $lastModified;
    }

    /**
     * The events of one event category, restricted to the events the requesting user may see.
     *
     * The repository is queried without a practical date limit: a series materialized with a
     * large count can have occurrences beyond the default ten-year listing horizon, and all of
     * them belong to the one recurring resource.
     *
     * @param string $calendarId UUID of the event category
     * @return EventRepository
     */
    private function findEvents(string $calendarId): EventRepository
    {
        global $gDb;

        $repository = new EventRepository($gDb);
        $repository->setCategoryUuid($calendarId);
        $repository->setMode('all');
        $repository->setDateRange('1970-01-01', DATE_MAX);

        return $repository;
    }
}
