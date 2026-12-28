<?php
/**
 ***********************************************************************************************
 * Dav - the CardDAV/CalDAV endpoint.
 *
 * The whole DAV protocol is answered by this one script: the Admidio bootstrap runs first, then
 * the sabre/dav server takes over and owns the rest of the HTTP response. A request is served
 * under its real path (plugins/dav/modules/dav.php) as well as under the published module path
 * (modules/dav/dav.php), so the base URI is taken from the request instead of being hardcoded.
 *
 * The Admidio bootstrap has already checked that this plugin is installed and enabled for the
 * current organization; the address books and calendars themselves are protected by the DAV
 * basic auth, which runs against the Admidio login of the user in the Authorization header.
 *
 * This script never outputs anything itself: everything before $server->start() only prepares
 * the request, and after it sabre has sent the whole response.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

use Admidio\Infrastructure\Plugins\PluginRegistry;
use AdmidioPlugin\Dav\AddressBookRoot;
use AdmidioPlugin\Dav\AuthBackend;
use AdmidioPlugin\Dav\CalendarBackend;
use AdmidioPlugin\Dav\CalendarRoot;
use AdmidioPlugin\Dav\CarddavBackend;
use AdmidioPlugin\Dav\PrincipalBackend;

use Sabre\CalDAV;
use Sabre\CardDAV;
use Sabre\DAV;
use Sabre\DAVACL;

try {
    require_once(__DIR__ . '/../../../system/common.php');

    // The bootstrap refuses a script of a plugin that is not installed and enabled, and the
    // administrator can also switch the DAV server off on the preference page of this plugin.
    $plugin = PluginRegistry::requireEnabled('dav');
    if ($plugin->getSettingValues()['dav_plugin_enabled'] !== '1') {
        http_response_code(404);
        exit;
    }

    // The sabre/dav library of the plugin, next to its own classes. A missing vendor folder
    // would abort with an uncatchable PHP fatal error, so it is answered with a plain error
    // instead - the DAV client sees an empty 500 and the administrator finds the reason in
    // the error log.
    if (!is_file(__DIR__ . '/../vendor/autoload.php')) {
        error_log('Dav plugin: sabre/dav is not installed - run "composer install" in the plugins/dav folder');
        http_response_code(500);
        exit;
    }
    require_once(__DIR__ . '/../vendor/autoload.php');

    // Under FastCGI, PHP does not translate the Authorization header into PHP_AUTH_USER and
    // PHP_AUTH_PW. The .htaccess of this plugin passes the header through, and here it is taken
    // over from there, so the basic auth of sabre reaches the Admidio login on every setup.
    if (!isset($_SERVER['PHP_AUTH_USER'])) {
        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (stripos($authorization, 'basic ') === 0) {
            $credentials = explode(':', base64_decode((string) substr($authorization, 6)), 2);
            if (count($credentials) === 2) {
                $_SERVER['PHP_AUTH_USER'] = $credentials[0];
                $_SERVER['PHP_AUTH_PW'] = $credentials[1];
            }
        }
    }

    // Backends
    $authBackend = new AuthBackend();
    $principalBackend = new PrincipalBackend();
    $carddavBackend = new CarddavBackend();
    $calendarBackend = new CalendarBackend();

    // Setting up the directory tree. The plugin's root nodes build calendar and address book
    // nodes that calculate their RFC 6578 sync token lazily, when a client asks for it.
    $nodes = [
        new CalDAV\Principal\Collection($principalBackend),
        new CalendarRoot($principalBackend, $calendarBackend),
        new AddressBookRoot($principalBackend, $carddavBackend),
    ];

    // The object tree needs in turn to be passed to the server class. Everything is served by
    // this one script, so its own URL is the base URI of the whole DAV namespace.
    $server = new DAV\Server($nodes);
    $server->setBaseUri($_SERVER['SCRIPT_NAME']);

    // Plugins
    $server->addPlugin(new DAV\Auth\Plugin($authBackend));

    $aclPlugin = new DAVACL\Plugin();
    $server->addPlugin($aclPlugin);

    // CalDAV support
    $server->addPlugin(new CalDAV\Plugin());

    // CardDAV support
    $server->addPlugin(new CardDAV\Plugin());

    // RFC 6578 WebDAV collection sync (sync-collection report and sync-token property)
    $server->addPlugin(new DAV\Sync\Plugin());

    // The debug flag of adm_my_files/config.php switches on the html frontend of sabre/dav, which
    // renders the DAV tree as HTML. It answers GET requests on collections with HTML instead
    // of an error, so $gDebug is meant to be switched off again after debugging.
    if ($gDebug) {
        $server->addPlugin(new DAV\Browser\Plugin());
    }

    // And off we go!
    $server->start();
} catch (Throwable $e) {
    // A DAV client must not be served an HTML error page: the answer stays an empty body with
    // the HTTP status of the failure, and the details go into the error log only.
    error_log('Dav plugin: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
    }
}
