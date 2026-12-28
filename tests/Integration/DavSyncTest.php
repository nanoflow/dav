<?php
/**
 * RFC 6578 collection sync tests for the DAV backends.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Integration;

use Admidio\Events\Entity\Event;
use Admidio\Events\Service\EventSaveService;
use Admidio\Events\Service\EventService;
use Admidio\Infrastructure\Database;
use Admidio\Roles\Entity\Role;
use Admidio\Users\Entity\User;
use AdmidioPlugin\Dav\AddressBookRoot;
use AdmidioPlugin\Dav\CalendarBackend;
use AdmidioPlugin\Dav\CalendarNode;
use AdmidioPlugin\Dav\CalendarRoot;
use AdmidioPlugin\Dav\CarddavBackend;
use AdmidioPlugin\Dav\PrincipalBackend;
use AdmidioPlugin\Dav\SyncState;
use AdmidioPlugin\Dav\Tests\Support\DavTestCase;
use Sabre\CalDAV\Plugin as CalDAVPlugin;
use Sabre\CalDAV\Principal\Collection as PrincipalCollection;
use Sabre\CardDAV\Plugin as CardDAVPlugin;
use Sabre\DAV\Exception\InvalidSyncToken;
use Sabre\DAV\Server;
use Sabre\DAV\Sync\Plugin as SyncPlugin;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;

require_once dirname(__DIR__) . '/Support/DavTestCase.php';
require_once dirname(__DIR__, 2) . '/src/SyncState.php';
require_once dirname(__DIR__, 2) . '/src/CalendarNode.php';

class DavSyncTest extends DavTestCase
{
    /**
     * Install the plugin's sync table into the test database once.
     * @return void
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        global $gDb;
        $gDb->queryPrepared('DROP TABLE IF EXISTS ' . TABLE_PREFIX . '_plugin_dav_sync_cache', array(), false);
        $gDb->queryPrepared('DROP TABLE IF EXISTS ' . TABLE_PREFIX . '_plugin_dav_sync', array(), false);
        $script = dirname(__DIR__, 2) . '/db_scripts/install.sql';
        foreach (Database::getSqlStatementsFromSqlFile($script) as $statement) {
            $gDb->queryPrepared($statement);
        }
    }

    /**
     * Create an event context with an administrator and a viewer who may see the calendar.
     *
     * @param string $shortName Unique organization short name
     * @param string $categoryName Name of the event category
     * @return array{org: array<string,mixed>, category: array<string,mixed>, admin: array<string,mixed>, viewer: array<string,mixed>}
     */
    private function createCalendarContext(string $shortName, string $categoryName = 'Calendar'): array
    {
        $org = $this->createOrganization($shortName);
        $admin = $this->createUser($org, $shortName . 'admin');
        $viewer = $this->createUser($org, $shortName . 'viewer');
        $adminRole = $this->createRole($org, 'Event Administrators', array('rol_events' => 1));
        $viewerRole = $this->createRole($org, 'Calendar viewers');
        $this->getFixture()->assignUserToRole((int)$admin['usr_id'], (int)$adminRole['rol_id']);
        $this->getFixture()->assignUserToRole((int)$viewer['usr_id'], (int)$viewerRole['rol_id']);
        $category = $this->createEventCategory($org, $categoryName, array((int)$viewerRole['rol_id']));

        return array('org' => $org, 'category' => $category, 'admin' => $admin, 'viewer' => $viewer);
    }

    /**
     * Rename an event as the event administrator.
     *
     * @param array<string,mixed> $org Organization record
     * @param array<string,mixed> $admin Administrator fixture
     * @param Event $event Event entity of the test fixture
     * @param string $headline New event headline
     * @return void
     */
    private function renameEvent(array $org, array $admin, Event $event, string $headline): void
    {
        $this->withCurrentUser($admin['user'], (int)$org['org_id'], true, function () use ($event, $headline): void {
            $entity = new Event($this->getDatabase(), (int)$event->getValue('dat_id'));
            $entity->saveChangesWithoutRights();
            $entity->setValue('dat_headline', $headline);
            $entity->save();
        });
    }

    /**
     * Build base event form values for EventSaveService.
     *
     * @param array<string,mixed> $category Event category fixture
     * @param array<string,mixed> $overrides Values that replace or extend the defaults
     * @return array<string,mixed> Form values for EventSaveService
     */
    private function eventValues(array $category, array $overrides = array()): array
    {
        return array_merge(array(
            'dat_headline' => 'Meeting',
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
     * Build the event form values of a finite daily series.
     *
     * @param array<string,mixed> $category Event category fixture
     * @param int $count Number of occurrences
     * @return array<string,mixed> Form values for EventSaveService
     */
    private function dailySeriesValues(array $category, int $count): array
    {
        return array_merge($this->eventValues($category, array('dat_headline' => 'Recurring meeting')), array(
            'event_recurrence_frequency' => 'daily',
            'event_recurrence_interval' => 1,
            'event_recurrence_end_type' => 'count',
            'event_recurrence_count' => $count,
        ));
    }

    /**
     * Build a sabre server with the same plugin nodes and sync plugin as the DAV endpoint.
     *
     * @return Server Configured sabre server
     */
    private function createDavServer(): Server
    {
        $principalBackend = new PrincipalBackend();
        $calendarBackend = new CalendarBackend();
        $carddavBackend = new CarddavBackend();

        $server = new Server(array(
            new PrincipalCollection($principalBackend),
            new CalendarRoot($principalBackend, $calendarBackend),
            new AddressBookRoot($principalBackend, $carddavBackend),
        ));
        $server->setBaseUri('/dav/');
        $server->addPlugin(new SyncPlugin());
        $server->addPlugin(new CalDAVPlugin());
        $server->addPlugin(new CardDAVPlugin());

        return $server;
    }

    /**
     * Send one DAV request through a fresh sabre server instance.
     *
     * @param string $method HTTP method
     * @param string $path Request URL below the /dav/ base URI
     * @param string $body Request body
     * @param string $depth Depth header value
     * @return Response Sabre response object
     */
    private function sendDavRequest(string $method, string $path, string $body = '', string $depth = '0'): Response
    {
        $server = $this->createDavServer();
        $request = new Request($method, '/dav/' . ltrim($path, '/'));
        $request->setBaseUrl('/dav/');
        $request->setHeader('Depth', $depth);
        if ($body !== '') {
            $request->setHeader('Content-Type', 'application/xml; charset=utf-8');
            $request->setBody($body);
        }
        $response = new Response();
        $server->httpRequest = $request;
        $server->httpResponse = $response;
        $server->invokeMethod($request, $response, false);

        return $response;
    }

    /**
     * Read the text of the first XML element with the given namespace and local name.
     *
     * @param string $xml XML document
     * @param string $namespace XML namespace
     * @param string $localName Local element name
     * @return string|null Element text, or null if the element is absent
     */
    private function readXmlElement(string $xml, string $namespace, string $localName): ?string
    {
        $document = new \DOMDocument();
        $document->loadXML($xml);
        $nodes = $document->getElementsByTagNameNS($namespace, $localName);

        return $nodes->length > 0 ? $nodes->item(0)->textContent : null;
    }

    /**
     * Build a sync-collection REPORT body.
     *
     * @param string|null $syncToken Full sync token URL, or null for an initial sync
     * @param int $limit Optional limit, or 0 for no limit
     * @return string XML request body
     */
    private function syncCollectionBody(?string $syncToken, int $limit = 0): string
    {
        $tokenXml = $syncToken === null
            ? '<d:sync-token/>'
            : '<d:sync-token>' . htmlspecialchars($syncToken, ENT_XML1) . '</d:sync-token>';
        $limitXml = $limit > 0
            ? '<d:limit><d:nresults>' . $limit . '</d:nresults></d:limit>'
            : '';
        $props = '<d:getetag/>';

        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<d:sync-collection xmlns:d="DAV:">'
            . $tokenXml
            . '<d:sync-level>1</d:sync-level>'
            . $limitXml
            . '<d:prop>' . $props . '</d:prop>'
            . '</d:sync-collection>';
    }

    /**
     * Test full calendar sync lifecycle including ETags, updates, deletions and invalid tokens.
     *
     * @testdox Calendars report added, modified and deleted resources and reject unknown tokens
     */
    public function testCalendarSyncReportsChanges(): void
    {
        $context = $this->createCalendarContext('davsync1');
        $org = $context['org'];
        $category = $context['category'];
        $admin = $context['admin'];
        $viewer = $context['viewer'];

        $firstEvent = $this->createEvent($org, $admin, $category, 'First meeting');
        $firstUri = $firstEvent->getValue('dat_uuid') . '.ics';

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($org, $category, $admin, $viewer, $firstEvent, $firstUri) {
            $backend = new CalendarBackend();
            $token1 = $backend->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotEmpty($token1);

            $calendars = $backend->getCalendarsForUser($this->principalUri((string)$viewer['usr_login_name']));
            $this->assertSame($token1, (new CalendarNode($backend, $calendars[0]))->getSyncToken());

            $objects = $backend->getCalendarObjects($category['cat_uuid']);
            $this->assertArrayHasKey('etag', $objects[0]);
            $object = $backend->getCalendarObject($category['cat_uuid'], $firstUri);
            $this->assertSame($objects[0]['etag'], $object['etag']);
            $this->assertSame(strlen($object['calendardata']), $object['size']);

            $initial = $backend->getChangesForCalendar($category['cat_uuid'], null, 1);
            $this->assertIsArray($initial);
            $this->assertSame($token1, $initial['syncToken']);
            $this->assertSame(array($firstUri), $initial['added']);
            $this->assertSame(array(), $initial['modified']);
            $this->assertSame(array(), $initial['deleted']);

            $unchanged = (new CalendarBackend())->getChangesForCalendar($category['cat_uuid'], $token1, 1);
            $this->assertIsArray($unchanged);
            $this->assertSame($token1, $unchanged['syncToken']);
            $this->assertSame(array(), $unchanged['added']);
            $this->assertSame(array(), $unchanged['modified']);
            $this->assertSame(array(), $unchanged['deleted']);

            $secondEvent = $this->createEvent($org, $admin, $category, 'Second meeting');
            $secondUri = $secondEvent->getValue('dat_uuid') . '.ics';

            $backend2 = new CalendarBackend();
            $token2 = $backend2->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotSame($token1, $token2);
            $added = $backend2->getChangesForCalendar($category['cat_uuid'], $token1, 1);
            $this->assertIsArray($added);
            $this->assertSame($token2, $added['syncToken']);
            $this->assertSame(array($secondUri), $added['added']);
            $this->assertSame(array(), $added['modified']);
            $this->assertSame(array(), $added['deleted']);

            $this->renameEvent($org, $admin, $firstEvent, 'Changed meeting');

            $backend3 = new CalendarBackend();
            $token3 = $backend3->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotSame($token2, $token3);
            $modified = $backend3->getChangesForCalendar($category['cat_uuid'], $token2, 1);
            $this->assertIsArray($modified);
            $this->assertSame(array($firstUri), $modified['modified']);

            $this->withCurrentUser($admin['user'], (int)$org['org_id'], true, function () use ($secondEvent): void {
                (new EventService($this->getDatabase()))->deleteData((string)$secondEvent->getValue('dat_uuid'), 'this');
            });

            $backend4 = new CalendarBackend();
            $token4 = $backend4->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotSame($token3, $token4);
            $deleted = $backend4->getChangesForCalendar($category['cat_uuid'], $token3, 1);
            $this->assertIsArray($deleted);
            $this->assertSame(array($secondUri), $deleted['deleted']);

            $this->assertNull($backend4->getChangesForCalendar($category['cat_uuid'], 'unknown-token', 1));
        });
    }

    /**
     * Test truncation with a limit and continuing from the returned token.
     *
     * @testdox A limit truncates the sync result and the returned token continues from there
     */
    public function testCalendarSyncLimitTruncatesAndContinues(): void
    {
        $context = $this->createCalendarContext('davsync2');
        $org = $context['org'];
        $category = $context['category'];
        $admin = $context['admin'];
        $viewer = $context['viewer'];

        $this->createEvent($org, $admin, $category, 'Initial meeting');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($org, $category, $admin) {
            $backend = new CalendarBackend();
            $initial = $backend->getChangesForCalendar($category['cat_uuid'], null, 1);
            $this->assertIsArray($initial);
            $token = $initial['syncToken'];

            $second = $this->createEvent($org, $admin, $category, 'Second meeting');
            $third = $this->createEvent($org, $admin, $category, 'Third meeting');
            $expectedUris = array($second->getValue('dat_uuid') . '.ics', $third->getValue('dat_uuid') . '.ics');
            sort($expectedUris);

            $backend2 = new CalendarBackend();
            $currentToken = $backend2->getSyncTokenForCalendar($category['cat_uuid']);
            $firstPage = $backend2->getChangesForCalendar($category['cat_uuid'], $token, 1, 1);
            $this->assertIsArray($firstPage);
            $this->assertTrue($firstPage['result_truncated']);
            $this->assertCount(1, $firstPage['added']);
            $this->assertNotSame($currentToken, $firstPage['syncToken']);

            $backend3 = new CalendarBackend();
            $secondPage = $backend3->getChangesForCalendar($category['cat_uuid'], $firstPage['syncToken'], 1, 1);
            $this->assertIsArray($secondPage);
            $this->assertFalse($secondPage['result_truncated'] ?? false);
            $this->assertSame($currentToken, $secondPage['syncToken']);
            $this->assertCount(1, $secondPage['added']);

            $actualUris = array_merge($firstPage['added'], $secondPage['added']);
            sort($actualUris);
            $this->assertSame($expectedUris, $actualUris);
        });
    }

    /**
     * Test card sync lifecycle for profile and membership changes.
     *
     * @testdox Address books report modified, added and deleted cards
     */
    public function testAddressBookSyncReportsChanges(): void
    {
        $org = $this->createOrganization('davsync3');
        $viewer = $this->createUser($org, 'davsync3viewer');
        $member = $this->createUser($org, 'davsync3member');
        $secondMember = $this->createUser($org, 'davsync3second');
        $role = $this->createRole($org, 'Members', array(), Role::VIEW_LOGIN_USERS);
        $fixture = $this->getFixture();
        $membership = $fixture->assignUserToRole((int)$member['usr_id'], (int)$role['rol_id']);
        $secondMembership = $fixture->assignUserToRole((int)$secondMember['usr_id'], (int)$role['rol_id']);
        $cardUri = $member['usr_uuid'] . '.vcf';
        $secondCardUri = $secondMember['usr_uuid'] . '.vcf';

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($org, $member, $secondMember, $role, $membership, $secondMembership, $cardUri, $secondCardUri) {
            $backend = new CarddavBackend();
            $token1 = $backend->getSyncTokenForAddressBook($role['rol_uuid']);
            $this->assertNotEmpty($token1);

            $initial = $backend->getChangesForAddressBook($role['rol_uuid'], null, 1);
            $this->assertIsArray($initial);
            $expected = array($cardUri, $secondCardUri);
            sort($expected);
            $actual = $initial['added'];
            sort($actual);
            $this->assertSame($expected, $actual);

            $this->withCurrentUser($member['user'], (int)$org['org_id'], true, function () use ($member): void {
                $user = new User($this->getDatabase(), $GLOBALS['gProfileFields'], (int)$member['usr_id']);
                $user->saveChangesWithoutRights();
                $user->setValue('FIRST_NAME', 'Changed');
                $user->save();
            });

            $backend2 = new CarddavBackend();
            $token2 = $backend2->getSyncTokenForAddressBook($role['rol_uuid']);
            $this->assertNotSame($token1, $token2);
            $modified = $backend2->getChangesForAddressBook($role['rol_uuid'], $token1, 1);
            $this->assertIsArray($modified);
            $this->assertSame(array($cardUri), $modified['modified']);

            $this->withOrganization((int)$org['org_id'], function () use ($membership): void {
                $this->getFixture()->deleteMembership((int)$membership['mem_id']);
            });

            $backend3 = new CarddavBackend();
            $token3 = $backend3->getSyncTokenForAddressBook($role['rol_uuid']);
            $this->assertNotSame($token2, $token3);
            $deleted = $backend3->getChangesForAddressBook($role['rol_uuid'], $token2, 1);
            $this->assertIsArray($deleted);
            $this->assertSame(array($cardUri), $deleted['deleted']);

            $this->assertNull($backend3->getChangesForAddressBook($role['rol_uuid'], 'unknown-token', 1));
            $this->assertNull($backend3->getSyncTokenForAddressBook('not-an-addressbook'));
        });
    }

    /**
     * Test the HTTP-level CalDAV sync properties and sync-collection report.
     *
     * @testdox CalDAV collections expose sync tokens and answer sync-collection reports
     */
    public function testSabreCalDavSyncCollectionProtocol(): void
    {
        $context = $this->createCalendarContext('davsync4');
        $org = $context['org'];
        $category = $context['category'];
        $admin = $context['admin'];
        $viewer = $context['viewer'];
        $firstEvent = $this->createEvent($org, $admin, $category, 'First meeting');
        $firstUri = $firstEvent->getValue('dat_uuid') . '.ics';

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($org, $category, $admin, $viewer, $firstUri) {
            $token1 = (new CalendarBackend())->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotEmpty($token1);
            $collectionPath = 'calendars/' . $viewer['usr_login_name'] . '/' . $category['cat_uuid'] . '/';

            $propfindBody = '<?xml version="1.0" encoding="utf-8"?>'
                . '<d:propfind xmlns:d="DAV:" xmlns:cs="http://calendarserver.org/ns/" xmlns:s="http://sabredav.org/ns">'
                . '<d:prop><d:sync-token/><cs:getctag/><s:sync-token/><d:supported-report-set/></d:prop>'
                . '</d:propfind>';
            $propfind = $this->sendDavRequest('PROPFIND', $collectionPath, $propfindBody);
            $this->assertSame(207, $propfind->getStatus());
            $xml = $propfind->getBodyAsString();
            $this->assertSame(SyncPlugin::SYNCTOKEN_PREFIX . $token1, $this->readXmlElement($xml, 'DAV:', 'sync-token'));
            $this->assertSame($token1, $this->readXmlElement($xml, 'http://sabredav.org/ns', 'sync-token'));
            $ctag = $this->readXmlElement($xml, 'http://calendarserver.org/ns/', 'getctag');
            $this->assertIsString($ctag);
            $this->assertStringEndsWith($token1, $ctag);
            $this->assertStringContainsString('sync-collection', $xml);

            $initial = $this->sendDavRequest('REPORT', $collectionPath, $this->syncCollectionBody(null), '1');
            $this->assertSame(207, $initial->getStatus());
            $initialXml = $initial->getBodyAsString();
            $this->assertSame(SyncPlugin::SYNCTOKEN_PREFIX . $token1, $this->readXmlElement($initialXml, 'DAV:', 'sync-token'));
            $this->assertStringContainsString($firstUri, $initialXml);

            $secondEvent = $this->createEvent($org, $admin, $category, 'Second meeting');
            $secondUri = $secondEvent->getValue('dat_uuid') . '.ics';
            $token2 = (new CalendarBackend())->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotSame($token1, $token2);

            $incremental = $this->sendDavRequest(
                'REPORT',
                $collectionPath,
                $this->syncCollectionBody(SyncPlugin::SYNCTOKEN_PREFIX . $token1),
                '1'
            );
            $this->assertSame(207, $incremental->getStatus());
            $incrementalXml = $incremental->getBodyAsString();
            $this->assertSame(SyncPlugin::SYNCTOKEN_PREFIX . $token2, $this->readXmlElement($incrementalXml, 'DAV:', 'sync-token'));
            $this->assertStringContainsString($secondUri, $incrementalXml);
            $this->assertStringNotContainsString($firstUri, $incrementalXml);

            try {
                $this->sendDavRequest(
                    'REPORT',
                    $collectionPath,
                    $this->syncCollectionBody(SyncPlugin::SYNCTOKEN_PREFIX . 'unknown'),
                    '1'
                );
                $this->fail('An unknown sync token must be rejected.');
            } catch (InvalidSyncToken $exception) {
                $this->assertSame(403, $exception->getHTTPCode());
            }
        });
    }

    /**
     * Test the HTTP-level CardDAV sync properties and sync-collection report.
     *
     * @testdox CardDAV address books expose sync tokens and answer sync-collection reports
     */
    public function testSabreCardDavSyncCollectionProtocol(): void
    {
        $org = $this->createOrganization('davsync5');
        $viewer = $this->createUser($org, 'davsync5viewer');
        $member = $this->createUser($org, 'davsync5member');
        $secondMember = $this->createUser($org, 'davsync5second');
        $role = $this->createRole($org, 'Members', array(), Role::VIEW_LOGIN_USERS);
        $fixture = $this->getFixture();
        $fixture->assignUserToRole((int)$member['usr_id'], (int)$role['rol_id']);
        $firstCardUri = $member['usr_uuid'] . '.vcf';
        $secondCardUri = $secondMember['usr_uuid'] . '.vcf';

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($fixture, $viewer, $secondMember, $role, $firstCardUri, $secondCardUri) {
            $token1 = (new CarddavBackend())->getSyncTokenForAddressBook($role['rol_uuid']);
            $this->assertNotEmpty($token1);
            $collectionPath = 'addressbooks/' . $viewer['usr_login_name'] . '/' . $role['rol_uuid'] . '/';

            $propfindBody = '<?xml version="1.0" encoding="utf-8"?>'
                . '<d:propfind xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns">'
                . '<d:prop><d:sync-token/><s:sync-token/></d:prop>'
                . '</d:propfind>';
            $propfind = $this->sendDavRequest('PROPFIND', $collectionPath, $propfindBody);
            $this->assertSame(207, $propfind->getStatus());
            $xml = $propfind->getBodyAsString();
            $this->assertSame(SyncPlugin::SYNCTOKEN_PREFIX . $token1, $this->readXmlElement($xml, 'DAV:', 'sync-token'));
            $this->assertSame($token1, $this->readXmlElement($xml, 'http://sabredav.org/ns', 'sync-token'));

            $initial = $this->sendDavRequest('REPORT', $collectionPath, $this->syncCollectionBody(null), '1');
            $this->assertSame(207, $initial->getStatus());
            $initialXml = $initial->getBodyAsString();
            $this->assertSame(SyncPlugin::SYNCTOKEN_PREFIX . $token1, $this->readXmlElement($initialXml, 'DAV:', 'sync-token'));
            $this->assertStringContainsString($firstCardUri, $initialXml);

            $fixture->assignUserToRole((int)$secondMember['usr_id'], (int)$role['rol_id']);
            $token2 = (new CarddavBackend())->getSyncTokenForAddressBook($role['rol_uuid']);
            $this->assertNotSame($token1, $token2);

            $incremental = $this->sendDavRequest(
                'REPORT',
                $collectionPath,
                $this->syncCollectionBody(SyncPlugin::SYNCTOKEN_PREFIX . $token1),
                '1'
            );
            $this->assertSame(207, $incremental->getStatus());
            $incrementalXml = $incremental->getBodyAsString();
            $this->assertSame(SyncPlugin::SYNCTOKEN_PREFIX . $token2, $this->readXmlElement($incrementalXml, 'DAV:', 'sync-token'));
            $this->assertStringContainsString($secondCardUri, $incrementalXml);
            $this->assertStringNotContainsString($firstCardUri, $incrementalXml);
        });
    }

    /**
     * Test that hidden calendars and address books expose no sync information.
     *
     * @testdox Hidden collections return no sync token and no changes
     */
    public function testHiddenCollectionsExposeNoSyncInformation(): void
    {
        $org = $this->createOrganization('davsync6');
        $admin = $this->createUser($org, 'davsync6admin');
        $viewer = $this->createUser($org, 'davsync6viewer');
        $adminRole = $this->createRole($org, 'Event Administrators', array('rol_events' => 1));
        $hiddenViewerRole = $this->createRole($org, 'Restricted viewers');
        $this->getFixture()->assignUserToRole((int)$admin['usr_id'], (int)$adminRole['rol_id']);
        $hiddenCategory = $this->createEventCategory($org, 'Hidden calendar', array((int)$hiddenViewerRole['rol_id']));
        $hiddenRole = $this->createRole($org, 'Hidden role', array(), Role::VIEW_NOBODY);
        $this->createEvent($org, $admin, $hiddenCategory, 'Hidden meeting');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($hiddenCategory, $hiddenRole) {
            $calendarBackend = new CalendarBackend();
            $this->assertNull($calendarBackend->getSyncTokenForCalendar($hiddenCategory['cat_uuid']));
            $this->assertNull($calendarBackend->getChangesForCalendar($hiddenCategory['cat_uuid'], null, 1));
            $this->assertNull($calendarBackend->getSyncTokenForCalendar('missing-calendar'));

            $carddavBackend = new CarddavBackend();
            $this->assertNull($carddavBackend->getSyncTokenForAddressBook($hiddenRole['rol_uuid']));
            $this->assertNull($carddavBackend->getChangesForAddressBook($hiddenRole['rol_uuid'], null, 1));
        });
    }

    /**
     * Test that a recurring series resource reports overrides and cancellations through sync.
     *
     * @testdox A recurring series keeps one sync resource whose ETag changes with its occurrences
     */
    public function testRecurringSeriesSyncResource(): void
    {
        $context = $this->createCalendarContext('davsync7');
        $org = $context['org'];
        $category = $context['category'];
        $admin = $context['admin'];
        $viewer = $context['viewer'];
        $rows = array();
        $resourceUri = '';

        $this->withCurrentUser($admin['user'], (int)$org['org_id'], true, function () use ($category, &$rows, &$resourceUri) {
            $GLOBALS['gTimezone'] = 'UTC';
            $service = new EventSaveService($this->getDatabase());
            $master = $service->saveData('', $this->dailySeriesValues($category, 3));
            $recurrenceId = (int)$master->getValue('dat_evr_id');
            $rows = $this->getDatabase()->queryPrepared(
                'SELECT dat_id, dat_uuid, dat_begin FROM ' . TBL_EVENTS . ' WHERE dat_evr_id = ? ORDER BY dat_begin',
                array($recurrenceId)
            )->fetchAll();
            $this->assertCount(3, $rows);
            $resourceUri = $rows[0]['dat_uuid'] . '.ics';
        });

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($org, $category, $admin, $rows, $resourceUri) {
            $viewerBackend = new CalendarBackend();
            $token1 = $viewerBackend->getSyncTokenForCalendar($category['cat_uuid']);
            $initial = $viewerBackend->getChangesForCalendar($category['cat_uuid'], null, 1);
            $this->assertIsArray($initial);
            $this->assertSame(array($resourceUri), $initial['added']);
            $object1 = $viewerBackend->getCalendarObject($category['cat_uuid'], $resourceUri);
            $this->assertIsArray($object1);
            $this->assertStringContainsString('RRULE:FREQ=DAILY', $object1['calendardata']);

            $this->withCurrentUser($admin['user'], (int)$org['org_id'], true, function () use ($category, $rows) {
                $GLOBALS['gTimezone'] = 'UTC';
                $service = new EventSaveService($this->getDatabase());
                $modified = $service->saveData((string)$rows[1]['dat_uuid'], $this->eventValues($category, array(
                    'dat_headline' => 'Changed occurrence',
                    'event_from' => '2030-01-02',
                    'event_from_time' => '14:00',
                    'event_to' => '2030-01-02',
                    'event_to_time' => '16:00',
                )), '', false, 'this');
                $this->assertNotSame('', $modified->getValue('dat_uuid'));
            });

            $viewerBackend2 = new CalendarBackend();
            $token2 = $viewerBackend2->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotSame($token1, $token2);
            $object2 = $viewerBackend2->getCalendarObject($category['cat_uuid'], $resourceUri);
            $this->assertIsArray($object2);
            $this->assertNotSame($object1['etag'], $object2['etag']);
            $changes = $viewerBackend2->getChangesForCalendar($category['cat_uuid'], $token1, 1);
            $this->assertIsArray($changes);
            $this->assertSame(array($resourceUri), $changes['modified']);

            $this->withCurrentUser($admin['user'], (int)$org['org_id'], true, function () use ($rows) {
                (new EventService($this->getDatabase()))->deleteData((string)$rows[2]['dat_uuid'], 'this');
            });

            $viewerBackend3 = new CalendarBackend();
            $token3 = $viewerBackend3->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotSame($token2, $token3);
            $object3 = $viewerBackend3->getCalendarObject($category['cat_uuid'], $resourceUri);
            $this->assertIsArray($object3);
            $this->assertNotSame($object2['etag'], $object3['etag']);
            $changes = $viewerBackend3->getChangesForCalendar($category['cat_uuid'], $token2, 1);
            $this->assertIsArray($changes);
            $this->assertSame(array($resourceUri), $changes['modified']);
        });
    }

    /**
     * Test that an initial sync report honours a client limit and returns a continuation token.
     *
     * @testdox An initial sync report is truncated by the limit and continues from its token
     */
    public function testSabreInitialSyncLimitTruncatesAndContinues(): void
    {
        $context = $this->createCalendarContext('davsync8');
        $org = $context['org'];
        $category = $context['category'];
        $admin = $context['admin'];
        $viewer = $context['viewer'];
        $firstEvent = $this->createEvent($org, $admin, $category, 'First meeting');
        $secondEvent = $this->createEvent($org, $admin, $category, 'Second meeting');
        $expectedUris = array(
            $firstEvent->getValue('dat_uuid') . '.ics',
            $secondEvent->getValue('dat_uuid') . '.ics',
        );
        sort($expectedUris);

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($category, $viewer, $expectedUris) {
            $currentToken = (new CalendarBackend())->getSyncTokenForCalendar($category['cat_uuid']);
            $collectionPath = 'calendars/' . $viewer['usr_login_name'] . '/' . $category['cat_uuid'] . '/';

            $firstPage = $this->sendDavRequest('REPORT', $collectionPath, $this->syncCollectionBody(null, 1), '1');
            $this->assertSame(207, $firstPage->getStatus());
            $firstXml = $firstPage->getBodyAsString();
            $firstToken = $this->readXmlElement($firstXml, 'DAV:', 'sync-token');
            $this->assertIsString($firstToken);
            $this->assertNotSame(SyncPlugin::SYNCTOKEN_PREFIX . $currentToken, $firstToken);
            $this->assertStringContainsString('507', $firstXml);
            $firstPresent = array_values(array_filter($expectedUris, static fn(string $uri): bool => str_contains($firstXml, $uri)));
            $this->assertCount(1, $firstPresent);

            $secondPage = $this->sendDavRequest('REPORT', $collectionPath, $this->syncCollectionBody($firstToken), '1');
            $this->assertSame(207, $secondPage->getStatus());
            $secondXml = $secondPage->getBodyAsString();
            $this->assertSame(SyncPlugin::SYNCTOKEN_PREFIX . $currentToken, $this->readXmlElement($secondXml, 'DAV:', 'sync-token'));
            $secondPresent = array_values(array_filter($expectedUris, static fn(string $uri): bool => str_contains($secondXml, $uri)));
            $this->assertCount(1, $secondPresent);
            $this->assertNotSame($firstPresent[0], $secondPresent[0]);
            $this->assertSame($expectedUris, array_values(array_unique(array_merge($firstPresent, $secondPresent))));
        });
    }

    /**
     * Test that a token advertised through PROPFIND stays usable after a collection change.
     *
     * @testdox A PROPFIND-issued sync token works for the first incremental report after a change
     */
    public function testPropfindIssuedSyncTokenSurvivesChange(): void
    {
        $context = $this->createCalendarContext('davsync9');
        $org = $context['org'];
        $category = $context['category'];
        $admin = $context['admin'];
        $viewer = $context['viewer'];
        $firstEvent = $this->createEvent($org, $admin, $category, 'First meeting');
        $firstUri = $firstEvent->getValue('dat_uuid') . '.ics';

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($org, $category, $admin, $viewer, $firstUri) {
            $collectionPath = 'calendars/' . $viewer['usr_login_name'] . '/' . $category['cat_uuid'] . '/';
            $propfindBody = '<?xml version="1.0" encoding="utf-8"?>'
                . '<d:propfind xmlns:d="DAV:"><d:prop><d:sync-token/></d:prop></d:propfind>';
            $propfind = $this->sendDavRequest('PROPFIND', $collectionPath, $propfindBody);
            $this->assertSame(207, $propfind->getStatus());
            $advertisedToken = $this->readXmlElement($propfind->getBodyAsString(), 'DAV:', 'sync-token');
            $this->assertIsString($advertisedToken);
            $this->assertStringStartsWith(SyncPlugin::SYNCTOKEN_PREFIX, $advertisedToken);

            $secondEvent = $this->createEvent($org, $admin, $category, 'Second meeting');
            $secondUri = $secondEvent->getValue('dat_uuid') . '.ics';
            $currentToken = (new CalendarBackend())->getSyncTokenForCalendar($category['cat_uuid']);

            $report = $this->sendDavRequest('REPORT', $collectionPath, $this->syncCollectionBody($advertisedToken), '1');
            $this->assertSame(207, $report->getStatus());
            $xml = $report->getBodyAsString();
            $this->assertSame(SyncPlugin::SYNCTOKEN_PREFIX . $currentToken, $this->readXmlElement($xml, 'DAV:', 'sync-token'));
            $this->assertStringContainsString($secondUri, $xml);
            $this->assertStringNotContainsString($firstUri, $xml);
        });
    }

    /**
     * Test that expired tokens are rejected and stale snapshots of other collections are cleaned up.
     *
     * @testdox Expired sync tokens are rejected and stale snapshots are removed
     */
    public function testExpiredSyncTokenIsRejectedAndStaleSnapshotsAreCleaned(): void
    {
        $context = $this->createCalendarContext('davsync10');
        $org = $context['org'];
        $category = $context['category'];
        $admin = $context['admin'];
        $viewer = $context['viewer'];
        $this->createEvent($org, $admin, $category, 'Meeting');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($org, $viewer, $category) {
            $backend = new CalendarBackend();
            $initial = $backend->getChangesForCalendar($category['cat_uuid'], null, 1);
            $this->assertIsArray($initial);
            $token = $initial['syncToken'];

            $table = TABLE_PREFIX . '_plugin_dav_sync';
            $expired = date('Y-m-d H:i:s', (int)strtotime((string)DATETIME_NOW) - SyncState::RETENTION_SECONDS - 60);
            $this->getDatabase()->queryPrepared(
                'UPDATE ' . $table . ' SET sync_timestamp_create = ? WHERE sync_token = ?',
                array($expired, $token)
            );
            $this->getDatabase()->queryPrepared(
                'INSERT INTO ' . $table . '
                        (sync_org_id, sync_usr_id, sync_collection_type, sync_collection_id,
                         sync_token, sync_resources, sync_timestamp_create)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                array(
                    (int)$org['org_id'],
                    (int)$viewer['usr_id'],
                    SyncState::TYPE_CALENDAR,
                    'stale-other-collection',
                    str_repeat('a', 64),
                    '{}',
                    $expired
                )
            );

            $this->assertNull((new CalendarBackend())->getChangesForCalendar($category['cat_uuid'], $token, 1));

            $refreshedToken = (new CalendarBackend())->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertSame($token, $refreshedToken);
            $staleCount = (int)$this->getDatabase()->queryPrepared(
                'SELECT COUNT(*) FROM ' . $table . ' WHERE sync_collection_id = ?',
                array('stale-other-collection')
            )->fetchColumn();
            $this->assertSame(0, $staleCount);

            $unchanged = (new CalendarBackend())->getChangesForCalendar($category['cat_uuid'], $token, 1);
            $this->assertIsArray($unchanged);
            $this->assertSame(array(), $unchanged['added']);
            $this->assertSame(array(), $unchanged['modified']);
            $this->assertSame(array(), $unchanged['deleted']);
        });
    }

    /**
     * Test that the sync head cache hides changes within the configured staleness and expires.
     *
     * @testdox The calendar sync head cache is used until it is stale or the settings change
     */
    public function testCalendarSyncHeadCacheHonoursMaxStaleness(): void
    {
        $context = $this->createCalendarContext('davsync11');
        $org = $context['org'];
        $category = $context['category'];
        $admin = $context['admin'];
        $viewer = $context['viewer'];
        $this->settingsOf((int)$org['org_id'])->set('dav_sync_max_staleness_minutes', '15');
        $table = TABLE_PREFIX . '_plugin_dav_sync_cache';

        $firstEvent = $this->createEvent($org, $admin, $category, 'First meeting');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($org, $category, $admin, $viewer, $firstEvent, $table) {
            $token1 = (new CalendarBackend())->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotEmpty($token1);
            $computedAt = $this->getDatabase()->queryPrepared(
                'SELECT cache_computed_at FROM ' . $table . '
                  WHERE cache_collection_type = ? AND cache_collection_id = ?',
                array(SyncState::TYPE_CALENDAR, $category['cat_uuid'])
            )->fetchColumn();
            $settingsHash = $this->getDatabase()->queryPrepared(
                'SELECT cache_settings_hash FROM ' . $table . '
                  WHERE cache_collection_type = ? AND cache_collection_id = ?',
                array(SyncState::TYPE_CALENDAR, $category['cat_uuid'])
            )->fetchColumn();
            $this->assertIsString($computedAt);
            $this->assertIsString($settingsHash);

            $secondEvent = $this->createEvent($org, $admin, $category, 'Second meeting');
            $secondUri = $secondEvent->getValue('dat_uuid') . '.ics';

            $backend = new CalendarBackend();
            $this->assertSame($token1, $backend->getSyncTokenForCalendar($category['cat_uuid']));
            $unchanged = $backend->getChangesForCalendar($category['cat_uuid'], $token1, 1);
            $this->assertIsArray($unchanged);
            $this->assertSame(array(), $unchanged['added']);
            $this->assertSame($computedAt, $this->getDatabase()->queryPrepared(
                'SELECT cache_computed_at FROM ' . $table . '
                  WHERE cache_collection_type = ? AND cache_collection_id = ?',
                array(SyncState::TYPE_CALENDAR, $category['cat_uuid'])
            )->fetchColumn());

            // A row beyond the retention period must be removed by the next cache refresh, even
            // when that refresh updates an existing row rather than inserting a new one.
            $staleComputedAt = (new \DateTimeImmutable((string)DATETIME_NOW))
                ->sub(new \DateInterval('P31D'))
                ->format('Y-m-d H:i:s');
            $this->getDatabase()->queryPrepared(
                'INSERT INTO ' . $table . '
                        (cache_org_id, cache_usr_id, cache_collection_type, cache_collection_id,
                         cache_token, cache_resources, cache_settings_hash, cache_computed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                array(
                    (int)$org['org_id'],
                    (int)$viewer['usr_id'],
                    SyncState::TYPE_CALENDAR,
                    'stale-collection',
                    str_repeat('a', 64),
                    '{}',
                    str_repeat('b', 64),
                    $staleComputedAt
                )
            );

            $expired = (new \DateTimeImmutable((string)DATETIME_NOW))
                ->sub(new \DateInterval('PT16M'))
                ->format('Y-m-d H:i:s');
            $this->getDatabase()->queryPrepared(
                'UPDATE ' . $table . ' SET cache_computed_at = ? WHERE cache_collection_id = ?',
                array($expired, $category['cat_uuid'])
            );

            $expiredBackend = new CalendarBackend();
            $token2 = $expiredBackend->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotSame($token1, $token2);
            $changes = $expiredBackend->getChangesForCalendar($category['cat_uuid'], $token1, 1);
            $this->assertIsArray($changes);
            $this->assertSame(array($secondUri), $changes['added']);
            $this->assertSame(0, (int)$this->getDatabase()->queryPrepared(
                'SELECT COUNT(*) FROM ' . $table . ' WHERE cache_collection_id = ?',
                array('stale-collection')
            )->fetchColumn());

            $GLOBALS['gSettingsManager']->set('dav_calendar_categories', (string)$category['cat_id']);
            $settingsBackend = new CalendarBackend();
            $this->assertSame($token2, $settingsBackend->getSyncTokenForCalendar($category['cat_uuid']));
            $newSettingsHash = $this->getDatabase()->queryPrepared(
                'SELECT cache_settings_hash FROM ' . $table . '
                  WHERE cache_collection_type = ? AND cache_collection_id = ?',
                array(SyncState::TYPE_CALENDAR, $category['cat_uuid'])
            )->fetchColumn();
            $this->assertIsString($newSettingsHash);
            $this->assertNotSame($settingsHash, $newSettingsHash);
        });
    }

    /**
     * Test that a staleness of zero bypasses the cache and changes are reported immediately.
     *
     * @testdox A staleness of zero disables the head cache for address books and calendars
     */
    public function testSyncHeadCacheWithZeroStalenessBypassesCache(): void
    {
        $context = $this->createCalendarContext('davsync12');
        $org = $context['org'];
        $category = $context['category'];
        $admin = $context['admin'];
        $viewer = $context['viewer'];
        $member = $this->createUser($org, 'davsync12member');
        $role = $this->createRole($org, 'Members', array(), Role::VIEW_LOGIN_USERS);
        $this->getFixture()->assignUserToRole((int)$member['usr_id'], (int)$role['rol_id']);
        $table = TABLE_PREFIX . '_plugin_dav_sync_cache';

        $this->createEvent($org, $admin, $category, 'First meeting');

        // A disabled cache must not read or write rows; a pre-existing row is left untouched while
        // changes are still reported immediately.
        $cachedToken = str_repeat('c', 64);
        $this->getDatabase()->queryPrepared(
            'INSERT INTO ' . $table . '
                    (cache_org_id, cache_usr_id, cache_collection_type, cache_collection_id,
                     cache_token, cache_resources, cache_settings_hash, cache_computed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            array(
                (int)$org['org_id'],
                (int)$viewer['usr_id'],
                SyncState::TYPE_CALENDAR,
                $category['cat_uuid'],
                $cachedToken,
                '{}',
                str_repeat('d', 64),
                (string)DATETIME_NOW
            )
        );

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($org, $category, $admin, $member, $role, $table, $cachedToken) {
            $calendarToken1 = (new CalendarBackend())->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotSame($cachedToken, $calendarToken1);
            $this->createEvent($org, $admin, $category, 'Second meeting');
            $calendarToken2 = (new CalendarBackend())->getSyncTokenForCalendar($category['cat_uuid']);
            $this->assertNotSame($calendarToken1, $calendarToken2);

            $cardToken1 = (new CarddavBackend())->getSyncTokenForAddressBook($role['rol_uuid']);
            $this->withCurrentUser($member['user'], (int)$org['org_id'], true, function () use ($member): void {
                $user = new User($this->getDatabase(), $GLOBALS['gProfileFields'], (int)$member['usr_id']);
                $user->saveChangesWithoutRights();
                $user->setValue('FIRST_NAME', 'Changed');
                $user->save();
            });
            $cardToken2 = (new CarddavBackend())->getSyncTokenForAddressBook($role['rol_uuid']);
            $this->assertNotSame($cardToken1, $cardToken2);

            $cacheRows = (int)$this->getDatabase()->queryPrepared(
                'SELECT COUNT(*) FROM ' . $table . '
                  WHERE cache_collection_id IN (?, ?)',
                array($category['cat_uuid'], $role['rol_uuid'])
            )->fetchColumn();
            $this->assertSame(1, $cacheRows);
            $this->assertSame($cachedToken, $this->getDatabase()->queryPrepared(
                'SELECT cache_token FROM ' . $table . ' WHERE cache_collection_id = ?',
                array($category['cat_uuid'])
            )->fetchColumn());
        });
    }

    /**
     * Test that the address book cache honours the shared staleness setting and expires.
     *
     * @testdox The address book sync head cache uses the shared staleness setting
     */
    public function testAddressBookSyncHeadCacheHonoursMaxStaleness(): void
    {
        $org = $this->createOrganization('davsync13');
        $this->settingsOf((int)$org['org_id'])->set('dav_sync_max_staleness_minutes', '15');
        $viewer = $this->createUser($org, 'davsync13viewer');
        $member = $this->createUser($org, 'davsync13member');
        $role = $this->createRole($org, 'Members', array(), Role::VIEW_LOGIN_USERS);
        $this->getFixture()->assignUserToRole((int)$member['usr_id'], (int)$role['rol_id']);
        $cardUri = $member['usr_uuid'] . '.vcf';
        $table = TABLE_PREFIX . '_plugin_dav_sync_cache';

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($org, $member, $role, $cardUri, $table) {
            $token1 = (new CarddavBackend())->getSyncTokenForAddressBook($role['rol_uuid']);
            $this->assertNotEmpty($token1);

            $this->withCurrentUser($member['user'], (int)$org['org_id'], true, function () use ($member): void {
                $user = new User($this->getDatabase(), $GLOBALS['gProfileFields'], (int)$member['usr_id']);
                $user->saveChangesWithoutRights();
                $user->setValue('FIRST_NAME', 'Changed');
                $user->save();
            });

            $cachedBackend = new CarddavBackend();
            $this->assertSame($token1, $cachedBackend->getSyncTokenForAddressBook($role['rol_uuid']));
            $unchanged = $cachedBackend->getChangesForAddressBook($role['rol_uuid'], $token1, 1);
            $this->assertIsArray($unchanged);
            $this->assertSame(array(), $unchanged['modified']);

            $expired = (new \DateTimeImmutable((string)DATETIME_NOW))
                ->sub(new \DateInterval('PT16M'))
                ->format('Y-m-d H:i:s');
            $this->getDatabase()->queryPrepared(
                'UPDATE ' . $table . ' SET cache_computed_at = ? WHERE cache_collection_id = ?',
                array($expired, $role['rol_uuid'])
            );

            $expiredBackend = new CarddavBackend();
            $token2 = $expiredBackend->getSyncTokenForAddressBook($role['rol_uuid']);
            $this->assertNotSame($token1, $token2);
            $changes = $expiredBackend->getChangesForAddressBook($role['rol_uuid'], $token1, 1);
            $this->assertIsArray($changes);
            $this->assertSame(array($cardUri), $changes['modified']);
        });
    }

    /**
     * Test that reordering the same address book roles keeps the cache fingerprint stable.
     *
     * @testdox The address book sync head cache ignores the stored order of role ids
     */
    public function testAddressBookSyncHeadCacheIgnoresRoleOrder(): void
    {
        $org = $this->createOrganization('davsync14');
        $orgId = (int)$org['org_id'];
        $this->settingsOf($orgId)->set('dav_sync_max_staleness_minutes', '15');
        $viewer = $this->createUser($org, 'davsync14viewer');
        $firstRole = $this->createRole($org, 'First role', array(), Role::VIEW_LOGIN_USERS);
        $secondRole = $this->createRole($org, 'Second role', array(), Role::VIEW_LOGIN_USERS);
        $this->settingsOf($orgId)->set(
            'dav_addressbook_roles',
            $firstRole['rol_id'] . ',' . $secondRole['rol_id']
        );
        $table = TABLE_PREFIX . '_plugin_dav_sync_cache';
        $freshComputedAt = (new \DateTimeImmutable((string)DATETIME_NOW))
            ->sub(new \DateInterval('PT5M'))
            ->format('Y-m-d H:i:s');

        $this->withCurrentUser($viewer['user'], $orgId, true, function () use ($firstRole, $secondRole, $table, $freshComputedAt) {
            $token = (new CarddavBackend())->getSyncTokenForAddressBook($firstRole['rol_uuid']);
            $this->assertNotEmpty($token);
            $this->getDatabase()->queryPrepared(
                'UPDATE ' . $table . ' SET cache_computed_at = ? WHERE cache_collection_id = ?',
                array($freshComputedAt, $firstRole['rol_uuid'])
            );

            $GLOBALS['gSettingsManager']->set(
                'dav_addressbook_roles',
                $secondRole['rol_id'] . ',' . $firstRole['rol_id']
            );
            $this->assertSame($token, (new CarddavBackend())->getSyncTokenForAddressBook($firstRole['rol_uuid']));
            $this->assertSame($freshComputedAt, $this->getDatabase()->queryPrepared(
                'SELECT cache_computed_at FROM ' . $table . ' WHERE cache_collection_id = ?',
                array($firstRole['rol_uuid'])
            )->fetchColumn());
        });
    }

    /**
     * Test that the plugin schema scripts can be repeated on an already installed table.
     *
     * @testdox The sync table install and update scripts are idempotent
     */
    public function testSyncSchemaScriptsAreIdempotent(): void
    {
        // DDL commits implicitly on MySQL, so leave the transaction started by DatabaseTestCase
        // before changing the schema. The test only verifies the schema scripts and needs no
        // transaction isolation.
        $this->getDatabase()->rollback();

        $script = dirname(__DIR__, 2) . '/db_scripts/install.sql';
        for ($run = 0; $run < 2; ++$run) {
            foreach (Database::getSqlStatementsFromSqlFile($script) as $statement) {
                $this->getDatabase()->queryPrepared($statement);
            }
        }

        $update = simplexml_load_file(dirname(__DIR__, 2) . '/db_scripts/update_1_0.xml');
        $this->assertNotFalse($update);
        for ($run = 0; $run < 2; ++$run) {
            foreach ($update->children() as $step) {
                $sql = Database::prepareSqlAdmidioParameters(trim((string)$step));
                $result = $this->getDatabase()->queryPrepared($sql);
                $this->assertNotFalse($result);
            }
        }

        $this->assertTrue($this->getDatabase()->tableExists(TABLE_PREFIX . '_plugin_dav_sync'));
        $this->assertTrue($this->getDatabase()->tableExists(TABLE_PREFIX . '_plugin_dav_sync_cache'));
    }
}
