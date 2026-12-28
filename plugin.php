<?php
/**
 ***********************************************************************************************
 * Dav - the CardDAV/CalDAV server plugin. Entry file.
 *
 * The entry file is included once when the plugin is loaded. The plugin registers its
 * preferences panel, which edits the "settings" of plugin.json and links to the HTML view, and
 * its DAV endpoint lives in modules/dav.php.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

use AdmidioPlugin\Dav\Presenter\DavPreferencesPresenter;

/*
 * This file is included by the plugin loader and is never an entry point of its own. Without the
 * Admidio bootstrap it could do nothing anyway; the guard only turns a PHP error into a message.
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit('This page may not be called directly!');
}

DavPreferencesPresenter::register();
