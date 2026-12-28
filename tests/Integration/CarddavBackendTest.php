<?php
/**
 * CardDAV backend tests.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Integration;

use Admidio\Roles\Entity\Role;
use AdmidioPlugin\Dav\CarddavBackend;
use AdmidioPlugin\Dav\Tests\Support\DavTestCase;
use Sabre\CardDAV\Plugin;
use Sabre\DAV\Exception\NotImplemented;

require_once dirname(__DIR__) . '/Support/DavTestCase.php';

/**
 * Carddav backend with a fixed set of plugin settings.
 */
final class ConfiguredCarddavBackend extends CarddavBackend
{
    /**
     * @param array<string,mixed> $settings Values normally returned by the plugin registry
     */
    public function __construct(private readonly array $settings)
    {
    }

    /**
     * Return the configured plugin settings without reading the registry.
     * @return array<string,mixed>
     */
    protected function getSettingValues(): array
    {
        return $this->settings;
    }
}

class CarddavBackendTest extends DavTestCase
{
    /**
     * Test the address books of a user with a visible and a hidden role.
     *
     * @testdox Address books contain the combined book and the visible role books only
     */
    public function testAddressBooksForUser(): void
    {
        $org = $this->createOrganization('davcard1');
        $viewer = $this->createUser($org, 'davcardviewer');
        $viewableRole = $this->createRole($org, 'Members &amp; Friends', array(), Role::VIEW_LOGIN_USERS, 'Contacts &amp; more');
        $hiddenRole = $this->createRole($org, 'Hidden members', array(), Role::VIEW_NOBODY);
        $eventRole = $this->createEventRole($org, 'Event participants');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($viewer, $viewableRole, $hiddenRole, $eventRole) {
            $backend = new ConfiguredCarddavBackend(array(
                'dav_combined_addressbook_enabled' => true,
                'dav_addressbook_roles' => array(),
            ));
            $addressBooks = $backend->getAddressBooksForUser($this->principalUri((string)$viewer['usr_login_name']));

            $this->assertGreaterThanOrEqual(2, count($addressBooks));
            $this->assertSame(CarddavBackend::COMBINED_ADDRESSBOOK_URI, $addressBooks[0]['id']);
            $this->assertSame(CarddavBackend::COMBINED_ADDRESSBOOK_URI, $addressBooks[0]['uri']);
            $this->assertSame('principals/' . $viewer['usr_login_name'], $addressBooks[0]['principaluri']);
            $this->assertNotSame('', $addressBooks[0]['{DAV:}displayname']);

            $roleBook = array_values(array_filter($addressBooks, static fn(array $book): bool => $book['id'] === $viewableRole['rol_uuid']));
            $this->assertCount(1, $roleBook);
            $this->assertSame('Members & Friends', $roleBook[0]['{DAV:}displayname']);
            $this->assertSame('Contacts & more', $roleBook[0]['{' . Plugin::NS_CARDDAV . '}addressbook-description']);
            $this->assertNotContains($hiddenRole['rol_uuid'], array_column($addressBooks, 'id'));
            $this->assertNotContains($eventRole['rol_uuid'], array_column($addressBooks, 'id'));
        });
    }

    /**
     * Test unknown, inactive and role-less users receive no address books.
     *
     * @testdox Unknown, inactive and role-less users receive no address books
     */
    public function testUsersWithoutAddressBooks(): void
    {
        $org = $this->createOrganization('davcard0');
        $inactive = $this->createUser($org, 'davcardinactive', null, false);
        $roleless = $this->createUser($org, 'davcardroleless');
        $target = $this->createUser($org, 'davcardtarget');
        $role = $this->createRole($org, 'Members', array(), Role::VIEW_NOBODY);
        $this->getFixture()->assignUserToRole((int)$target['usr_id'], (int)$role['rol_id']);

        $this->withCurrentUser($roleless['user'], (int)$org['org_id'], true, function () use ($inactive, $roleless, $target) {
            $backend = new CarddavBackend();
            $this->assertSame(array(), $backend->getAddressBooksForUser('principals/does-not-exist'));
            $this->assertSame(array(), $backend->getAddressBooksForUser($this->principalUri((string)$inactive['usr_login_name'])));
            $this->assertSame(array(), $backend->getAddressBooksForUser($this->principalUri((string)$roleless['usr_login_name'])));
            $this->assertSame(array(), $backend->getCards(CarddavBackend::COMBINED_ADDRESSBOOK_URI));
            $this->assertFalse($backend->getCard(CarddavBackend::COMBINED_ADDRESSBOOK_URI, $target['usr_uuid'] . '.vcf'));
        });
    }

    /**
     * Test the combined address book switch and the configured role selection.
     *
     * @testdox The combined book and the role selection follow the plugin settings
     */
    public function testAddressBookSettings(): void
    {
        $org = $this->createOrganization('davcard2');
        $viewer = $this->createUser($org, 'davcard2viewer');
        $firstRole = $this->createRole($org, 'First role');
        $secondRole = $this->createRole($org, 'Second role');

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($viewer, $firstRole, $secondRole) {
            $backend = new ConfiguredCarddavBackend(array(
                'dav_combined_addressbook_enabled' => false,
                'dav_addressbook_roles' => array((int)$firstRole['rol_id']),
            ));
            $addressBooks = $backend->getAddressBooksForUser($this->principalUri((string)$viewer['usr_login_name']));

            $this->assertCount(1, $addressBooks);
            $this->assertSame($firstRole['rol_uuid'], $addressBooks[0]['id']);
            $this->assertNotContains(CarddavBackend::COMBINED_ADDRESSBOOK_URI, array_column($addressBooks, 'id'));
            $this->assertNotContains($secondRole['rol_uuid'], array_column($addressBooks, 'id'));

            $allRoles = new ConfiguredCarddavBackend(array(
                'dav_combined_addressbook_enabled' => false,
                'dav_addressbook_roles' => array(),
            ));
            $this->assertCount(2, $allRoles->getAddressBooksForUser($this->principalUri((string)$viewer['usr_login_name'])));
        });
    }

    /**
     * Test cards, direct card reads and the combined address book.
     *
     * @testdox Cards are the members of offered roles and direct reads enforce membership
     */
    public function testCardsAndDirectCardReads(): void
    {
        $org = $this->createOrganization('davcard3');
        $viewer = $this->createUser($org, 'davcard3viewer');
        $member = $this->createUser($org, 'davcard3member');
        $outsider = $this->createUser($org, 'davcard3outsider');
        $firstRole = $this->createRole($org, 'First role', array(), Role::VIEW_LOGIN_USERS);
        $secondRole = $this->createRole($org, 'Second role', array(), Role::VIEW_LOGIN_USERS, 'Second contacts');
        $hiddenRole = $this->createRole($org, 'Hidden role', array(), Role::VIEW_NOBODY);
        $fixture = $this->getFixture();
        $fixture->assignUserToRole((int)$member['usr_id'], (int)$firstRole['rol_id']);
        $fixture->assignUserToRole((int)$outsider['usr_id'], (int)$secondRole['rol_id']);

        $this->withCurrentUser($viewer['user'], (int)$org['org_id'], true, function () use ($member, $outsider, $firstRole, $secondRole, $hiddenRole) {
            $backend = new CarddavBackend();
            $memberUri = $member['usr_uuid'] . '.vcf';
            $outsiderUri = $outsider['usr_uuid'] . '.vcf';

            $cards = $backend->getCards((string)$firstRole['rol_uuid']);
            $this->assertCount(1, $cards);
            $this->assertSame($memberUri, $cards[0]['uri']);
            $this->assertStringContainsString('BEGIN:VCARD', $cards[0]['carddata']);
            $this->assertStringContainsString('NICKNAME:davcard3member', $cards[0]['carddata']);
            $this->assertStringContainsString('UID:urn:uuid:' . $member['usr_uuid'], $cards[0]['carddata']);
            $this->assertGreaterThan(0, $cards[0]['lastmodified']);

            $card = $backend->getCard((string)$firstRole['rol_uuid'], $memberUri);
            $this->assertIsArray($card);
            $this->assertSame($memberUri, $card['uri']);
            $this->assertFalse($backend->getCard((string)$firstRole['rol_uuid'], $outsiderUri));
            $this->assertFalse($backend->getCard((string)$firstRole['rol_uuid'], 'not-a-user.vcf'));
            $this->assertFalse($backend->getCard((string)$hiddenRole['rol_uuid'], $memberUri));
            $this->assertSame(array(), $backend->getCards('not-an-addressbook'));

            $multiple = $backend->getMultipleCards((string)$firstRole['rol_uuid'], array($memberUri, $outsiderUri));
            $this->assertCount(2, $multiple);
            $this->assertIsArray($multiple[0]);
            $this->assertFalse($multiple[1]);

            $combined = $backend->getCards(CarddavBackend::COMBINED_ADDRESSBOOK_URI);
            $this->assertCount(2, $combined);
            $combinedUris = array_column($combined, 'uri');
            sort($combinedUris);
            $expectedUris = array($memberUri, $outsiderUri);
            sort($expectedUris);
            $this->assertSame($expectedUris, $combinedUris);
            $this->assertIsArray($backend->getCard(CarddavBackend::COMBINED_ADDRESSBOOK_URI, $outsiderUri));
            $this->assertFalse($backend->getCard(CarddavBackend::COMBINED_ADDRESSBOOK_URI, 'not-a-user.vcf'));
            $this->assertFalse($backend->getCard(CarddavBackend::COMBINED_ADDRESSBOOK_URI, '00000000-0000-0000-0000-000000000000.vcf'));
        });
    }

    /**
     * Test the read-only contract of the CardDAV backend.
     *
     * @testdox The CardDAV backend refuses every write operation
     */
    public function testWriteOperationsAreNotImplemented(): void
    {
        $backend = new CarddavBackend();
        $propPatch = new \Sabre\DAV\PropPatch(array());

        $operations = array(
            'address book update' => function () use ($backend, $propPatch) {
                $backend->updateAddressBook('addressbook', $propPatch);
            },
            'address book creation' => function () use ($backend) {
                $backend->createAddressBook('principals/user', 'addressbook', array());
            },
            'address book deletion' => function () use ($backend) {
                $backend->deleteAddressBook('addressbook');
            },
            'card creation' => function () use ($backend) {
                $backend->createCard('addressbook', 'card.vcf', 'BEGIN:VCARD');
            },
            'card update' => function () use ($backend) {
                $backend->updateCard('addressbook', 'card.vcf', 'BEGIN:VCARD');
            },
            'card deletion' => function () use ($backend) {
                $backend->deleteCard('addressbook', 'card.vcf');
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
    }
}
