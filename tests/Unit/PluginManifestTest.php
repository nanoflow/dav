<?php
/**
 * Tests for the DAV plugin manifest.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Unit;

use Admidio\Tests\Support\AdmidioTestCase;

class PluginManifestTest extends AdmidioTestCase
{
    /**
     * Decode the plugin manifest from the plugin directory.
     * @return array<string,mixed>
     */
    private function readManifest(): array
    {
        $manifest = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/plugin.json'), true);
        $this->assertIsArray($manifest);

        return $manifest;
    }

    /**
     * Test the plugin manifest declares its identity, requirements and autoload mapping.
     *
     * @testdox The DAV plugin manifest declares identity, requirements and autoload mapping
     */
    public function testManifestMetadata(): void
    {
        $manifest = $this->readManifest();

        $this->assertSame('PLG_DAV_HEADLINE', $manifest['name']);
        $this->assertSame('PLG_DAV_DESCRIPTION', $manifest['description']);
        $this->assertSame('1.0.0-beta.1', $manifest['version']);
        $this->assertSame('>=6.0', $manifest['requires']['admidio']);
        $this->assertSame('>=8.2', $manifest['requires']['php']);
        $this->assertSame(array('AdmidioPlugin\\Dav\\' => 'src/'), $manifest['autoload']);
        $this->assertFalse($manifest['menu']);
        $this->assertSame('extensions', $manifest['preferences']['section']);
    }

    /**
     * Test the plugin manifest declares the DAV settings with defaults.
     *
     * @testdox The DAV plugin manifest declares its settings with defaults
     */
    public function testManifestSettings(): void
    {
        $manifest = $this->readManifest();

        $this->assertSame(
            array(
                'dav_carddav_enabled',
                'dav_caldav_enabled',
                'dav_addressbook_roles',
                'dav_combined_addressbook_enabled',
                'dav_calendar_categories',
                'dav_caldav_scheduling_enabled',
                'dav_browser_enabled',
                'dav_sync_max_staleness_minutes'
            ),
            array_keys($manifest['settings'])
        );
        $this->assertSame('boolean', $manifest['settings']['dav_carddav_enabled']['type']);
        $this->assertTrue($manifest['settings']['dav_carddav_enabled']['default']);
        $this->assertSame('boolean', $manifest['settings']['dav_caldav_enabled']['type']);
        $this->assertTrue($manifest['settings']['dav_caldav_enabled']['default']);
        $this->assertSame(array(), $manifest['settings']['dav_addressbook_roles']['default']);
        $this->assertTrue($manifest['settings']['dav_combined_addressbook_enabled']['default']);
        $this->assertSame('array', $manifest['settings']['dav_calendar_categories']['type']);
        $this->assertSame(array(), $manifest['settings']['dav_calendar_categories']['default']);
        $this->assertSame('boolean', $manifest['settings']['dav_caldav_scheduling_enabled']['type']);
        $this->assertFalse($manifest['settings']['dav_caldav_scheduling_enabled']['default']);
        $this->assertSame('boolean', $manifest['settings']['dav_browser_enabled']['type']);
        $this->assertFalse($manifest['settings']['dav_browser_enabled']['default']);
        $this->assertSame('integer', $manifest['settings']['dav_sync_max_staleness_minutes']['type']);
        $this->assertSame(15, $manifest['settings']['dav_sync_max_staleness_minutes']['default']);
        $this->assertSame(0, $manifest['settings']['dav_sync_max_staleness_minutes']['min']);
        $this->assertSame(1440, $manifest['settings']['dav_sync_max_staleness_minutes']['max']);
        $this->assertSame(1, $manifest['settings']['dav_sync_max_staleness_minutes']['step']);
    }

    /**
     * Test that every setting label and description is a translated key in the plugin languages.
     *
     * @testdox Every setting label and description is translated in English and German
     */
    public function testSettingTranslationsExist(): void
    {
        $manifest = $this->readManifest();

        foreach (array('en', 'de') as $language) {
            $strings = simplexml_load_file(dirname(__DIR__, 2) . '/languages/' . $language . '.xml');
            $this->assertNotFalse($strings);

            $known = array();
            foreach ($strings->string as $string) {
                $known[(string)$string['name']] = true;
            }

            foreach ($manifest['settings'] as $setting) {
                foreach (array('label', 'description') as $field) {
                    $this->assertArrayHasKey(
                        (string)$setting[$field],
                        $known,
                        sprintf('The %s "%s" is missing in languages/%s.xml', $field, $setting[$field], $language)
                    );
                }
            }
        }
    }
}
