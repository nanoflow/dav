<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Admidio\Categories\Entity\Category;
use Admidio\Events\Entity\Event;
use Admidio\Events\Repository\EventRecurrenceRepository;
use Admidio\Events\Repository\EventRepository;
use Admidio\Events\Service\EventICalExportService;
use Admidio\Events\Service\EventParticipationService;
use Admidio\Events\ValueObject\Participants;
use Admidio\Infrastructure\Exception as AdmidioException;
use Admidio\Infrastructure\Language;
use Admidio\Users\Entity\User;

use Sabre\CalDAV\Backend\AbstractBackend;
use Sabre\CalDAV\Backend\SyncSupport;
use Sabre\CalDAV\Plugin;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\NotImplemented;
use Sabre\VObject\ParseException;
use Sabre\VObject\Reader;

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
class CalendarBackend extends AbstractBackend implements SyncSupport
{
    use BackendFunctions;

    /**
     * Version of the ETag input structure. It is part of the hash so a change to the export
     * representation can invalidate all stored calendar ETags even when the source rows did not
     * change.
     */
    private const ETAG_FORMAT_VERSION = 3;

    /**
     * Calendar objects of the current DAV request, keyed by calendar id and object uri. Sabre asks
     * for the listing first and then for each object, so the grouped recurrence rows are cached
     * for the request instead of being rebuilt for every single object.
     * @var array<string, array<string, array{eventRow: array<string,mixed>, eventRecords: array<int,array<string,mixed>>, etag: string}>>
     */
    private array $calendarObjects = array();

    /**
     * Rendered iCalendar data of calendar objects requested in this request.
     * @var array<string, array<string, array{calendardata: string, size: int}>>
     */
    private array $renderedCalendarObjects = array();

    /**
     * Recurrence rules read while calculating the calendar ETags of this request, keyed by rule id.
     * @var array<int, array<string,mixed>|null>
     */
    private array $recurrenceRows = array();

    /**
     * Cancelled occurrences read while calculating the calendar ETags of this request, keyed by rule id.
     * @var array<int, array<int,array{original_begin:string,all_day:bool}>>
     */
    private array $cancelledRecurrenceRows = array();

    /**
     * Sync resource maps of calendars in this request, keyed by calendar id.
     * @var array<string, array<string,string>>
     */
    private array $syncResources = array();

    /**
     * The event category ids selected on the preferences page, or null while not read yet.
     * An empty array means every category the user may see is offered.
     * @var array<int,int>|null
     */
    private ?array $configuredCalendarCategoryIds = null;

    /**
     * The event categories the administrator selected for CalDAV, empty for all categories.
     *
     * @return array<int,int> Positive category ids
     */
    private function getConfiguredCalendarCategoryIds(): array
    {
        if ($this->configuredCalendarCategoryIds !== null) {
            return $this->configuredCalendarCategoryIds;
        }

        $configured = $this->getSettingValues()['dav_calendar_categories'] ?? array();
        if (!is_array($configured)) {
            $configured = explode(',', (string)$configured);
        }

        $ids = array();
        foreach ($configured as $categoryId) {
            if (is_scalar($categoryId) && ctype_digit(trim((string)$categoryId)) && (int)$categoryId > 0) {
                $ids[(int)$categoryId] = (int)$categoryId;
            }
        }

        $this->configuredCalendarCategoryIds = array_values($ids);
        return $this->configuredCalendarCategoryIds;
    }

    /**
     * Whether clients may answer the participation of the requesting user through the scheduling outbox.
     *
     * The calendars themselves stay read-only. This setting only adds the organizer and the own
     * attendee line to the export and enables the scheduling reply endpoint of the DAV server.
     *
     * @return bool True if calendar participation responses are enabled
     */
    public function isSchedulingEnabled(): bool
    {
        return (bool)($this->getSettingValues()['dav_caldav_scheduling_enabled'] ?? false);
    }

