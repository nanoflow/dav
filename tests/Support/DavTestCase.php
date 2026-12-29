<?php
/**
 * Shared fixtures for the DAV plugin integration tests.
 *
 * The plugin classes are loaded directly because the plugin namespace is not part of the core
 * autoloader in a development checkout. The test data is created through the core entities, like
 * the requests of a real Admidio installation would create it.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Support;

use Admidio\Categories\Entity\Category;
use Admidio\Events\Entity\Event;
use Admidio\Roles\Entity\Role;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\Users\Entity\User;

// The DAV backends use the sabre/dav library of the plugin.
$pluginAutoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
if (!is_file($pluginAutoload)) {
    throw new \RuntimeException('The sabre/dav library of the DAV plugin is missing - run "composer install" in plugins/dav.');
}
require_once $pluginAutoload;
require_once dirname(__DIR__, 2) . '/src/BackendFunctions.php';
require_once dirname(__DIR__, 2) . '/src/EventRecord.php';
require_once dirname(__DIR__, 2) . '/src/SyncState.php';
require_once dirname(__DIR__, 2) . '/src/AuthBackend.php';
require_once dirname(__DIR__, 2) . '/src/PrincipalBackend.php';
require_once dirname(__DIR__, 2) . '/src/CarddavBackend.php';
require_once dirname(__DIR__, 2) . '/src/EventSchedulingService.php';
require_once dirname(__DIR__, 2) . '/src/CalendarBackend.php';
require_once dirname(__DIR__, 2) . '/src/AddressBookNode.php';
require_once dirname(__DIR__, 2) . '/src/AddressBookHome.php';
require_once dirname(__DIR__, 2) . '/src/AddressBookRoot.php';
require_once dirname(__DIR__, 2) . '/src/CalendarNode.php';
require_once dirname(__DIR__, 2) . '/src/CalendarHome.php';
require_once dirname(__DIR__, 2) . '/src/CalendarRoot.php';
require_once dirname(__DIR__, 2) . '/src/ScheduleInboxNode.php';
require_once dirname(__DIR__, 2) . '/src/DavSchedulePlugin.php';
require_once dirname(__DIR__, 2) . '/src/DavEndpoint.php';
require_once dirname(__DIR__, 2) . '/src/Presenter/DavPreferencesPresenter.php';

abstract class DavTestCase extends DatabaseTestCase
{
    use PermissionContext;

    /**
     * The process time zone from before the test, restored after it.
     * @var mixed
     */
    private mixed $previousTimezone = null;

    /**
     * Set a deterministic time zone for the DAV export service.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimezone = $GLOBALS['gTimezone'] ?? null;
        $GLOBALS['gTimezone'] = 'UTC';
    }

    /**
     * Restore the previous time zone and roll back the test transaction.
     * @return void
     */
    protected function tearDown(): void
    {
        if ($this->previousTimezone === null) {
            unset($GLOBALS['gTimezone']);
        } else {
            $GLOBALS['gTimezone'] = $this->previousTimezone;
        }

        parent::tearDown();
    }

    /**
     * Create the fixture builder for this test.
     * @return AdmidioTestFixture
     */
    protected function getFixture(): AdmidioTestFixture
    {
        return new AdmidioTestFixture($this->getDatabase());
    }

    /**
     * Create an organization with the default preferences the DAV backends read.
     *
     * The sync cache is disabled by default so tests that change Admidio data see the new state
     * in the next sync call. Cache tests enable it explicitly on the returned organization.
     *
     * @param string $shortName Unique organization short name, at most ten characters
     * @return array<string,mixed>
     */
    protected function createOrganization(string $shortName): array
    {
        $fixture = $this->getFixture();
        $org = $fixture->createAndSaveOrganization('DAV ' . $shortName, $shortName);
        $fixture->seedDefaultPreferences((int)$org['org_id']);
        $this->settingsOf((int)$org['org_id'])->set('dav_sync_max_staleness_minutes', '0');

        return $org;
    }

    /**
     * Create a user account with an optional password and validity flag.
     *
     * @param array<string,mixed> $org Organization record
     * @param string $login Login name
     * @param string|null $password Plain password for authentication tests
     * @param bool $valid Whether the account is active
     * @return array<string,mixed> Fixture data plus the loaded User entity
     */
    protected function createUser(array $org, string $login, ?string $password = null, bool $valid = true): array
    {
        $fixture = $this->getFixture();
        $data = $fixture->createAndSaveUser($login, $login . '@example.local', (int)$org['org_id']);
        $fixture->setUserValidity((int)$data['usr_id'], $valid);
        $data['user'] = $this->loadUserInOrganization((int)$data['usr_id'], (int)$org['org_id']);
        $data['usr_valid'] = $valid;

        if ($password !== null) {
            $this->withCurrentUser($data['user'], (int)$org['org_id'], true, function () use ($data, $password): void {
                $user = new User($this->getDatabase(), $GLOBALS['gProfileFields'], (int)$data['usr_id']);
                $user->saveChangesWithoutRights();
                $user->setPassword($password);
                $user->save();
            });
        }

        return $data;
    }

    /**
     * Create a role that is visible as an address book.
     *
     * @param array<string,mixed> $org Organization record
     * @param string $name Role name
     * @param array<string,int> $rights Additional role rights
     * @param int $profileView Value of rol_view_members_profiles
     * @param string $description Role description
     * @return array<string,mixed>
     */
    protected function createRole(
        array $org,
        string $name,
        array $rights = array(),
        int $profileView = Role::VIEW_LOGIN_USERS,
        string $description = ''
    ): array {
        $role = $this->getFixture()->createAndSaveRoleWithRights($name, (int)$org['org_id'], $rights);
        $this->withOrganization((int)$org['org_id'], function () use ($role, $profileView, $description): void {
            $roleEntity = new Role($this->getDatabase(), (int)$role['rol_id']);
            $roleEntity->saveChangesWithoutRights();
            $roleEntity->setValue('rol_view_members_profiles', $profileView);
            $roleEntity->setValue('rol_description', $description);
            $roleEntity->save();
        });
        $role['rol_description'] = $description;

        return $role;
    }

    /**
     * Create an event participation role in the EVENTS role category.
     *
     * @param array<string,mixed> $org Organization record
     * @param string $name Role name
     * @return array<string,mixed>
     */
    protected function createEventRole(array $org, string $name = 'Event participants'): array
    {
        $category = new Category($this->getDatabase());
        $category->saveChangesWithoutRights();
        $category->setValue('cat_name', 'Events');
        $category->setValue('cat_name_intern', 'EVENTS');
        $category->setValue('cat_type', 'ROL');
        $category->setValue('cat_org_id', (int)$org['org_id']);
        $category->save();

        $role = $this->getFixture()->createAndSaveRoleInCategory($name, (int)$category->getValue('cat_id'));
        $this->withOrganization((int)$org['org_id'], function () use ($role): void {
            $roleEntity = new Role($this->getDatabase(), (int)$role['rol_id']);
            $roleEntity->saveChangesWithoutRights();
            $roleEntity->setValue('rol_view_members_profiles', Role::VIEW_LOGIN_USERS);
            $roleEntity->save();
        });

        return $role;
    }

    /**
     * Create an event category and optionally restrict who may view it.
     *
     * @param array<string,mixed> $org Organization record
     * @param string $name Category name
     * @param array<int,int> $viewRoleIds Roles that may view the category, or an empty array for all
     * @return array<string,mixed>
     */
    protected function createEventCategory(array $org, string $name = 'Calendar', array $viewRoleIds = array()): array
    {
        $category = $this->getFixture()->createAndSaveCategory($name, 'EVT', (int)$org['org_id']);
        if ($viewRoleIds !== array()) {
            $rights = new RolesRights($this->getDatabase(), 'category_view', (int)$category['cat_id']);
            $rights->saveRoles($viewRoleIds);
        }

        return $category;
    }

    /**
     * Create a standalone event in a category as the given user.
     *
     * @param array<string,mixed> $org Organization record
     * @param array<string,mixed> $user User fixture with the loaded User entity
     * @param array<string,mixed> $category Event category
     * @param string $headline Event title
     * @param string $begin Start date and time
     * @param string $end End date and time
     * @return Event
     */
    protected function createEvent(
        array $org,
        array $user,
        array $category,
        string $headline = 'Event',
        string $begin = '2030-01-01 10:00:00',
        string $end = '2030-01-01 11:00:00'
    ): Event {
        return $this->withCurrentUser($user['user'], (int)$org['org_id'], true, function () use ($category, $headline, $begin, $end) {
            $event = new Event($this->getDatabase());
            $event->setValue('dat_cat_id', (int)$category['cat_id']);
            $event->setValue('dat_headline', $headline);
            $event->setValue('dat_begin', $begin);
            $event->setValue('dat_end', $end);
            $event->save();

            return $event;
        });
    }

    /**
     * The principal path of a login name.
     *
     * @param string $login Login name
     * @return string
     */
    protected function principalUri(string $login): string
    {
        return 'principals/' . $login;
    }
}
