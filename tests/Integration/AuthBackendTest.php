<?php
/**
 * DAV basic-authentication backend tests.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Integration;

use AdmidioPlugin\Dav\AuthBackend;
use AdmidioPlugin\Dav\DavEndpoint;
use AdmidioPlugin\Dav\Tests\Support\DavTestCase;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Sabre\DAV\Server;

require_once dirname(__DIR__) . '/Support/DavTestCase.php';

/**
 * Auth backend with the protected validation method exposed.
 */
final class AuthBackendProbe extends AuthBackend
{
    /**
     * @param string $username
     * @param string $password
     * @return bool
     */
    public function validate(string $username, string $password): bool
    {
        return $this->validateUserPass($username, $password);
    }
}

class AuthBackendTest extends DavTestCase
{
    /**
     * The password used by the authentication tests.
     */
    private const PASSWORD = 'valid-password-42';

    /**
     * Create an organization, a login user and its membership role.
     *
     * @return array{org: array<string,mixed>, user: array<string,mixed>}
     */
    private function authenticationContext(): array
    {
        $org = $this->createOrganization('davauth1');
        $role = $this->createRole($org, 'Members');
        $user = $this->createUser($org, 'davauthuser', self::PASSWORD);
        $this->getFixture()->assignUserToRole((int)$user['usr_id'], (int)$role['rol_id']);

        return array('org' => $org, 'user' => $user);
    }

    /**
     * Test a successful login and the resulting request user context.
     *
     * @testdox Valid credentials authenticate and become the current DAV user
     */
    public function testValidCredentialsAuthenticate(): void
    {
        $context = $this->authenticationContext();
        $org = $context['org'];
        $user = $context['user'];

        $this->withCurrentUser($user['user'], (int)$org['org_id'], true, function () use ($user) {
            $authenticated = (new AuthBackendProbe())->validate('DAVAUTHUSER', self::PASSWORD);

            $this->assertTrue($authenticated);
            $this->assertSame((int)$user['usr_id'], (int)$GLOBALS['gCurrentUserId']);
            $this->assertSame($user['usr_uuid'], $GLOBALS['gCurrentUserUUID']);
            $this->assertSame($user['usr_uuid'], $GLOBALS['gCurrentUser']->getValue('usr_uuid', 'database'));

            $request = new Request('GET', '/dav/');
            $request->setHeader('Authorization', 'Basic ' . base64_encode('DAVAUTHUSER:' . self::PASSWORD));
            $result = (new AuthBackend())->check($request, new Response());
            $this->assertTrue($result[0]);
            $this->assertSame('principals/' . $user['usr_login_name'], $result[1]);
        });
    }

    /**
     * Return the active demo users with a login and their password hash from the demo SQL dump.
     *
     * @return array<string,array{usr_id:int,login:string,hash:string}> Demo users keyed by login name
     */
    private function readActiveDemoUsers(): array
    {
        $sql = (string)file_get_contents(dirname(__DIR__, 4) . '/demo_data/admidio-mysql.sql');
        $this->assertNotSame('', $sql);
        $this->assertSame(1, preg_match('/INSERT INTO `%PREFIX%_users` \([^)]*\) VALUES\s*(.*?);\s/s', $sql, $matches));

        $users = array();
        foreach (preg_split('/\r?\n/', $matches[1]) as $line) {
            if (!preg_match("/^\((\d+), '[^']+', (NULL|'[^']*'), (NULL|'[^']*'),/", $line, $columns)
                || !preg_match("/,\s*(\d+),\s*(?:NULL|'[^']*')\)[,;]$/", $line, $valid)
            ) {
                continue;
            }
            $login = trim($columns[2], "'");
            $hash = trim($columns[3], "'");
            if ($login === '' || $login === 'NULL' || $hash === '' || $hash === 'NULL' || (int)$valid[1] !== 1) {
                continue;
            }
            $users[$login] = array(
                'usr_id' => (int)$columns[1],
                'login' => $login,
                'hash' => $hash
            );
        }

        return $users;
    }