    /**
     * Whether the requesting user may change their own participation on a calendar object.
     *
     * Only events that export attendees carry a participation response. They receive the narrow
     * write-content privilege on the calendar object, so the DAV endpoint refuses writes to plain
     * events.
     *
     * @param string $calendarId UUID of the event category
     * @param string $objectUri Filename of the calendar object
     * @return bool True if the object carries participation data for the requesting user
     */
    public function isCalendarObjectParticipationWritable(string $calendarId, string $objectUri): bool
    {
        global $gDb;

        if (!$this->isSchedulingEnabled()) {
            return false;
        }

        $calendarObjects = $this->getCalendarObjectData($calendarId);
        if (!isset($calendarObjects[$objectUri])) {
            return false;
        }
        $viewer = $this->getRequestingUser();
        if ($viewer === null) {
            return false;
        }

        $schedulingService = new EventSchedulingService($gDb);
        foreach ($calendarObjects[$objectUri]['eventRecords'] as $eventRecord) {
            $scheduling = $schedulingService->getRecordSchedulingProperties($eventRecord, $viewer);
            if ($scheduling !== null && count($scheduling['attendees'] ?? array()) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The user of the current DAV request, or null if no user context is available.
     *
     * @return User|null Requesting user
     */
    private function getRequestingUser(): ?User
    {
        global $gCurrentUser;

        return $gCurrentUser instanceof User ? $gCurrentUser : null;
    }

    /**
     * Whether a category is part of the configured CalDAV category selection.
     *
     * @param int $categoryId Numeric category id
     * @return bool True if the selection is empty or contains the category
     */
    private function isCategorySelected(int $categoryId): bool
    {
        $configured = $this->getConfiguredCalendarCategoryIds();
        return $configured === array() || in_array($categoryId, $configured, true);
    }

    /**
     * Whether a calendar category is part of the configured CalDAV category selection.
     *
     * @param string $calendarId UUID of the event category
     * @return bool True if the category is selected or the selection is empty
     */
    private function isCalendarCategorySelected(string $calendarId): bool
    {
        if ($this->getConfiguredCalendarCategoryIds() === array()) {
            return true;
        }

        global $gDb;
        $category = new Category($gDb);
        if (!$category->readDataByUuid($calendarId)) {
            return false;
        }

        return $this->isCategorySelected((int)$category->getValue('cat_id', 'database'));
    }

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
        $configuredCategoryIds = $this->getConfiguredCalendarCategoryIds();

        $calendars = [];
        foreach ($visibleCalendarIds as $categoryNumericId) {
            if ($configuredCategoryIds !== array() && !in_array((int)$categoryNumericId, $configuredCategoryIds, true)) {
                continue;
            }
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
                'etag' => $object['etag'],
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

        $calendarId = (string)$calendarId;
        $calendarObjects = $this->getCalendarObjectData($calendarId);
        if (!isset($calendarObjects[$objectUri])) {
            // The uri no longer identifies a known object. Generated occurrences of a recurring
            // event are not separate resources any more; their data belongs to the master object.
            return null;
        }

        $object = $calendarObjects[$objectUri];
        if (!isset($this->renderedCalendarObjects[$calendarId][$objectUri])) {
            $calendarData = (string)(new EventICalExportService($gDb, $gTimezone))->createCalendar($object['eventRecords']);
            if ($this->isSchedulingEnabled()) {
                $viewer = $this->getRequestingUser();
                if ($viewer !== null) {
                    $calendarData = (new EventSchedulingService($gDb))->addSchedulingProperties(
                        $calendarData,
                        $object['eventRow'],
                        $viewer
                    );
                }
            }
            $this->renderedCalendarObjects[$calendarId][$objectUri] = array(
                'calendardata' => $calendarData,
                'size' => strlen($calendarData),
            );
        }
        $rendered = $this->renderedCalendarObjects[$calendarId][$objectUri];

        return [
            'id' => $object['eventRow']['dat_id'],
            'uri' => $objectUri,
            'lastmodified' => $this->getLastModifiedTimestamp($object['eventRecords']),
            'calendardata' => $rendered['calendardata'],
            'etag' => $object['etag'],
            'size' => $rendered['size'],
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
        global $gDb;

        if (!$this->isSchedulingEnabled()) {
            throw new NotImplemented('Updating calendar objects is not supported');
        }

        $calendarId = (string)$calendarId;
        $objectUri = (string)$objectUri;
        if (!$this->isCalendarVisible($calendarId)) {
            throw new NotFound('Calendar not found');
        }
        $calendarObjects = $this->getCalendarObjectData($calendarId);
        if (!isset($calendarObjects[$objectUri])) {
            throw new NotFound('Calendar object not found');
        }

        $user = $this->getRequestingUser();
        if ($user === null) {
            throw new Forbidden('No authenticated user');
        }

        if (is_resource($calendarData)) {
            $calendarData = stream_get_contents($calendarData);
        }
        try {
            $vObject = Reader::read((string)$calendarData);
        } catch (ParseException $exception) {
            throw new BadRequest('The request body must be a valid iCalendar object. Parse error: ' . $exception->getMessage());
        }

        $object = $calendarObjects[$objectUri];
        $partstat = $this->readOwnPartstatFromVCalendar($vObject, $user, (string)$object['eventRow']['dat_uuid']);
        $vObject->destroy();

        $event = new Event($gDb);
        $event->setArray($object['eventRow']);
        $participationService = new EventParticipationService($gDb);
        $currentState = $participationService->getActiveState($event, $user);
        $currentPartstat = match ($currentState) {
            Participants::STATE_ATTENDING => 'ACCEPTED',
            Participants::STATE_TENTATIVE => 'TENTATIVE',
            Participants::STATE_REFUSED => 'DECLINED',
            default => 'NEEDS-ACTION'
        };

        if ($partstat === $currentPartstat) {
            throw new Forbidden('Only a participation response may change a calendar object');
        }

        $mode = match ($partstat) {
            'ACCEPTED' => EventParticipationService::MODE_ATTEND,
            'TENTATIVE' => EventParticipationService::MODE_TENTATIVE,
            'DECLINED' => EventParticipationService::MODE_CANCEL,
            default => throw new BadRequest('Unsupported participation status "' . $partstat . '"')
        };

        try {
            $participationService->changeParticipation($event, $user, $mode, $user);
        } catch (AdmidioException $exception) {
            throw new Forbidden($exception->getMessage());
        }

        if ($this->getSyncMaxStalenessMinutes() > 0) {
            (new SyncState())->invalidateCachedHead(SyncState::TYPE_CALENDAR, $calendarId);
        }

        // Rebuild the resource map of this request with the new participation state so the response
        // carries the ETag of the data the client will receive next.
        unset($this->calendarObjects[$calendarId], $this->renderedCalendarObjects[$calendarId], $this->syncResources[$calendarId]);
        $updatedObjects = $this->getCalendarObjectData($calendarId);

        return $updatedObjects[$objectUri]['etag'] ?? null;
    }

    /**
     * Read the participation status of the requesting user from a submitted calendar object.
     *
     * @param \Sabre\VObject\Component $vObject Parsed submitted calendar data
     * @param User $user Requesting user
     * @param string $expectedUid UID of the calendar resource being updated
     * @return string Participation status of the requesting user
     * @throws BadRequest If the calendar data is not a single valid VEVENT response
     * @throws Forbidden If the submitted data has no attendee line for the requesting user
     */
    private function readOwnPartstatFromVCalendar($vObject, User $user, string $expectedUid): string
    {
        global $gDb;

        $schedulingService = new EventSchedulingService($gDb);
        $userAddresses = array_map(
            static fn(string $address): string => strtolower(trim($address)),
            $schedulingService->getCalendarUserAddresses($user)
        );

        $states = array();
        $foundEvent = false;
        foreach ($vObject->getComponents() as $component) {
            if ($component->name !== 'VEVENT') {
                continue;
            }
            $foundEvent = true;
            if (trim((string)$component->UID) !== $expectedUid) {
                throw new BadRequest('A calendar object update must keep the event UID');
            }
            foreach ($component->SELECT('ATTENDEE') as $attendee) {
                if (!in_array(strtolower(trim((string)$attendee->getValue())), $userAddresses, true)) {
                    continue;
                }
                $partstatProperty = $attendee['PARTSTAT'] ?? null;
                $partstat = $partstatProperty !== null ? strtoupper(trim((string)$partstatProperty->getValue())) : '';
                if ($partstat === '') {
                    throw new BadRequest('The attendee must contain a PARTSTAT');
                }
                $states[$partstat] = true;
            }
        }

        if (!$foundEvent) {
            throw new BadRequest('The calendar object must contain a VEVENT');
        }
        if (count($states) === 0) {
            throw new Forbidden('Only a participation response may change a calendar object');
        }
        if (count($states) > 1) {
            throw new BadRequest('The calendar object contains conflicting participation statuses');
        }

        return (string)array_key_first($states);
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
     * The current sync token of a calendar for the requesting user.
     *
     * The token is the hash of the current resource map (URI => ETag) and its snapshot is stored
     * so a client can use the advertised token for a later incremental sync report. It is
     * calculated lazily by the calendar node only when a client asks for the sync-token or getctag
     * property, so a normal request for a calendar does not render all events of the collection.
     *
     * @param string $calendarId UUID of the event category
     * @return string|null The current sync token, or null if the calendar is not visible
     */
    public function getSyncTokenForCalendar($calendarId): ?string
    {
        $calendarId = (string)$calendarId;
        if (!$this->isCalendarVisible($calendarId)) {
            return null;
        }

        return (new SyncState())->getToken(
            SyncState::TYPE_CALENDAR,
            $calendarId,
            fn(): array => $this->getSyncResourcesForCalendar($calendarId),
            $this->getSyncSettingsHash(),
            $this->getSyncMaxStalenessMinutes()
        );
    }

    /**
     * Return the changes in a calendar since the supplied sync token.
     *
     * @param mixed $calendarId UUID of the event category
     * @param string|null $syncToken Token supplied by the client, or null for the initial sync
     * @param int $syncLevel Sync depth requested by the client
     * @param int|null $limit Maximum number of changed resources requested by the client
     * @return array|null Change set for sabre, or null if the token is invalid
     */
    public function getChangesForCalendar($calendarId, $syncToken, $syncLevel, $limit = null)
    {
        $calendarId = (string)$calendarId;
        if (!$this->isCalendarVisible($calendarId)) {
            return null;
        }

        return (new SyncState())->getChanges(
            SyncState::TYPE_CALENDAR,
            $calendarId,
            $syncToken === null ? null : (string)$syncToken,
            fn(): array => $this->getSyncResourcesForCalendar($calendarId),
            $this->getSyncSettingsHash(),
            $this->getSyncMaxStalenessMinutes(),
            $limit === null ? null : (int)$limit
        );
    }

    /**
     * Build the settings fingerprint of a CalDAV collection cache.
     *
     * @return string 64 character SHA-256 hash
     */
    private function getSyncSettingsHash(): string
    {
        global $gTimezone;

        $settings = $this->getSettingValues();

        return $this->createSyncSettingsHash(array(
            'calendar_categories' => $this->normalizeSyncSettingIds($settings['dav_calendar_categories'] ?? array()),
            'timezone' => (string)($gTimezone ?? ''),
            'scheduling_enabled' => $this->isSchedulingEnabled(),
            'etag_format_version' => self::ETAG_FORMAT_VERSION
        ));
    }

    /**
     * The resource map (URI => ETag) of a calendar for the requesting user.
     *
     * @param string $calendarId UUID of the event category
     * @return array<string,string> Map of object URI to ETag
     */
    private function getSyncResourcesForCalendar(string $calendarId): array
    {
        if (isset($this->syncResources[$calendarId])) {
            return $this->syncResources[$calendarId];
        }

        $resources = array();
        foreach ($this->getCalendarObjectData($calendarId) as $objectUri => $object) {
            $resources[$objectUri] = $object['etag'];
        }

        $this->syncResources[$calendarId] = $resources;

        return $resources;
    }

    /**
     * Whether the event category is visible to the current DAV user.
     *
     * @param string $calendarId UUID of the event category
     * @return bool True if the category exists and is among the user's visible event categories
     */
    private function isCalendarVisible(string $calendarId): bool
    {
        global $gDb, $gCurrentUser;

        if (!is_object($gCurrentUser)) {
            return false;
        }

        $category = new Category($gDb);
        if (!$category->readDataByUuid($calendarId)) {
            return false;
        }

        $categoryId = (int)$category->getValue('cat_id', 'database');

        return in_array($categoryId, $gCurrentUser->getAllVisibleCategories('EVT'), true)
            && $this->isCategorySelected($categoryId);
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
     * The records are sorted by their technical id so the export and its ETag stay stable when
     * several rows share the same begin timestamp. Rendering the iCalendar data is deferred to
     * getCalendarObject(), so listings and sync-token calculations do not render every event.
     *
     * @param string $calendarId UUID of the event category
     * @return array<string, array{eventRow: array<string,mixed>, eventRecords: array<int,array<string,mixed>>, etag: string}>
     */
    private function getCalendarObjectData(string $calendarId): array
    {
        if (isset($this->calendarObjects[$calendarId])) {
            return $this->calendarObjects[$calendarId];
        }

        if (!$this->isCalendarCategorySelected($calendarId)) {
            $this->calendarObjects[$calendarId] = array();
            return array();
        }

        $objects = array();
        $recurrenceRows = array();

        foreach ($this->findEvents($calendarId)->getDataSet()['recordset'] as $eventRecord) {
            $recurrenceId = (int)($eventRecord['dat_evr_id'] ?? 0);

            if ($recurrenceId === 0) {
                $eventRecords = $this->sortEventRecords(array($eventRecord));
                $objects[$this->getObjectUri($eventRecord)] = array(
                    'eventRow' => $eventRecord,
                    'eventRecords' => $eventRecords,
                    'etag' => $this->createCalendarObjectEtag($eventRecords),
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

            $eventRecords = $this->sortEventRecords($this->collectRecurrenceRecords($masterRecord, $rows));
            $objects[$this->getObjectUri($masterRecord)] = array(
                'eventRow' => $masterRecord,
                'eventRecords' => $eventRecords,
                'etag' => $this->createCalendarObjectEtag($eventRecords),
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
     * Sort event rows of one resource into a stable order for export and ETag calculation.
     *
     * @param array<int,array<string,mixed>> $eventRecords Event rows of the resource
     * @return array<int,array<string,mixed>> Rows sorted by technical id and UUID
     */
    private function sortEventRecords(array $eventRecords): array
    {
        usort($eventRecords, static function (array $left, array $right): int {
            $idOrder = ((int)($left['dat_id'] ?? 0)) <=> ((int)($right['dat_id'] ?? 0));

            return $idOrder !== 0
                ? $idOrder
                : strcmp((string)($left['dat_uuid'] ?? ''), (string)($right['dat_uuid'] ?? ''));
        });

        return $eventRecords;
    }

    /**
     * Calculate the strong ETag of a calendar object from its source rows.
     *
     * The exported iCalendar document is a deterministic function of the event rows, the
     * recurrence rule, the cancelled occurrences that become EXDATE values and the configured
     * timezone. Hashing those inputs avoids rendering the complete iCalendar data for every
     * object during PROPFIND or a sync-token lookup, while still changing the ETag for every
     * content change. The records are already sorted canonically by the caller.
     *
     * @param array<int,array<string,mixed>> $eventRecords Event rows that form the resource
     * @return string Quoted ETag value
     */
    private function createCalendarObjectEtag(array $eventRecords): string
    {
        global $gDb, $gTimezone;

        $records = array();
        foreach ($eventRecords as $eventRecord) {
            $record = array();
            foreach ($eventRecord as $column => $value) {
                if (str_starts_with((string)$column, 'dat_')) {
                    $record[$column] = $value;
                }
            }
            $records[] = $record;
        }

        $payload = array(
            'version' => self::ETAG_FORMAT_VERSION,
            'timezone' => (string)($gTimezone ?? ''),
            'records' => $records,
            'recurrences' => $this->getRecurrenceDataForEtag($eventRecords),
            'cancelled' => $this->getCancelledRecurrenceDataForEtag($eventRecords),
        );

        if ($this->isSchedulingEnabled()) {
            $viewer = $this->getRequestingUser();
            if ($viewer !== null && isset($gDb)) {
                $payload['scheduling'] = (new EventSchedulingService($gDb))->getFingerprint($eventRecords, $viewer);
            }
        }

        return '"' . hash('sha256', serialize($payload)) . '"';
    }

    /**
     * Read the recurrence rules that influence the exported iCalendar data of a resource.
     *
     * @param array<int,array<string,mixed>> $eventRecords Event rows of one resource
     * @return array<int,array<string,mixed>> Relevant recurrence fields keyed by recurrence id
     */
    private function getRecurrenceDataForEtag(array $eventRecords): array
    {
        global $gDb;

        $recurrenceIds = array();
        foreach ($eventRecords as $eventRecord) {
            $recurrenceId = (int)($eventRecord['dat_evr_id'] ?? 0);
            if ($recurrenceId > 0) {
                $recurrenceIds[$recurrenceId] = $recurrenceId;
            }
        }
        ksort($recurrenceIds);

        $recurrences = array();
        foreach ($recurrenceIds as $recurrenceId) {
            if (!array_key_exists($recurrenceId, $this->recurrenceRows)) {
                $recurrence = (new EventRecurrenceRepository($gDb))->readById($recurrenceId);
                if ($recurrence === null) {
                    $this->recurrenceRows[$recurrenceId] = null;
                } else {
                    $this->recurrenceRows[$recurrenceId] = array(
                        'master' => (int)$recurrence->getValue('evr_dat_id_master', 'database'),
                        'frequency' => (string)$recurrence->getValue('evr_frequency', 'database'),
                        'interval' => (int)$recurrence->getValue('evr_interval', 'database'),
                        'byday' => (string)$recurrence->getValue('evr_byday', 'database'),
                        'bymonthday' => (string)$recurrence->getValue('evr_bymonthday', 'database'),
                        'monthly_mode' => (string)$recurrence->getValue('evr_monthly_mode', 'database'),
                        'end_type' => (string)$recurrence->getValue('evr_end_type', 'database'),
                        'until' => (string)$recurrence->getValue('evr_until', 'database'),
                        'count' => (string)$recurrence->getValue('evr_count', 'database'),
                        'timezone' => (string)$recurrence->getValue('evr_timezone', 'database'),
                    );
                }
            }
            $recurrences[$recurrenceId] = $this->recurrenceRows[$recurrenceId];
        }

        return $recurrences;
    }

    /**
     * Read the cancelled occurrences that the export service turns into EXDATE values.
     *
     * The event repository excludes cancelled rows, so they are read by recurrence id for the
     * visible series, with the same fields and filter as EventICalExportService. Including them
     * in the ETag input ensures EXDATE changes invalidate the resource even when the visible rows
     * did not change.
     *
     * @param array<int,array<string,mixed>> $eventRecords Event rows of one resource
     * @return array<int,array<int,array{original_begin:string,all_day:bool}>> Cancelled rows keyed by recurrence id
     */
    private function getCancelledRecurrenceDataForEtag(array $eventRecords): array
    {
        global $gDb;

        $recurrenceIds = array();
        foreach ($eventRecords as $eventRecord) {
            $recurrenceId = (int)($eventRecord['dat_evr_id'] ?? 0);
            if ($recurrenceId > 0) {
                $recurrenceIds[$recurrenceId] = $recurrenceId;
            }
        }
        ksort($recurrenceIds);

        $cancelled = array();
        foreach ($recurrenceIds as $recurrenceId) {
            if (!array_key_exists($recurrenceId, $this->cancelledRecurrenceRows)) {
                $this->cancelledRecurrenceRows[$recurrenceId] = array();
                $sql = 'SELECT dat_recurrence_original_begin, dat_all_day
                          FROM ' . TBL_EVENTS . '
                         WHERE dat_evr_id = ?
                           AND dat_recurrence_status = ?
                           AND dat_recurrence_original_begin IS NOT NULL
                      ORDER BY dat_id';
                $statement = $gDb->queryPrepared($sql, array($recurrenceId, 'cancelled'));
                while ($row = $statement->fetch()) {
                    $this->cancelledRecurrenceRows[$recurrenceId][] = array(
                        'original_begin' => (string)$row['dat_recurrence_original_begin'],
                        'all_day' => (bool)$row['dat_all_day'],
                    );
                }
            }
            $cancelled[$recurrenceId] = $this->cancelledRecurrenceRows[$recurrenceId];
        }

        return $cancelled;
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
