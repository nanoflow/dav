<?php
/**
 * Database-backed tests for the DAV backend helper trait.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Integration;

use AdmidioPlugin\Dav\BackendFunctions;
use AdmidioPlugin\Dav\Tests\Support\DavTestCase;
use Admidio\Users\Entity\User;

require_once dirname(__DIR__) . '/Support/DavTestCase.php';

/**
 * Probe exposing the protected helper methods of the trait.
 */
final class BackendFunctionsProbe
{
    use BackendFunctions;

    /**
     * @param string $login
     * @return int
     */
    public function userId(string $login): int
    {
        return $this->getUserId($login);
    }

    /**
     * @param string $login
     * @return User|null
     */
    public function userByLogin(string $login): ?User
    {
        return $this->getUserByLoginName($login);
    }

    /**
     * @param string $uuid
     * @return int
     */
    public function roleId(string $uuid): int
    {
        return $this->getRoleId($uuid);
    }
}

class BackendFunctionsIntegrationTest extends DavTestCase
{
    /**
     * Test database lookups by login name and role UUID.
     *
     * @testdox Login names are looked up case-insensitively and unknown users or roles are not found
     */
    public function testDatabaseLookups(): void
    {
        $org = $this->createOrganization('davfunc1');
        $active = $this->createUser($org, 'davfuncactive');
        $inactive = $this->createUser($org, 'davfuncinactive', null, false);
        $role = $this->createRole($org, 'Contacts');

        $this->withOrganization((int)$org['org_id'], function () use ($active, $inactive, $role) {
            $probe = new BackendFunctionsProbe();

            $this->assertSame((int)$active['usr_id'], $probe->userId('DAVFUNCACTIVE'));
            $this->assertSame((int)$active['usr_id'], $probe->userId('davfuncactive'));
            $this->assertSame(0, $probe->userId('does-not-exist'));
            $this->assertSame(0, $probe->userId(''));

            $found = $probe->userByLogin('DavFuncActive');
            $this->assertInstanceOf(User::class, $found);
            $this->assertSame((int)$active['usr_id'], (int)$found->getValue('usr_id'));
            $this->assertNull($probe->userByLogin('davfuncinactive'));
            $this->assertNull($probe->userByLogin('does-not-exist'));

            $this->assertSame((int)$role['rol_id'], $probe->roleId((string)$role['rol_uuid']));
            $this->assertSame(0, $probe->roleId('00000000-0000-0000-0000-000000000000'));
        });
    }
}
