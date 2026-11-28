<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Admidio\Categories\Entity\Category;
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
 * itself, so recurring events are handled identically here. The id of a calendar is the UUID
 * of its event category.
 */
class CalendarBackend extends AbstractBackend
{
    use BackendFunctions;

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
        $result = [];
        foreach ($this->findEvents($calendarId)->getDataSet()['recordset'] as $event) {
            $lastModified = strtotime((string)($event['dat_timestamp_change'] ?: $event['dat_timestamp_create']));

            $result[] = [
                'id' => $event['dat_id'],
                'uri' => $event['dat_uuid'] . '.ics',
                'lastmodified' => $lastModified,
                'component' => 'vevent',
            ];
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

        $repository = $this->findEvents($calendarId);
        $repository->setEventUuid(str_replace('.ics', '', $objectUri));

        // The repository only reads events of categories the requesting user may see, so an
        // invisible event is answered as "not found" here.
        $eventRecords = $repository->getDataSet()['recordset'];
        if (count($eventRecords) === 0) {
            return null;
        }

        $event = $eventRecords[0];
        $lastModified = strtotime((string)($event['dat_timestamp_change'] ?: $event['dat_timestamp_create']));

        $calendarData = (string) (new EventICalExportService($gDb, $gTimezone))->createCalendar(array($event));

        return [
            'id' => $event['dat_id'],
            'uri' => $event['dat_uuid'] . '.ics',
            'lastmodified' => $lastModified,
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
     * The events of one event category, restricted to the events the requesting user may see.
     * @param string $calendarId
     * @return EventRepository
     */
    private function findEvents(string $calendarId): EventRepository
    {
        global $gDb;

        $repository = new EventRepository($gDb);
        $repository->setCategoryUuid($calendarId);
        $repository->setMode('all');
        $repository->setDateRange();

        return $repository;
    }
}
