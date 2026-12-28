<?php
/**
 * Preferences panel and save flow tests.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Integration;

use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Preferences\Service\PreferencesService;
use Admidio\Session\Entity\Session;
use Admidio\UI\Presenter\PreferencesPresenter;
use AdmidioPlugin\Dav\Presenter\DavPreferencesPresenter;
use AdmidioPlugin\Dav\Tests\Support\DavTestCase;

require_once dirname(__DIR__) . '/Support/DavTestCase.php';

class PreferencesTest extends DavTestCase
{
    /**
     * The session that was active before the test.
     * @var mixed
     */
    private mixed $previousSession = null;

    /**
     * Install the plugin state and a fresh session for the preferences form.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->previousSession = $GLOBALS['gCurrentSession'] ?? null;
        $GLOBALS['gCurrentSession'] = new Session($this->getDatabase(), COOKIE_PREFIX);
        PluginRegistry::reset();
        PluginRegistry::setInstallations(array(
            'dav' => array(
                'comId' => 1,
                'uuid' => '00000000-0000-0000-0000-000000000001',
                'version' => '1.0.0-beta.1',
                'completed' => true
            )
        ));
        $GLOBALS['gSettingsManager']->set('plugin_dav_enabled', '1');
    }

    /**
     * Restore the session and plugin registry and reload the rolled-back preferences.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $GLOBALS['gCurrentSession'] = $this->previousSession;
        PluginRegistry::setInstallations(null);
        PluginRegistry::reset();

        parent::tearDown();
        $GLOBALS['gSettingsManager']->resetAll();
    }

    /**
     * Render the DAV preferences form and return its HTML, CSRF token and XPath helper.
     *
     * @return array{0:string,1:string,2:\DOMXPath}
     */
    private function renderForm(): array
    {
        if (!defined('THEME_URL')) {
            define('THEME_URL', ADMIDIO_URL . '/themes/simple');
        }

        $presenter = new PreferencesPresenter();
        $presenter->getSmartyTemplate()->setTemplateDir(ADMIDIO_PATH . '/themes/simple/templates');
        $presenter->getSmartyTemplate()->setCompileDir(ADMIDIO_PATH . '/.phpunit.cache');
        $html = DavPreferencesPresenter::createForm($presenter);

        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        $xpath = new \DOMXPath($document);
        $token = $xpath->query('//input[@name="adm_csrf_token"]')->item(0);
        $this->assertNotNull($token, 'The rendered form contains a CSRF token.');

        return array($html, $token->getAttribute('value'), $xpath);
    }

    /**
     * Test that the form renders the settings and saves selections including calendar categories.
     *
     * @testdox The DAV settings form saves protocol switches, roles and calendar categories
     */
    public function testFormRendersAndSavesSettings(): void
    {
        $orgId = (int)$GLOBALS['gCurrentOrgId'];
        $fixture = $this->getFixture();
        $roleCategory = $fixture->createAndSaveCategory('DAV settings roles', 'ROL', $orgId);
        $role = $fixture->createAndSaveRoleInCategory('DAV settings role', (int)$roleCategory['cat_id']);
        $firstCategory = $fixture->createAndSaveCategory('DAV settings calendar one', 'EVT', $orgId);
        $secondCategory = $fixture->createAndSaveCategory('DAV settings calendar two', 'EVT', $orgId);

        list($html, $token, $xpath) = $this->renderForm();

        $this->assertSame(1, $xpath->query('//input[@id="dav_carddav_enabled" and @checked]')->length);
        $this->assertSame(1, $xpath->query('//input[@id="dav_caldav_enabled" and @checked]')->length);
        $this->assertSame(0, $xpath->query('//input[@id="dav_caldav_scheduling_enabled" and @checked]')->length);
        $this->assertSame(1, $xpath->query('//input[@id="dav_caldav_scheduling_enabled"]')->length);
        $this->assertSame(0, $xpath->query('//input[@id="dav_browser_enabled" and @checked]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="dav_addressbook_roles"]//option[@value="' . $role['rol_id'] . '"]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="dav_calendar_categories"]/option[@value="' . $firstCategory['cat_id'] . '"]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="dav_calendar_categories"]/option[@value="' . $secondCategory['cat_id'] . '"]')->length);
        $this->assertSame(
            1,
            $xpath->query('//input[@id="dav_sync_max_staleness_minutes" and @type="number" and @min="0" and @max="1440" and @value="15"]')->length
        );
        $this->assertStringContainsString('dav_browser_link', $html);

        (new PreferencesService())->save('dav', array(
            'adm_csrf_token' => $token,
            'dav_carddav_enabled' => '1',
            'dav_caldav_enabled' => '1',
            'dav_addressbook_roles' => array((string)$role['rol_id']),
            'dav_combined_addressbook_enabled' => '0',
            'dav_calendar_categories' => array((string)$firstCategory['cat_id'], (string)$secondCategory['cat_id']),
            'dav_caldav_scheduling_enabled' => '1',
            'dav_browser_enabled' => '1',
            'dav_sync_max_staleness_minutes' => '30'
        ));

        $plugin = PluginRegistry::get('dav');
        $this->assertNotNull($plugin);
        $values = $plugin->getSettingValues();
        $this->assertTrue($values['dav_carddav_enabled']);
        $this->assertTrue($values['dav_caldav_enabled']);
        $this->assertFalse($values['dav_combined_addressbook_enabled']);
        $this->assertTrue($values['dav_caldav_scheduling_enabled']);
        $this->assertTrue($values['dav_browser_enabled']);
        $this->assertSame(30, $values['dav_sync_max_staleness_minutes']);
        $this->assertSame(array((string)$role['rol_id']), array_map('strval', $values['dav_addressbook_roles']));
        $this->assertSame(
            array((string)$firstCategory['cat_id'], (string)$secondCategory['cat_id']),
            $values['dav_calendar_categories']
        );

        list(, , $xpathAfterSave) = $this->renderForm();
        $this->assertSame(1, $xpathAfterSave->query('//input[@id="dav_caldav_scheduling_enabled" and @checked]')->length);
        $this->assertSame(1, $xpathAfterSave->query('//input[@id="dav_browser_enabled" and @checked]')->length);
        $this->assertSame(0, $xpathAfterSave->query('//input[@id="dav_combined_addressbook_enabled" and @checked]')->length);
        $this->assertSame(
            1,
            $xpathAfterSave->query('//input[@id="dav_sync_max_staleness_minutes" and @value="30"]')->length
        );
    }

    /**
     * Test that saving a disabled protocol stores its off state.
     *
     * @testdox Disabling a protocol is saved by the settings form
     */
    public function testProtocolsCanBeDisabledAndSaved(): void
    {
        list(, $token) = $this->renderForm();

        (new PreferencesService())->save('dav', array(
            'adm_csrf_token' => $token,
            'dav_carddav_enabled' => '0',
            'dav_caldav_enabled' => '0',
            'dav_calendar_categories' => array(),
            'dav_browser_enabled' => '0'
        ));

        $plugin = PluginRegistry::get('dav');
        $this->assertNotNull($plugin);
        $values = $plugin->getSettingValues();
        $this->assertFalse($values['dav_carddav_enabled']);
        $this->assertFalse($values['dav_caldav_enabled']);
        $this->assertFalse($values['dav_browser_enabled']);
    }
}
