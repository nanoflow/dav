<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav\Presenter;

use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Plugins\PluginPanel;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\UI\Presenter\PreferencesPresenter;

/**
 * Preferences panel of the DAV plugin.
 *
 * The form edits the settings declared in the manifest and adds a link that opens the HTML view
 * of the DAV endpoint in a browser.
 */
final class DavPreferencesPresenter
{
    /**
     * The template that shows the form. It lives in the templates directory of the plugin and can
     * be overridden by a theme.
     */
    private const TEMPLATE = 'preferences.plugin.dav.tpl';

    /**
     * The class only offers static methods and must not be instantiated.
     */
    private function __construct()
    {
    }

    /**
     * Register the preferences panel with the plugin system.
     *
     * @return void
     */
    public static function register(): void
    {
        $plugin = PluginRegistry::get('dav');
        if ($plugin === null) {
            return;
        }

        Hooks::addFilter(
            PluginPanel::HOOK,
            static function (array $panels) use ($plugin): array {
                global $gL10n;

                $panels[] = array(
                    'id' => PluginPanel::normalizeId($plugin->id),
                    'title' => $gL10n->get($plugin->name),
                    'icon' => $plugin->icon,
                    'create' => array(self::class, 'createForm')
                );

                return $panels;
            },
            PluginPanel::DEFAULT_SEQUENCE,
            1,
            $plugin->id
        );
    }

    /**
     * Build the settings form of the DAV plugin.
     *
     * @param PreferencesPresenter $page The preferences page the panel belongs to
     * @return string The HTML of the form
     * @throws Exception|\Smarty\Exception
     */
    public static function createForm(PreferencesPresenter $page): string
    {
        global $gDb, $gCurrentOrgId, $gCurrentSession, $gL10n;

        $plugin = PluginRegistry::requireEnabled('dav');
        $values = $plugin->getSettingValues();
        $settings = $plugin->settings;

        $form = new FormPresenter(
            'adm_preferences_form_dav',
            self::TEMPLATE,
            SecurityUtils::encodeUrl(
                ADMIDIO_URL . FOLDER_MODULES . '/preferences.php',
                array('mode' => 'save', 'panel' => 'dav')
            ),
            null,
            array('class' => 'form-preferences')
        );

        self::addCheckbox($form, $settings, $values, 'dav_carddav_enabled');

        $roleSql = 'SELECT rol_id, rol_name, cat_name
                      FROM ' . TBL_ROLES . '
                INNER JOIN ' . TBL_CATEGORIES . '
                        ON cat_id = rol_cat_id
                     WHERE rol_valid  = true
                       AND rol_system = false
                       AND cat_org_id = ? -- $gCurrentOrgId
                       AND cat_name_intern <> \'EVENTS\'
                  ORDER BY cat_sequence, rol_name';
        $form->addSelectBoxFromSql(
            'dav_addressbook_roles',
            Language::translateIfTranslationStrId((string)$settings['dav_addressbook_roles']['label']),
            $gDb,
            array('query' => $roleSql, 'params' => array($gCurrentOrgId)),
            array(
                'defaultValue' => Plugin::toRoleIds($values['dav_addressbook_roles'] ?? array()),
                'multiselect' => true,
                'showContextDependentFirstEntry' => false,
                'placeholder' => $gL10n->get('PLG_DAV_PREFERENCES_ADDRESSBOOK_ROLES_PLACEHOLDER'),
                'helpTextId' => $settings['dav_addressbook_roles']['description']
            )
        );

        self::addCheckbox($form, $settings, $values, 'dav_combined_addressbook_enabled');
        self::addCheckbox($form, $settings, $values, 'dav_caldav_enabled');

        $categorySql = 'SELECT cat_id, cat_name
                          FROM ' . TBL_CATEGORIES . '
                         WHERE cat_type = \'EVT\'
                           AND (cat_org_id IS NULL OR cat_org_id = ?) -- $gCurrentOrgId
                      ORDER BY cat_sequence, cat_name';
        $form->addSelectBoxFromSql(
            'dav_calendar_categories',
            Language::translateIfTranslationStrId((string)$settings['dav_calendar_categories']['label']),
            $gDb,
            array('query' => $categorySql, 'params' => array($gCurrentOrgId)),
            array(
                'defaultValue' => self::toIds($values['dav_calendar_categories'] ?? array()),
                'multiselect' => true,
                'showContextDependentFirstEntry' => false,
                'placeholder' => $gL10n->get('PLG_DAV_PREFERENCES_CALENDAR_CATEGORIES_PLACEHOLDER'),
                'helpTextId' => $settings['dav_calendar_categories']['description']
            )
        );

        self::addCheckbox($form, $settings, $values, 'dav_caldav_scheduling_enabled');

        self::addCheckbox($form, $settings, $values, 'dav_browser_enabled');

        $syncStalenessDefinition = $settings['dav_sync_max_staleness_minutes'];
        $form->addInput(
            'dav_sync_max_staleness_minutes',
            Language::translateIfTranslationStrId((string)$syncStalenessDefinition['label']),
            (string)($values['dav_sync_max_staleness_minutes'] ?? $syncStalenessDefinition['default']),
            array(
                'type' => 'number',
                'minNumber' => $syncStalenessDefinition['min'],
                'maxNumber' => $syncStalenessDefinition['max'],
                'step' => $syncStalenessDefinition['step'],
                'helpTextId' => $syncStalenessDefinition['description']
            )
        );

        $form->addSubmitButton(
            'adm_button_save_dav',
            $gL10n->get('SYS_SAVE'),
            array('icon' => 'bi-check-lg', 'class' => 'offset-sm-3')
        );

        $form->addToSmarty($page->getSmartyTemplate());
        $gCurrentSession->addFormObject($form);

        return $plugin->renderTemplate($page, self::TEMPLATE, array(
            'browserUrl' => ADMIDIO_URL . FOLDER_PLUGINS . '/dav/modules/dav.php',
            'readmeUrl' => rtrim($plugin->homepage, '/') . '#service-discovery-optional'
        ));
    }

    /**
     * Add one boolean setting as a checkbox.
     *
     * @param FormPresenter $form The form to add the checkbox to
     * @param array<string,array<string,mixed>> $settings The manifest settings
     * @param array<string,mixed> $values The current setting values
     * @param string $name Name of the setting
     * @return void
     * @throws Exception
     */
    private static function addCheckbox(FormPresenter $form, array $settings, array $values, string $name): void
    {
        $definition = $settings[$name] ?? null;
        if (!is_array($definition)) {
            return;
        }

        $form->addCheckbox(
            $name,
            Language::translateIfTranslationStrId((string)($definition['label'] ?? $name)),
            (bool)($values[$name] ?? $definition['default'] ?? false),
            array('helpTextId' => (string)($definition['description'] ?? ''))
        );
    }

    /**
     * Normalize a stored list of ids into the positive integers the multiselect expects.
     *
     * @param mixed $value Stored comma separated string or array of ids
     * @return array<int,int> Positive ids
     */
    private static function toIds(mixed $value): array
    {
        $entries = is_array($value) ? $value : explode(',', (string)$value);
        $ids = array();
        foreach ($entries as $entry) {
            if (is_scalar($entry) && ctype_digit(trim((string)$entry)) && (int)$entry > 0) {
                $ids[(int)$entry] = (int)$entry;
            }
        }

        return array_values($ids);
    }
}
