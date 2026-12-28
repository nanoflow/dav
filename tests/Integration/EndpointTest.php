<?php
/**
 * Endpoint protocol gating tests.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Integration;

use AdmidioPlugin\Dav\AddressBookRoot;
use AdmidioPlugin\Dav\CalendarRoot;
use AdmidioPlugin\Dav\DavEndpoint;
use AdmidioPlugin\Dav\DavSchedulePlugin;
use AdmidioPlugin\Dav\Tests\Support\DavTestCase;
use Sabre\CalDAV\Plugin as CalDAVPlugin;
use Sabre\CardDAV\Plugin as CardDAVPlugin;
use Sabre\DAV\Browser\Plugin as BrowserPlugin;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Server;

require_once dirname(__DIR__) . '/Support/DavTestCase.php';

class EndpointTest extends DavTestCase
{
    /**
     * Assert that a node path exists in the server tree and has the expected class.
     *
     * @param Server $server Configured DAV server
     * @param string $path Tree path
     * @param string $expectedClass Expected node class
     * @return void
     */
    private function assertNode(Server $server, string $path, string $expectedClass): void
    {
        $this->assertInstanceOf($expectedClass, $server->tree->getNodeForPath($path));
    }

    /**
     * Assert that a node path does not exist in the server tree.
     *
     * @param Server $server Configured DAV server
     * @param string $path Tree path
     * @return void
     */
    private function assertNoNode(Server $server, string $path): void
    {
        try {
            $server->tree->getNodeForPath($path);
            $this->fail('Expected node "' . $path . '" to be absent.');
        } catch (NotFound $exception) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * Test that no server is created when both protocols are disabled.
     *
     * @testdox The endpoint is disabled when both CardDAV and CalDAV are off
     */
    public function testBothProtocolsDisabled(): void
    {
        $settings = array('dav_carddav_enabled' => false, 'dav_caldav_enabled' => false);

        $this->assertFalse(DavEndpoint::isEnabled($settings));
        $this->assertFalse(DavEndpoint::isEnabled(array()));
        $this->assertNull(DavEndpoint::createServer($settings, '/dav/'));
    }

    /**
     * Test that only the CardDAV tree and plugin are registered when CalDAV is off.
     *
     * @testdox CardDAV only exposes address books and hides calendars
     */
    public function testCardDavOnly(): void
    {
        $server = DavEndpoint::createServer(array(
            'dav_carddav_enabled' => true,
            'dav_caldav_enabled' => false,
            'dav_browser_enabled' => false
        ), '/dav/');
        $this->assertInstanceOf(Server::class, $server);
        $this->assertNode($server, 'addressbooks', AddressBookRoot::class);
        $this->assertNoNode($server, 'calendars');
        $this->assertInstanceOf(CardDAVPlugin::class, $server->getPlugin('carddav'));
        $this->assertNull($server->getPlugin('caldav'));
        $this->assertNotNull($server->getPlugin('sync'));
        $this->assertNull($server->getPlugin('browser'));
    }

    /**
     * Test that only the CalDAV tree and plugin are registered when CardDAV is off.
     *
     * @testdox CalDAV only exposes calendars and hides address books
     */
    public function testCalDavOnly(): void
    {
        $server = DavEndpoint::createServer(array(
            'dav_carddav_enabled' => false,
            'dav_caldav_enabled' => true,
            'dav_browser_enabled' => true
        ), '/dav/');
        $this->assertInstanceOf(Server::class, $server);
        $this->assertNode($server, 'calendars', CalendarRoot::class);
        $this->assertNoNode($server, 'addressbooks');
        $this->assertInstanceOf(CalDAVPlugin::class, $server->getPlugin('caldav'));
        $this->assertNull($server->getPlugin('carddav'));
        $this->assertInstanceOf(BrowserPlugin::class, $server->getPlugin('browser'));
    }

    /**
     * Test that the scheduling plugin is only registered when responses are enabled.
     *
     * @testdox The scheduling plugin is only part of CalDAV when participation responses are enabled
     */
    public function testSchedulingPluginOnlyWhenEnabled(): void
    {
        $baseSettings = array(
            'dav_carddav_enabled' => false,
            'dav_caldav_enabled' => true,
            'dav_browser_enabled' => false
        );

        $withoutScheduling = DavEndpoint::createServer($baseSettings, '/dav/');
        $this->assertInstanceOf(Server::class, $withoutScheduling);
        $this->assertNull($withoutScheduling->getPlugin('caldav-schedule'));

        $withScheduling = DavEndpoint::createServer(
            array_merge($baseSettings, array('dav_caldav_scheduling_enabled' => true)),
            '/dav/'
        );
        $this->assertInstanceOf(Server::class, $withScheduling);
        $this->assertInstanceOf(DavSchedulePlugin::class, $withScheduling->getPlugin('caldav-schedule'));
    }

    /**
     * Test that both protocol trees are registered when both are enabled.
     *
     * @testdox Enabling both protocols exposes calendars and address books
     */
    public function testBothProtocolsEnabled(): void
    {
        $server = DavEndpoint::createServer(array(
            'dav_carddav_enabled' => true,
            'dav_caldav_enabled' => true,
            'dav_browser_enabled' => false
        ), '/dav/');
        $this->assertInstanceOf(Server::class, $server);
        $this->assertNode($server, 'calendars', CalendarRoot::class);
        $this->assertNode($server, 'addressbooks', AddressBookRoot::class);
        $this->assertInstanceOf(CalDAVPlugin::class, $server->getPlugin('caldav'));
        $this->assertInstanceOf(CardDAVPlugin::class, $server->getPlugin('carddav'));
        $this->assertNotNull($server->getPlugin('auth'));
        $this->assertNotNull($server->getPlugin('acl'));
    }
}
