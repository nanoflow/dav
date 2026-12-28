<?php
/**
 * DAV principal backend tests.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Integration;

use Admidio\Users\Entity\User;
use AdmidioPlugin\Dav\PrincipalBackend;
use AdmidioPlugin\Dav\Tests\Support\DavTestCase;
use Sabre\DAV\Exception\NotImplemented;
use Sabre\DAV\PropPatch;

require_once dirname(__DIR__) . '/Support/DavTestCase.php';

class PrincipalBackendTest extends DavTestCase
{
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
     * Test principal lookup and listing.
     *
     * @testdox Principals expose login URI, display name and email and skip inactive users
     */
    public function testPrincipalLookupAndListing(): void
    {
        $org = $this->createOrganization('davprinc');
        $viewer = $this->createUser($org, 'davprincipalviewer');
        $target = $this->createUser($org, 'davprincipaltarget');
        $inactive = $this->createUser($org, 'davprincipalinactive', null, false);
        $adminRole = $this->createRole($org, 'Administrators', array(
            'rol_administrator' => 1,
            'rol_all_lists_view' => 1,
        ));
        $memberRole = $this->createRole($org, 'Members');
        $this->getFixture()->assignUserToRole((int)$viewer['usr_id'], (int)$adminRole['rol_id']);
        $this->getFixture()->assignUserToRole((int)$target['usr_id'], (int)$memberRole['rol_id']);
        $this->setProfile($org, $target, array(
            'FIRST_NAME' => 'Alice',
            'LAST_NAME' => 'Müller',
            'EMAIL' => 'alice@example.local',
        ));

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($target, $inactive) {
            $backend = new PrincipalBackend();

            $principal = $backend->getPrincipalByPath($this->principalUri((string)$target['usr_login_name']));
            $this->assertIsArray($principal);
            $this->assertSame($target['usr_uuid'], $principal['id']);
            $this->assertSame('principals/' . $target['usr_login_name'], $principal['uri']);
            $this->assertSame('Alice Müller', $principal['{DAV:}displayname']);
            $this->assertSame('alice@example.local', $principal['{http://sabredav.org/ns}email-address']);

            $caseInsensitive = $backend->getPrincipalByPath('principals/DAVPRINCIPALTARGET');
            $this->assertIsArray($caseInsensitive);
            $this->assertSame($target['usr_uuid'], $caseInsensitive['id']);

            $this->assertNull($backend->getPrincipalByPath($this->principalUri((string)$inactive['usr_login_name'])));
            $this->assertNull($backend->getPrincipalByPath('principals/does-not-exist'));

            $principals = $backend->getPrincipalsByPrefix('principals');
            $uris = array_column($principals, 'uri');
            $this->assertContains('principals/' . $target['usr_login_name'], $uris);
            $this->assertNotContains('principals/' . $inactive['usr_login_name'], $uris);
        });
    }

    /**
     * Test that a principal without an email address does not advertise an empty mailto URI.
     *
     * @testdox A principal without email exposes its account UUID instead of an empty mailto address
     */
    public function testPrincipalWithoutEmailUsesUuidAddress(): void
    {
        $org = $this->createOrganization('davnoemail');
        $viewer = $this->createUser($org, 'davnoemailviewer');
        $target = $this->createUser($org, 'davnoemailtarget');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($target) {
            $principal = (new PrincipalBackend())->getPrincipalByPath($this->principalUri((string)$target['usr_login_name']));

            $this->assertIsArray($principal);
            $this->assertArrayNotHasKey('{http://sabredav.org/ns}email-address', $principal);
            $this->assertSame(array('urn:uuid:' . $target['usr_uuid']), $principal['{DAV:}alternate-URI-set']);
        });
    }

    /**
     * Test the unsupported principal operations and empty group membership.
     *
     * @testdox Unsupported principal operations are refused and group membership is empty
     */
    public function testUnsupportedOperationsAndGroupMembership(): void
    {
        $backend = new PrincipalBackend();
        $propPatch = new PropPatch(array());

        $operations = array(
            'principal update' => function () use ($backend, $propPatch) {
                $backend->updatePrincipal('principals/user', $propPatch);
            },
            'principal search' => function () use ($backend) {
                $backend->searchPrincipals('principals', array('{DAV:}displayname' => 'Alice'));
            },
            'principal lookup by URI' => function () use ($backend) {
                $backend->findByUri('mailto:alice@example.local', 'principals');
            },
            'group member update' => function () use ($backend) {
                $backend->setGroupMemberSet('principals/group', array('principals/user'));
            },
        );

        foreach ($operations as $label => $operation) {
            try {
                $operation();
                $this->fail($label . ' must be refused.');
            } catch (NotImplemented $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }

        $this->assertSame(array(), $backend->getGroupMemberSet('principals/group'));
        $this->assertSame(array(), $backend->getGroupMembership('principals/user'));
    }
}