    /**
     * Test that every active user of the demo data can authenticate at the DAV endpoint.
     *
     * @testdox Every active demo user authenticates with the demo password
     */
    public function testDemoUsersCanAuthenticate(): void
    {
        $demoUsers = $this->readActiveDemoUsers();
        $this->assertNotEmpty($demoUsers);
        $this->assertArrayHasKey('admin', $demoUsers);
        $this->assertArrayHasKey('Demo', $demoUsers);
        $this->assertArrayHasKey('Chairman', $demoUsers);
        $this->assertArrayHasKey('Member', $demoUsers);

        $fixture = $this->getFixture();
        $role = $fixture->createAndSaveRole('Demo members', 1);
        $database = $this->getDatabase();

        foreach ($demoUsers as $demoUser) {
            $login = $demoUser['login'];
            $userId = (int)$database->queryPrepared(
                'SELECT usr_id FROM ' . TBL_USERS . ' WHERE usr_login_name = ?',
                array($login)
            )->fetchColumn();

            if ($userId === 0) {
                $created = $this->createUser(array('org_id' => 1), $login, self::PASSWORD);
                $userId = (int)$created['usr_id'];
            }

            $fixture->assignUserToRole($userId, (int)$role['rol_id']);
            $database->queryPrepared(
                'UPDATE ' . TBL_USERS . '
                    SET usr_password = ?, usr_valid = true, usr_number_invalid = 0,
                        usr_date_invalid = NULL, usr_tfa_secret = NULL
                  WHERE usr_id = ?',
                array($demoUser['hash'], $userId)
            );
            $this->assertTrue(password_verify('Admidio', $demoUser['hash']));
        }

        $contextUser = $this->loadUserInOrganization(1, 1);
        $this->withCurrentUser($contextUser, 1, true, function () use ($demoUsers) {
            foreach ($demoUsers as $demoUser) {
                $server = DavEndpoint::createServer(array(
                    'dav_carddav_enabled' => true,
                    'dav_caldav_enabled' => true,
                    'dav_browser_enabled' => false
                ), '/dav/');
                $this->assertInstanceOf(Server::class, $server);

                $request = new Request('PROPFIND', '/dav/principals/' . $demoUser['login'] . '/');
                $request->setBaseUrl('/dav/');
                $request->setHeader('Depth', '0');
                $request->setHeader('Authorization', 'Basic ' . base64_encode($demoUser['login'] . ':Admidio'));
                $request->setHeader('Content-Type', 'application/xml; charset=utf-8');
                $request->setBody(
                    '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:displayname/></d:prop></d:propfind>'
                );
                $response = new Response();
                $server->httpRequest = $request;
                $server->httpResponse = $response;
                $server->invokeMethod($request, $response, false);

                $this->assertSame(
                    207,
                    $response->getStatus(),
                    'Demo user "' . $demoUser['login'] . '" must authenticate: ' . $response->getBody()
                );
            }
        });
    }

    /**
     * Test wrong credentials, unknown users and inactive users.
     *
     * @testdox Wrong credentials, unknown users and inactive users are rejected
     */
    public function testInvalidCredentialsAreRejected(): void
    {
        $context = $this->authenticationContext();
        $org = $context['org'];
        $user = $context['user'];
        $inactive = $this->createUser($org, 'davauthinactive', null, false);
        $this->getFixture()->assignUserToRole((int)$inactive['usr_id'], (int)$this->createRole($org, 'Inactive members')['rol_id']);

        $this->withCurrentUser($user['user'], (int)$org['org_id'], true, function () use ($user, $inactive) {
            $backend = new AuthBackendProbe();

            $this->assertFalse($backend->validate('davauthuser', 'wrong-password'));
            $this->assertGreaterThan(0, (int)$this->getDatabase()->queryPrepared(
                'SELECT usr_number_invalid FROM ' . TBL_USERS . ' WHERE usr_id = ?',
                array((int)$user['usr_id'])
            )->fetchColumn());

            $this->assertFalse($backend->validate('does-not-exist', self::PASSWORD));
            $this->assertFalse($backend->validate((string)$inactive['usr_login_name'], self::PASSWORD));
        });
    }
}
