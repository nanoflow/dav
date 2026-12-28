<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CalDAV;
use Sabre\CardDAV;
use Sabre\DAV;
use Sabre\DAVACL;

/**
 * Builds the sabre/dav server for the endpoint according to the plugin settings.
 */
final class DavEndpoint
{
    /**
     * The class only offers static methods and must not be instantiated.
     */
    private function __construct()
    {
    }

    /**
     * Whether at least one DAV protocol is enabled in the settings.
     *
     * @param array<string,mixed> $settings Plugin setting values
     * @return bool True if CardDAV or CalDAV is enabled
     */
    public static function isEnabled(array $settings): bool
    {
        return (bool)($settings['dav_carddav_enabled'] ?? false)
            || (bool)($settings['dav_caldav_enabled'] ?? false);
    }

    /**
     * Create the sabre/dav server with the collections and plugins enabled in the settings.
     *
     * @param array<string,mixed> $settings Plugin setting values
     * @param string $baseUri Base URI of the DAV endpoint
     * @return DAV\Server|null Configured server, or null if no protocol is enabled
     */
    public static function createServer(array $settings, string $baseUri): ?DAV\Server
    {
        if (!self::isEnabled($settings)) {
            return null;
        }

        $carddavEnabled = (bool)($settings['dav_carddav_enabled'] ?? false);
        $caldavEnabled = (bool)($settings['dav_caldav_enabled'] ?? false);
        $schedulingEnabled = $caldavEnabled && (bool)($settings['dav_caldav_scheduling_enabled'] ?? false);
        $browserEnabled = (bool)($settings['dav_browser_enabled'] ?? false);

        $authBackend = new AuthBackend();
        $principalBackend = new PrincipalBackend();
        $carddavBackend = new CarddavBackend();
        $calendarBackend = new CalendarBackend();

        // Setting up the directory tree. The plugin's root nodes build calendar and address book
        // nodes that calculate their RFC 6578 sync token lazily, when a client asks for it. Only
        // the enabled protocol families are part of the tree.
        $nodes = [new CalDAV\Principal\Collection($principalBackend)];
        if ($caldavEnabled) {
            $nodes[] = new CalendarRoot($principalBackend, $calendarBackend);
        }
        if ($carddavEnabled) {
            $nodes[] = new AddressBookRoot($principalBackend, $carddavBackend);
        }

        $server = new DAV\Server($nodes);
        $server->setBaseUri($baseUri);
        $server->addPlugin(new DAV\Auth\Plugin($authBackend));
        $server->addPlugin(new DAVACL\Plugin());

        if ($caldavEnabled) {
            $server->addPlugin(new CalDAV\Plugin());
            if ($schedulingEnabled) {
                $server->addPlugin(new DavSchedulePlugin());
            }
        }
        if ($carddavEnabled) {
            $server->addPlugin(new CardDAV\Plugin());
        }

        // RFC 6578 WebDAV collection sync (sync-collection report and sync-token property)
        $server->addPlugin(new DAV\Sync\Plugin());

        // The HTML view shows the DAV tree in a browser. POST is disabled because the server is read-only;
        // scheduling replies are handled by the scheduling plugin on the explicit outbox node.
        if ($browserEnabled) {
            $server->addPlugin(new DAV\Browser\Plugin(false));
        }

        return $server;
    }
}
