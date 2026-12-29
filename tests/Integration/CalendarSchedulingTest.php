<?php
/**
 * CalDAV scheduling reply tests.
 *
 * The plugin projects Admidio events into read-only calendars. With scheduling responses enabled,
 * the export adds the organizer and the viewer's own attendee line and clients may send an iTIP
 * REPLY to their scheduling outbox to change their own participation.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Integration;

use Admidio\Events\Entity\Event;
use Admidio\Events\Service\EventParticipationService;
use Admidio\Events\ValueObject\Participants;
use Admidio\Infrastructure\Database;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Users\Entity\User;
use AdmidioPlugin\Dav\CalendarBackend;
use AdmidioPlugin\Dav\DavEndpoint;
use AdmidioPlugin\Dav\Tests\Support\DavTestCase;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Server;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Sabre\VObject\Reader;

require_once dirname(__DIR__) . '/Support/DavTestCase.php';

class CalendarSchedulingTest extends DavTestCase
{
    /**
     * Password of the test users that authenticate at the DAV endpoint.
     */
    private const PASSWORD = 'calendar-rsvp-password';

    /**
     * Organizer property of the technical organizer identity in the export.
     */
    private const TECHNICAL_ORGANIZER_LINE = 'ORGANIZER;CN=Admidio Kalender (System);SCHEDULE-AGENT=SERVER:urn:uuid:3c2b1a09-8e7f-4d5c-9b6a-1029384756ab';

    /**
     * Make sure the plugin sync tables exist for the cache invalidation test.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        global $gDb;
        $script = dirname(__DIR__, 2) . '/db_scripts/install.sql';
        foreach (Database::getSqlStatementsFromSqlFile($script) as $statement) {
            $gDb->queryPrepared($statement);
        }
    }

    /**
     * Set profile values of a user as that user.
     *
     * @param array<string,mixed> $org Organization record
     * @param array<string,mixed> $user User fixture
     * @param array<string,string> $values Profile field values
     * @return void
     */
    private function setProfile(array $org, array $user, array $values): void
    {
        $this->withCurrentUser($user['user'], (int)$org['org_id'], true, function () use ($user, $values): void {
            $entity = new User($this->getDatabase(), $GLOBALS['gProfileFields'], (int)$user['usr_id']);
            $entity->saveChangesWithoutRights();
            foreach ($values as $field => $value) {
                $entity->setValue($field, $value);
            }
            $entity->save();
        });
    }

    /**
     * Enable scheduling responses and the event settings the test needs on an organization.
     *
     * @param array<string,mixed> $org Organization record
     * @param bool $schedulingEnabled Whether scheduling responses should be enabled
     * @param int $syncStaleness Minutes for the sync head cache
     * @return void
     */
    private function configureOrganization(array $org, bool $schedulingEnabled = true, int $syncStaleness = 0): void
    {
        $settings = $this->settingsOf((int)$org['org_id']);
        $settings->set('dav_caldav_scheduling_enabled', $schedulingEnabled ? '1' : '0');
        $settings->set('events_may_take_part', '1');
        $settings->set('events_save_cancellations', '1');
        $settings->set('dav_sync_max_staleness_minutes', (string)$syncStaleness);
    }

    /**
     * Create the organization, users, calendar and an event with participation.
     *
     * @param string $shortName Unique organization short name
     * @param bool $schedulingEnabled Whether scheduling responses should be enabled
     * @param int $syncStaleness Minutes for the sync head cache
     * @param int $maxMembers Maximum participant count, 0 for unlimited
     * @return array<string,mixed> Fixture data for the scheduling tests
     */
    private function createSchedulingContext(
        string $shortName,
        bool $schedulingEnabled = true,
        int $syncStaleness = 0,
        int $maxMembers = 0
    ): array {
        $org = $this->createOrganization($shortName);
        $this->configureOrganization($org, $schedulingEnabled, $syncStaleness);

        $admin = $this->createUser($org, $shortName . 'admin', self::PASSWORD);
        $viewer = $this->createUser($org, $shortName . 'viewer', self::PASSWORD);
        $this->setProfile($org, $admin, array('FIRST_NAME' => 'Ada', 'LAST_NAME' => 'Admin', 'EMAIL' => $shortName . '.admin@example.local'));
        $this->setProfile($org, $viewer, array('FIRST_NAME' => 'Vera', 'LAST_NAME' => 'Viewer', 'EMAIL' => $shortName . '.viewer@example.local'));

        $adminRole = $this->createRole($org, 'Event Administrators', array('rol_events' => 1));
        $viewerRole = $this->createRole($org, 'Calendar viewers');
        $eligibleRole = $this->createRole($org, 'Eligible participants');
        $this->getFixture()->assignUserToRole((int)$admin['usr_id'], (int)$adminRole['rol_id']);
        $this->getFixture()->assignUserToRole((int)$viewer['usr_id'], (int)$viewerRole['rol_id']);
        $this->getFixture()->assignUserToRole((int)$viewer['usr_id'], (int)$eligibleRole['rol_id']);
        $admin['user'] = $this->loadUserInOrganization((int)$admin['usr_id'], (int)$org['org_id']);
        $viewer['user'] = $this->loadUserInOrganization((int)$viewer['usr_id'], (int)$org['org_id']);

        $category = $this->createEventCategory($org, 'Calendar', array((int)$viewerRole['rol_id']));
        $eventRole = $this->createEventRole($org, 'Meeting participants');

        $event = $this->withCurrentUser($admin['user'], (int)$org['org_id'], true, function () use ($admin, $category, $eventRole, $maxMembers) {
            $entity = new Event($this->getDatabase());
            $entity->setValue('dat_cat_id', (int)$category['cat_id']);
            $entity->setValue('dat_headline', 'Team meeting');
            $entity->setValue('dat_begin', '2030-02-03 09:00:00');
            $entity->setValue('dat_end', '2030-02-03 10:30:00');
            $entity->setValue('dat_rol_id', (int)$eventRole['rol_id']);
            $entity->setValue('dat_max_members', $maxMembers);
            $entity->save();

            return $entity;
        });
        (new RolesRights($this->getDatabase(), 'event_participation', (int)$event->getValue('dat_id')))
            ->saveRoles(array((int)$eligibleRole['rol_id']));

        return array(
            'org' => $org,
            'admin' => $admin,
            'viewer' => $viewer,
            'adminRole' => $adminRole,
            'viewerRole' => $viewerRole,
            'eligibleRole' => $eligibleRole,
            'category' => $category,
            'event' => $event,
            'eventRole' => $eventRole
        );
    }

    /**
     * Build the DAV server with scheduling responses enabled.
     *
     * @return Server Configured sabre server
     */
    private function createDavServer(): Server
    {
        return DavEndpoint::createServer(array(
            'dav_carddav_enabled' => false,
            'dav_caldav_enabled' => true,
            'dav_caldav_scheduling_enabled' => true,
            'dav_browser_enabled' => false
        ), '/dav/');
    }

    /**
     * Send a DAV request with HTTP basic authentication through the server.
     *
     * @param Server $server Configured sabre server
     * @param string $method HTTP method
     * @param string $path Path below /dav/
     * @param array<string,mixed> $user User fixture with login and password
     * @param string $body Request body
     * @param string $contentType Request content type
     * @param array<string,string> $headers Additional request headers
     * @return Response Sabre response
     */
    private function sendAuthenticatedRequest(
        Server $server,
        string $method,
        string $path,
        array $user,
        string $body = '',
        string $contentType = 'text/calendar; charset=utf-8',
        array $headers = array()
    ): Response {
        $request = new Request($method, '/dav/' . ltrim($path, '/'));
        $request->setBaseUrl('/dav/');
        $request->setHeader('Authorization', 'Basic ' . base64_encode((string)$user['usr_login_name'] . ':' . self::PASSWORD));
        foreach ($headers as $headerName => $headerValue) {
            $request->setHeader($headerName, $headerValue);
        }
        if ($body !== '') {
            $request->setHeader('Content-Type', $contentType);
            $request->setBody($body);
        }
        $response = new Response();
        $server->httpRequest = $request;
        $server->httpResponse = $response;
        $server->invokeMethod($request, $response, false);

        return $response;
    }

    /**
     * Build an iTIP REPLY message for one user and event.
     *
     * @param Event $event Event of the reply
     * @param string $attendeeAddress Attendee calendar user address
     * @param string $partstat Participation status
     * @param string $organizerAddress Organizer calendar user address
     * @return string iCalendar document
     */
    private function createReply(Event $event, string $attendeeAddress, string $partstat, string $organizerAddress): string
    {
        return "BEGIN:VCALENDAR\r\n"
            . "VERSION:2.0\r\n"
            . "PRODID:-//Admidio//DAV test//EN\r\n"
            . "METHOD:REPLY\r\n"
            . "BEGIN:VEVENT\r\n"
            . "UID:" . $event->getValue('dat_uuid', 'database') . "\r\n"
            . "DTSTAMP:20260101T000000Z\r\n"
            . "SEQUENCE:0\r\n"
            . "ORGANIZER:" . $organizerAddress . "\r\n"
            . "ATTENDEE;PARTSTAT=" . $partstat . ":" . $attendeeAddress . "\r\n"
            . "END:VEVENT\r\n"
            . "END:VCALENDAR\r\n";
    }

    /**
     * Read one calendar object as the current user.
     *
     * @param array<string,mixed> $context Scheduling context of the test
     * @param array<string,mixed> $viewer Viewer fixture
     * @return array<string,mixed> Calendar object data
     */
    private function readCalendarObject(array $context, array $viewer): array
    {
        return $this->withCurrentUser($viewer['user'], (int)$context['org']['org_id'], true, function () use ($context) {
            $backend = new CalendarBackend();
            $object = $backend->getCalendarObject(
                $context['category']['cat_uuid'],
                $context['event']->getValue('dat_uuid') . '.ics'
            );
            $this->assertIsArray($object);

            return $object;
        });
    }

    /**
     * Return the request-status value of a schedule-response document.
     *
     * @param string $xml Response body
     * @return string Request status
     */
    private function readRequestStatus(string $xml): string
    {
        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($xml));
        $nodes = $document->getElementsByTagNameNS('urn:ietf:params:xml:ns:caldav', 'request-status');
        $this->assertGreaterThan(0, $nodes->length);

        return trim($nodes->item(0)->textContent);
    }

    /**
     * Fold the line endings and continuation lines of iCalendar data for assertions.
     *
     * @param string $data iCalendar document
     * @return string Unfolded document
     */
    private function unfold(string $data): string
    {
        return str_replace(array("\r\n ", "\r\n\t", "\n ", "\n\t"), '', $data);
    }

    /**
     * Load the event of a scheduling context in the context's organization.
     *
     * @param array<string,mixed> $context Scheduling context
     * @return Event Event entity
     */
    private function loadEvent(array $context): Event
    {
        return $this->withOrganization((int)$context['org']['org_id'], function () use ($context) {
            return new Event($this->getDatabase(), (int)$context['event']->getValue('dat_id'));
        });
    }

    /**
     * Test that the export carries the organizer and own attendee line only when enabled.
     *
     * @testdox Scheduling export contains the organizer and the viewer's own attendee status
     */
    public function testExportContainsOwnSchedulingProperties(): void
    {
        $context = $this->createSchedulingContext('davsched1');

        $enabled = $this->readCalendarObject($context, $context['viewer']);
        $enabledData = $this->unfold($enabled['calendardata']);
        $this->assertStringContainsString(self::TECHNICAL_ORGANIZER_LINE, $enabledData);
        $this->assertStringContainsString(
            'ATTENDEE;CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=TRUE;CN=Vera Viewer;SCHEDULE-AGENT=SERVER:mailto:davsched1.viewer@example.local',
            $enabledData
        );
        $this->assertSame(1, substr_count($enabledData, 'ATTENDEE;'));

        $this->configureOrganization($context['org'], false);
        $disabled = $this->readCalendarObject($context, $context['viewer']);
        $disabledData = $this->unfold($disabled['calendardata']);
        $this->assertStringNotContainsString('ATTENDEE', $disabledData);
        $this->assertStringNotContainsString('ORGANIZER', $disabledData);
    }

    /**
     * Test that a viewer who may view the participant list in the web UI also sees the other
     * invitees of the event in the export.
     *
     * @testdox An authorized viewer sees the other invitees of an event
     */
    public function testExportListsOtherInvitees(): void
    {
        $context = $this->createSchedulingContext('davsched9');
        $other = $this->createUser($context['org'], 'davsched9other');
        $this->setProfile($context['org'], $other, array('FIRST_NAME' => 'Otto', 'LAST_NAME' => 'Other', 'EMAIL' => 'davsched9.other@example.local'));
        $this->getFixture()->assignUserToRole((int)$other['usr_id'], (int)$context['eligibleRole']['rol_id']);
        $this->getFixture()->assignUserToRole((int)$other['usr_id'], (int)$context['eventRole']['rol_id']);
        // the viewer participates in the event and may therefore view the participant list
        $this->getFixture()->assignUserToRole((int)$context['viewer']['usr_id'], (int)$context['eventRole']['rol_id']);
        $this->withCurrentUser($context['admin']['user'], (int)$context['org']['org_id'], true, function () use ($context, $other): void {
            foreach (array((int)$other['usr_id'], (int)$context['viewer']['usr_id']) as $userId) {
                $member = new \Admidio\Roles\Entity\Membership($this->getDatabase());
                $member->readDataByRoleAndUser((int)$context['eventRole']['rol_id'], $userId);
                $member->setValue('mem_approved', Participants::STATE_ATTENDING);
                $member->save();
            }
        });

        $object = $this->readCalendarObject($context, $context['viewer']);
        $data = $this->unfold($object['calendardata']);
        $this->assertSame(2, substr_count($data, 'ATTENDEE;'));
        $this->assertStringContainsString('CN=Otto Other', $data);
        $this->assertStringContainsString('ATTENDEE;CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=ACCEPTED;CN=Otto Other;SCHEDULE-AGENT=SERVER:urn:uuid:' . $other['usr_uuid'], $data);
        $this->assertStringContainsString('CN=Vera Viewer', $data);
        $this->assertStringNotContainsString('davsched9.other@example.local', $data);
    }

    /**
     * Test that viewers who may not view the participant list in the web UI only get their own
     * attendee line, and that the per-event participant list setting is respected.
     *
     * @testdox The participant list is only exported to viewers who may view it in the web UI
     */
    public function testParticipantListIsOnlyExportedToAuthorizedViewers(): void
    {
        $context = $this->createSchedulingContext('davsched13');
        $other = $this->createUser($context['org'], 'davsched13other');
        $this->setProfile($context['org'], $other, array('FIRST_NAME' => 'Otto', 'LAST_NAME' => 'Other', 'EMAIL' => 'davsched13.other@example.local'));
        $this->getFixture()->assignUserToRole((int)$other['usr_id'], (int)$context['eventRole']['rol_id']);
        $this->withCurrentUser($context['admin']['user'], (int)$context['org']['org_id'], true, function () use ($context, $other): void {
            $member = new \Admidio\Roles\Entity\Membership($this->getDatabase());
            $member->readDataByRoleAndUser((int)$context['eventRole']['rol_id'], (int)$other['usr_id']);
            $member->setValue('mem_approved', Participants::STATE_ATTENDING);
            $member->save();
        });

        // an eligible viewer without the right to view the list gets no other participants
        $object = $this->readCalendarObject($context, $context['viewer']);
        $data = $this->unfold($object['calendardata']);
        $this->assertSame(1, substr_count($data, 'ATTENDEE;'));
        $this->assertStringContainsString('CN=Vera Viewer', $data);
        $this->assertStringNotContainsString('CN=Otto Other', $data);
        $this->assertStringNotContainsString('urn:uuid:' . $other['usr_uuid'], $data);

        // a participant also sees no other participants while the event does not allow the list
        $this->getFixture()->assignUserToRole((int)$context['viewer']['usr_id'], (int)$context['eventRole']['rol_id']);
        $this->withCurrentUser($context['admin']['user'], (int)$context['org']['org_id'], true, function () use ($context): void {
            $role = new \Admidio\Roles\Entity\Role($this->getDatabase(), (int)$context['eventRole']['rol_id']);
            $role->setValue('rol_view_memberships', \Admidio\Roles\Entity\Role::VIEW_LEADERS);
            $role->save();
        });

        // reload the viewer, the user object caches the computed role rights of the first read
        $context['viewer']['user'] = $this->loadUserInOrganization((int)$context['viewer']['usr_id'], (int)$context['org']['org_id']);
        $object = $this->readCalendarObject($context, $context['viewer']);
        $data = $this->unfold($object['calendardata']);
        $this->assertSame(1, substr_count($data, 'ATTENDEE;'));
        $this->assertStringContainsString('CN=Vera Viewer', $data);
        $this->assertStringNotContainsString('CN=Otto Other', $data);

        // with the per-event participant list enabled, participants see the other invitees
        $this->withCurrentUser($context['admin']['user'], (int)$context['org']['org_id'], true, function () use ($context): void {
            $role = new \Admidio\Roles\Entity\Role($this->getDatabase(), (int)$context['eventRole']['rol_id']);
            $role->setValue('rol_view_memberships', \Admidio\Roles\Entity\Role::VIEW_ROLE_MEMBERS);
            $role->save();
        });

        // reload the viewer, the user object caches the computed role rights of the first read
        $context['viewer']['user'] = $this->loadUserInOrganization((int)$context['viewer']['usr_id'], (int)$context['org']['org_id']);
        $object = $this->readCalendarObject($context, $context['viewer']);
        $data = $this->unfold($object['calendardata']);
        $this->assertSame(2, substr_count($data, 'ATTENDEE;'));
        $this->assertStringContainsString('CN=Otto Other', $data);
    }

    /**
     * Test that the technical organizer is exported for every viewer and that the attendees
     * only contain real participants.
     *
     * @testdox The technical organizer is exported and attendees only contain real participants
     */
    public function testTechnicalOrganizerIsExported(): void
    {
        $context = $this->createSchedulingContext('davsched11');
        $this->getFixture()->assignUserToRolePeriod(
            (int)$context['admin']['usr_id'],
            (int)$context['eventRole']['rol_id'],
            DATE_NOW,
            DATE_MAX,
            true
        );
        // the viewer participates so the participant list with the leader is visible
        $this->getFixture()->assignUserToRole((int)$context['viewer']['usr_id'], (int)$context['eventRole']['rol_id']);

        // other viewers see the opaque account UUID of the participant in the attendee line
        $object = $this->readCalendarObject($context, $context['viewer']);
        $data = $this->unfold($object['calendardata']);
        $this->assertStringContainsString(self::TECHNICAL_ORGANIZER_LINE, $data);
        $this->assertStringContainsString(
            'ATTENDEE;CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;CN=Ada Admin;SCHEDULE-AGENT=SERVER:urn:uuid:' . $context['admin']['usr_uuid'],
            $data
        );
        $this->assertStringNotContainsString('mailto:davsched11.admin@example.local', $data);
        $this->assertSame(1, substr_count($data, '3c2b1a09-8e7f-4d5c-9b6a-1029384756ab'));
        $this->assertSame(2, substr_count($data, 'ATTENDEE;'));

        // the leader sees their own profile email in the attendee line
        $object = $this->readCalendarObject($context, $context['admin']);
        $data = $this->unfold($object['calendardata']);
        $this->assertStringContainsString(self::TECHNICAL_ORGANIZER_LINE, $data);
        $this->assertStringContainsString(
            'ATTENDEE;CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=TRUE;CN=Ada Admin;SCHEDULE-AGENT=SERVER:mailto:davsched11.admin@example.local',
            $data
        );
        $this->assertSame(2, substr_count($data, 'ATTENDEE;'));
    }

    /**
     * Test that the technical organizer is exported when several active leaders exist and that
     * every leader is listed as a regular attendee.
     *
     * @testdox The technical organizer is exported among several leaders and leaders are attendees
     */
    public function testTechnicalOrganizerIgnoresLeaders(): void
    {
        $context = $this->createSchedulingContext('davsched12');
        $other = $this->createUser($context['org'], 'davsched12other');
        $this->setProfile($context['org'], $other, array('FIRST_NAME' => 'Otto', 'LAST_NAME' => 'Other', 'EMAIL' => 'davsched12.other@example.local'));
        $this->getFixture()->assignUserToRolePeriod(
            (int)$context['admin']['usr_id'],
            (int)$context['eventRole']['rol_id'],
            DATE_NOW,
            DATE_MAX,
            true
        );
        $this->getFixture()->assignUserToRolePeriod(
            (int)$other['usr_id'],
            (int)$context['eventRole']['rol_id'],
            DATE_NOW,
            DATE_MAX,
            true
        );
        // the viewer participates so the participant list with both leaders is visible
        $this->getFixture()->assignUserToRole((int)$context['viewer']['usr_id'], (int)$context['eventRole']['rol_id']);

        $object = $this->readCalendarObject($context, $context['viewer']);
        $data = $this->unfold($object['calendardata']);
        $this->assertStringContainsString(self::TECHNICAL_ORGANIZER_LINE, $data);
        $this->assertStringContainsString('CN=Otto Other', $data);
        $this->assertStringNotContainsString('ORGANIZER;CN=Ada Admin', $data);
        $this->assertStringNotContainsString('ORGANIZER;CN=Otto Other', $data);
        $this->assertSame(3, substr_count($data, 'ATTENDEE;'));
    }

    /**
     * Test that the technical organizer is exported for an event without an active leader and
     * whose creator does not participate.
     *
     * @testdox The technical organizer is exported for an event without a leader or creator participation
     */
    public function testTechnicalOrganizerWithoutLeader(): void
    {
        $context = $this->createSchedulingContext('davsched10');
        $this->setProfile($context['org'], $context['admin'], array('EMAIL' => 'davsched10.admin@example.local', 'FIRST_NAME' => 'Ada', 'LAST_NAME' => 'Admin'));

        $object = $this->readCalendarObject($context, $context['viewer']);
        $data = $this->unfold($object['calendardata']);
        $this->assertStringContainsString(self::TECHNICAL_ORGANIZER_LINE, $data);
        $this->assertSame(1, substr_count($data, 'ATTENDEE;'));
    }

    /**
     * Test that an iTIP reply updates state, ETag and the exported attendee line.
     *
     * @testdox Scheduling replies change the participation and the exported status
     */
    public function testOutboxReplyUpdatesParticipationAndExport(): void
    {
        $context = $this->createSchedulingContext('davsched2');
        $before = $this->readCalendarObject($context, $context['viewer']);
        $organizer = 'mailto:davsched2.admin@example.local';
        $attendee = 'mailto:davsched2.viewer@example.local';
        $event = $this->loadEvent($context);
        $participationService = new EventParticipationService($this->getDatabase());

        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $organizer, $attendee, $event, $participationService) {
            $server = $this->createDavServer();
            $response = $this->sendAuthenticatedRequest(
                $server,
                'POST',
                'calendars/' . $context['viewer']['usr_login_name'] . '/outbox/',
                $context['viewer'],
                $this->createReply($event, $attendee, 'ACCEPTED', $organizer)
            );

            $this->assertSame(200, $response->getStatus());
            $this->assertStringStartsWith('2.0;', $this->readRequestStatus($response->getBody()));
            $this->assertSame(
                Participants::STATE_ATTENDING,
                $participationService->getActiveState($event, $context['viewer']['user'])
            );
        });

        $accepted = $this->readCalendarObject($context, $context['viewer']);
        $this->assertNotSame($before['etag'], $accepted['etag']);
        $this->assertStringContainsString('PARTSTAT=ACCEPTED', $this->unfold($accepted['calendardata']));
        $this->assertStringNotContainsString('PARTSTAT=NEEDS-ACTION', $this->unfold($accepted['calendardata']));
        $this->assertStringNotContainsString('RSVP=TRUE', $this->unfold($accepted['calendardata']));

        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $organizer, $attendee, $event, $participationService) {
            $response = $this->sendAuthenticatedRequest(
                $this->createDavServer(),
                'POST',
                'calendars/' . $context['viewer']['usr_login_name'] . '/outbox/',
                $context['viewer'],
                $this->createReply($event, $attendee, 'TENTATIVE', $organizer)
            );
            $this->assertSame(200, $response->getStatus());
            $this->assertStringStartsWith('2.0;', $this->readRequestStatus($response->getBody()));
            $this->assertSame(
                Participants::STATE_TENTATIVE,
                $participationService->getActiveState($event, $context['viewer']['user'])
            );
        });
        $tentative = $this->readCalendarObject($context, $context['viewer']);
        $this->assertStringContainsString('PARTSTAT=TENTATIVE', $this->unfold($tentative['calendardata']));

        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $organizer, $attendee, $event, $participationService) {
            $response = $this->sendAuthenticatedRequest(
                $this->createDavServer(),
                'POST',
                'calendars/' . $context['viewer']['usr_login_name'] . '/outbox/',
                $context['viewer'],
                $this->createReply($event, $attendee, 'DECLINED', $organizer)
            );
            $this->assertSame(200, $response->getStatus());
            $this->assertStringStartsWith('2.0;', $this->readRequestStatus($response->getBody()));
            $this->assertSame(
                Participants::STATE_REFUSED,
                $participationService->getActiveState($event, $context['viewer']['user'])
            );
        });
        $declined = $this->readCalendarObject($context, $context['viewer']);
        $this->assertStringContainsString('PARTSTAT=DECLINED', $this->unfold($declined['calendardata']));
    }

    /**
     * Test that a client can answer through an implicit scheduling update of its calendar object.
     *
     * @testdox A PUT with a changed own PARTSTAT updates the participation
     */
    public function testImplicitSchedulingPutUpdatesParticipation(): void
    {
        $context = $this->createSchedulingContext('davsched7');
        $before = $this->readCalendarObject($context, $context['viewer']);
        $event = $this->loadEvent($context);
        $participationService = new EventParticipationService($this->getDatabase());

        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $before, $event, $participationService) {
            $vObject = Reader::read($before['calendardata']);
            foreach ($vObject->getComponents() as $component) {
                if ($component->name !== 'VEVENT') {
                    continue;
                }
                foreach ($component->SELECT('ATTENDEE') as $attendee) {
                    if (str_contains((string)$attendee->getValue(), 'viewer@example.local')) {
                        $attendee['PARTSTAT'] = 'ACCEPTED';
                    }
                }
            }
            $body = $vObject->serialize();
            $vObject->destroy();

            $response = $this->sendAuthenticatedRequest(
                $this->createDavServer(),
                'PUT',
                'calendars/' . $context['viewer']['usr_login_name'] . '/' . $context['category']['cat_uuid']
                    . '/' . $event->getValue('dat_uuid', 'database') . '.ics',
                $context['viewer'],
                $body
            );

            $this->assertSame(204, $response->getStatus());
            $this->assertNotSame('', (string)$response->getHeader('ETag'));
            $this->assertSame(
                Participants::STATE_ATTENDING,
                $participationService->getActiveState($event, $context['viewer']['user'])
            );
        });

        $after = $this->readCalendarObject($context, $context['viewer']);
        $this->assertNotSame($before['etag'], $after['etag']);
        $this->assertStringContainsString('PARTSTAT=ACCEPTED', $this->unfold($after['calendardata']));
    }

    /**
     * Test that a PUT changing event data without a participation response is refused.
     *
     * @testdox A PUT that only edits event fields is refused
     */
    public function testPutWithoutParticipationChangeIsRefused(): void
    {
        $context = $this->createSchedulingContext('davsched8');
        $before = $this->readCalendarObject($context, $context['viewer']);
        $event = $this->loadEvent($context);

        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $before, $event) {
            $vObject = Reader::read($before['calendardata']);
            foreach ($vObject->getComponents() as $component) {
                if ($component->name === 'VEVENT') {
                    $component->SUMMARY = 'Changed from client';
                }
            }
            $body = $vObject->serialize();
            $vObject->destroy();

            try {
                $this->sendAuthenticatedRequest(
                    $this->createDavServer(),
                    'PUT',
                    'calendars/' . $context['viewer']['usr_login_name'] . '/' . $context['category']['cat_uuid']
                        . '/' . $event->getValue('dat_uuid', 'database') . '.ics',
                    $context['viewer'],
                    $body
                );
                $this->fail('A non-participation PUT must be refused.');
            } catch (Forbidden $exception) {
                $this->assertStringContainsString('participation response', $exception->getMessage());
            }
        });

        $this->assertSame('Team meeting', (string)$this->loadEvent($context)->getValue('dat_headline'));
        $this->assertNull(
            (new EventParticipationService($this->getDatabase()))
                ->getActiveState($event, $context['viewer']['user'])
        );
    }

    /**
     * Test that the participant limit is enforced for a reply.
     *
     * @testdox A scheduling reply is rejected when the event is full
     */
    public function testOutboxReplyRespectsParticipantLimit(): void
    {
        $context = $this->createSchedulingContext('davsched3', true, 0, 1);
        $other = $this->createUser($context['org'], 'davsched3other');
        $this->getFixture()->assignUserToRole((int)$other['usr_id'], (int)$context['eligibleRole']['rol_id']);
        $this->getFixture()->assignUserToRole((int)$other['usr_id'], (int)$context['eventRole']['rol_id']);
        $this->withCurrentUser($context['admin']['user'], (int)$context['org']['org_id'], true, function () use ($context, $other): void {
            $member = new \Admidio\Roles\Entity\Membership($this->getDatabase());
            $member->readDataByRoleAndUser((int)$context['eventRole']['rol_id'], (int)$other['usr_id']);
            $member->setValue('mem_approved', Participants::STATE_ATTENDING);
            $member->save();
        });

        $event = $this->loadEvent($context);
        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $event) {
            $response = $this->sendAuthenticatedRequest(
                $this->createDavServer(),
                'POST',
                'calendars/' . $context['viewer']['usr_login_name'] . '/outbox/',
                $context['viewer'],
                $this->createReply(
                    $event,
                    'mailto:davsched3.viewer@example.local',
                    'ACCEPTED',
                    'mailto:davsched3.admin@example.local'
                )
            );
            $this->assertSame(200, $response->getStatus());
            $deniedStatus = $this->readRequestStatus($response->getBody());
            $this->assertStringStartsWith('3.5;', $deniedStatus);
        });

        $this->assertNull(
            (new EventParticipationService($this->getDatabase()))
                ->getActiveState($event, $context['viewer']['user'])
        );
    }

    /**
     * Test that a user cannot reply through another principal's outbox.
     *
     * @testdox A scheduling reply to a foreign outbox is refused
     */
    public function testOutboxReplyRejectsForeignOutbox(): void
    {
        $context = $this->createSchedulingContext('davsched4');
        $event = $this->loadEvent($context);

        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $event) {
            try {
                $this->sendAuthenticatedRequest(
                    $this->createDavServer(),
                    'POST',
                    'calendars/' . $context['admin']['usr_login_name'] . '/outbox/',
                    $context['viewer'],
                    $this->createReply(
                        $event,
                        'mailto:davsched4.viewer@example.local',
                        'ACCEPTED',
                        'mailto:davsched4.admin@example.local'
                    )
                );
                $this->fail('A reply to a foreign outbox must be refused.');
            } catch (Forbidden $exception) {
                $this->assertStringContainsString('authenticated user', $exception->getMessage());
            }
        });

        $this->assertNull(
            (new EventParticipationService($this->getDatabase()))
                ->getActiveState($event, $context['viewer']['user'])
        );
    }

    /**
     * Test that a reply invalidates the cached sync head of the user.
     *
     * @testdox A scheduling reply invalidates the cached sync token
     */
    public function testOutboxReplyInvalidatesCachedSyncToken(): void
    {
        $context = $this->createSchedulingContext('davsched5', true, 60);
        $event = $this->loadEvent($context);

        $tokenBefore = $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context) {
            return (new CalendarBackend())->getSyncTokenForCalendar($context['category']['cat_uuid']);
        });
        $this->assertNotNull($tokenBefore);

        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $event) {
            $response = $this->sendAuthenticatedRequest(
                $this->createDavServer(),
                'POST',
                'calendars/' . $context['viewer']['usr_login_name'] . '/outbox/',
                $context['viewer'],
                $this->createReply(
                    $event,
                    'mailto:davsched5.viewer@example.local',
                    'ACCEPTED',
                    'mailto:davsched5.admin@example.local'
                )
            );
            $this->assertSame(200, $response->getStatus());
            $this->assertStringStartsWith('2.0;', $this->readRequestStatus($response->getBody()));
        });

        $tokenAfter = $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context) {
            return (new CalendarBackend())->getSyncTokenForCalendar($context['category']['cat_uuid']);
        });
        $this->assertNotNull($tokenAfter);
        $this->assertNotSame($tokenBefore, $tokenAfter);
    }

    /**
     * Test that the calendar collection carries the narrow write-content privilege while
     * scheduling responses are enabled and that calendar objects restrict it to events with
     * participation data, so writes to plain event objects are refused.
     *
     * @testdox The write-content privilege is restricted to calendar objects with participation data
     */
    public function testCalendarAdvertisesWriteContentPrivilegeOnlyOnParticipationObjects(): void
    {
        $context = $this->createSchedulingContext('davsched7');
        $body = '<?xml version="1.0"?>'
            . '<d:propfind xmlns:d="DAV:"><d:prop><d:current-user-privilege-set/></d:prop></d:propfind>';
        $calendarPath = 'calendars/' . $context['viewer']['usr_login_name'] . '/' . $context['category']['cat_uuid'] . '/';
        $eventPath = $calendarPath . $context['event']->getValue('dat_uuid') . '.ics';

        // a plain event without participation data stays read-only
        $plainEvent = $this->withCurrentUser($context['admin']['user'], (int)$context['org']['org_id'], true, function () use ($context) {
            $event = new Event($this->getDatabase());
            $event->setValue('dat_cat_id', (int)$context['category']['cat_id']);
            $event->setValue('dat_headline', 'Plain event');
            $event->setValue('dat_begin', '2030-02-05 09:00:00');
            $event->setValue('dat_end', '2030-02-05 10:00:00');
            $event->save();

            return $event;
        });
        $plainEventPath = $calendarPath . $plainEvent->getValue('dat_uuid') . '.ics';

        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $calendarPath, $eventPath, $plainEventPath, $body) {
            $headers = array('Depth' => '0');

            $response = $this->sendAuthenticatedRequest(
                $this->createDavServer(),
                'PROPFIND',
                $calendarPath,
                $context['viewer'],
                $body,
                'application/xml; charset=utf-8',
                $headers
            );
            $this->assertSame(207, $response->getStatus());
            $this->assertStringContainsString('<d:write-content/>', $response->getBody());
            $this->assertStringNotContainsString('<d:write/>', $response->getBody());

            $response = $this->sendAuthenticatedRequest(
                $this->createDavServer(),
                'PROPFIND',
                $eventPath,
                $context['viewer'],
                $body,
                'application/xml; charset=utf-8',
                $headers
            );
            $this->assertSame(207, $response->getStatus());
            $xml = $response->getBody();
            $this->assertStringContainsString('<d:write-content/>', $xml);
            $this->assertStringNotContainsString('<d:write/>', $xml);

            $response = $this->sendAuthenticatedRequest(
                $this->createDavServer(),
                'PROPFIND',
                $plainEventPath,
                $context['viewer'],
                $body,
                'application/xml; charset=utf-8',
                $headers
            );
            $this->assertSame(207, $response->getStatus());
            $xml = $response->getBody();
            $this->assertStringNotContainsString('<d:write-content/>', $xml);
            $this->assertStringNotContainsString('<d:write/>', $xml);
        });

        // the privilege is gone when scheduling responses are disabled
        $this->configureOrganization($context['org'], false);
        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $eventPath, $body) {
            $response = $this->sendAuthenticatedRequest(
                $this->createDavServer(),
                'PROPFIND',
                $eventPath,
                $context['viewer'],
                $body,
                'application/xml; charset=utf-8',
                array('Depth' => '0')
            );
            $this->assertSame(207, $response->getStatus());
            $this->assertStringNotContainsString('<d:write-content/>', $response->getBody());
        });
    }

    /**
     * Test that a principal advertises scheduling and calendar user addresses.
     *
     * @testdox The principal advertises scheduling outbox, inbox and calendar user address
     */
    public function testPrincipalAdvertisesSchedulingProperties(): void
    {
        $context = $this->createSchedulingContext('davsched6');
        $body = '<?xml version="1.0"?>'
            . '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:prop><c:schedule-outbox-URL/><c:schedule-inbox-URL/><c:calendar-user-address-set/></d:prop>'
            . '</d:propfind>';

        $this->withCurrentUser($context['viewer']['user'], (int)$context['org']['org_id'], true, function () use ($context, $body) {
            $response = $this->sendAuthenticatedRequest(
                $this->createDavServer(),
                'PROPFIND',
                'principals/' . $context['viewer']['usr_login_name'] . '/',
                $context['viewer'],
                $body,
                'application/xml; charset=utf-8'
            );

            $this->assertSame(207, $response->getStatus());
            $xml = $response->getBody();
            $this->assertStringContainsString('/calendars/' . $context['viewer']['usr_login_name'] . '/outbox/', $xml);
            $this->assertStringContainsString('/calendars/' . $context['viewer']['usr_login_name'] . '/inbox/', $xml);
            $this->assertStringContainsString('mailto:davsched6.viewer@example.local', $xml);
        });
    }
}
