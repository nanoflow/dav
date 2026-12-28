<form {foreach $attributes as $attribute}
        {$attribute@key}="{$attribute}"
    {/foreach}>

    {include 'sys-template-parts/form.input.tpl' data=$elements['adm_csrf_token']}

    <div class="mb-4">
        <h3 class="h5 mb-3 pb-2 border-bottom">{$l10n->get('PLG_DAV_SECTION_CARDDAV')}</h3>
        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['dav_carddav_enabled']}
        {include 'sys-template-parts/form.select.tpl' data=$elements['dav_addressbook_roles']}
        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['dav_combined_addressbook_enabled']}
    </div>

    <div class="mb-4">
        <h3 class="h5 mb-3 pb-2 border-bottom">{$l10n->get('PLG_DAV_SECTION_CALDAV')}</h3>
        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['dav_caldav_enabled']}
        {include 'sys-template-parts/form.select.tpl' data=$elements['dav_calendar_categories']}
        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['dav_caldav_scheduling_enabled']}
    </div>

    <div class="mb-4">
        <h3 class="h5 mb-3 pb-2 border-bottom">{$l10n->get('PLG_DAV_SECTION_BROWSER')}</h3>
        {include 'sys-template-parts/form.checkbox.tpl' data=$elements['dav_browser_enabled']}
        <div class="row mb-3">
            <div class="col-sm-9 offset-sm-3">
                <a id="dav_browser_link" class="btn btn-secondary" href="{$browserUrl}" target="_blank" rel="noopener">
                    <i class="bi bi-box-arrow-up-right"></i> {$l10n->get('PLG_DAV_OPEN_HTML_VIEW')}
                </a>
            </div>
        </div>
    </div>

    <div class="mb-4">
        <h3 class="h5 mb-3 pb-2 border-bottom">{$l10n->get('PLG_DAV_SECTION_SYNC')}</h3>
        {include 'sys-template-parts/form.input.tpl' data=$elements['dav_sync_max_staleness_minutes']}
    </div>

    <div class="mb-4">
        <h3 class="h5 mb-3 pb-2 border-bottom">{$l10n->get('PLG_DAV_SECTION_DISCOVERY')}</h3>
        <div class="row mb-3">
            <div class="col-sm-9 offset-sm-3">
                <p class="form-text mb-2">{$l10n->get('PLG_DAV_DISCOVERY_HINT')}</p>
                <a class="icon-link" href="{$readmeUrl}" target="_blank" rel="noopener">
                    <i class="bi bi-book"></i> {$l10n->get('PLG_DAV_DISCOVERY_README')}
                </a>
            </div>
        </div>
    </div>

    {include 'sys-template-parts/form.button.tpl' data=$elements['adm_button_save_dav']}

    <div class="form-alert" style="display: none;">&nbsp;</div>
</form>
{$javascript}
<script>
$(function() {
    var $form = $('#adm_preferences_form_dav');

    function setDependentState(id, enabled) {
        $('#' + id).prop('disabled', !enabled);
        $('#' + id + '_group').toggleClass('opacity-50', !enabled);
    }

    function updateDavSettings() {
        var carddavEnabled = $('#dav_carddav_enabled').is(':checked');
        var caldavEnabled = $('#dav_caldav_enabled').is(':checked');
        var anyProtocolEnabled = carddavEnabled || caldavEnabled;

        setDependentState('dav_addressbook_roles', carddavEnabled);
        setDependentState('dav_combined_addressbook_enabled', carddavEnabled);
        setDependentState('dav_calendar_categories', caldavEnabled);
        setDependentState('dav_caldav_scheduling_enabled', caldavEnabled);
        setDependentState('dav_browser_enabled', anyProtocolEnabled);

        $('#dav_browser_link')
            .toggleClass('opacity-50', !anyProtocolEnabled)
            .attr('aria-disabled', anyProtocolEnabled ? 'false' : 'true');
    }

    $('#dav_carddav_enabled, #dav_caldav_enabled').on('change.davSettings', updateDavSettings);
    $('#dav_browser_link').on('click.davSettings', function(event) {
        if ($(this).attr('aria-disabled') === 'true') {
            event.preventDefault();
        }
    });
    updateDavSettings();

    // Disabled fields are not submitted; re-enable them for the save so an inactive
    // protocol keeps its configured roles, categories and options.
    if ($form.length) {
        $form[0].addEventListener('submit', function() {
            $('#dav_addressbook_roles, #dav_combined_addressbook_enabled, #dav_calendar_categories, #dav_caldav_scheduling_enabled, #dav_browser_enabled').prop('disabled', false);
        }, true);
    }
});
</script>
