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
use AdmidioPlugin\Dav\Tests\Support\DavTestCase;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;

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
