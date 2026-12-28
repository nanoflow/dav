<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Roles\Entity\Role;
use Admidio\Users\Entity\User;

/**
 * Provides common Admidio functions to the DAV backends.
 */
trait BackendFunctions
{
    /**
     * The values of the settings this plugin declares in its manifest.
     *
     * @return array<string,mixed> Setting values keyed by preference name
     */
    protected function getSettingValues(): array
    {
        $plugin = PluginRegistry::get('dav');
        return $plugin !== null ? $plugin->getSettingValues() : array();
    }

    /**
     * The configured maximum staleness of the cached collection maps in minutes.
     *
     * The bounds come from the manifest setting, so the form and the server-side read agree on
     * the range and values stored outside it are clamped defensively when read.
     *
     * @return int Maximum staleness in minutes, or 0 when the head cache is disabled
     */
    protected function getSyncMaxStalenessMinutes(): int
    {
        $values = $this->getSettingValues();
        if (!array_key_exists('dav_sync_max_staleness_minutes', $values)) {
            return 0;
        }

        $minutes = (int)$values['dav_sync_max_staleness_minutes'];
        $plugin = PluginRegistry::get('dav');
        $definition = $plugin?->settings['dav_sync_max_staleness_minutes'] ?? null;
        if (is_array($definition)) {
            $min = $definition['min'] ?? null;
            $max = $definition['max'] ?? null;
            if (is_numeric($min) && $minutes < (int)$min) {
                $minutes = (int)$min;
            }
            if (is_numeric($max) && $minutes > (int)$max) {
                $minutes = (int)$max;
            }
        }

        return max(0, $minutes);
    }

    /**
     * Canonicalize a setting that holds a list of numeric ids for the sync cache fingerprint.
     *
     * The selection is treated as a set: the stored order and invalid or duplicate entries do not
     * influence the resource map, so they must not cause a cache miss either.
     *
     * @param mixed $value Stored array or comma separated list of ids
     * @return array<int,int> Sorted unique positive ids
     */
    protected function normalizeSyncSettingIds(mixed $value): array
    {
        $entries = is_array($value) ? $value : explode(',', (string)$value);
        $ids = array();
        foreach ($entries as $entry) {
            if (is_scalar($entry) && ctype_digit(trim((string)$entry)) && (int)$entry > 0) {
                $ids[(int)$entry] = (int)$entry;
            }
        }

        $ids = array_values($ids);
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /**
     * Build the settings fingerprint that identifies a cached head row.
     *
     * @param array<string,mixed> $settings Values that influence the collection resource map
     * @return string 64 character SHA-256 hash
     */
    protected function createSyncSettingsHash(array $settings): string
    {
        $settings['cache_format_version'] = SyncState::CACHE_FORMAT_VERSION;
        ksort($settings);

        return hash('sha256', (string)json_encode($settings, JSON_THROW_ON_ERROR));
    }

    /**
     * The database id of the user with the given login name, or 0 if there is no such user. The
     * comparison is deliberately not case sensitive, like the Admidio login.
     * @param string $username
     * @return int
     */
    protected function getUserId(string $username): int
    {
        global $gDb;

        $statement = $gDb->queryPrepared(
            'SELECT usr_id
               FROM ' . TBL_USERS . '
              WHERE UPPER(usr_login_name) = UPPER(?)',
            array($username)
        );
        return (int) $statement->fetchColumn();
    }

    /**
     * The user with the given login name, or null if there is no such user.
     * @param string $username
     * @return User|null
     */
    protected function getUserByLoginName(string $username): ?User
    {
        global $gDb;

        $userId = $this->getUserId($username);
        if ($userId === 0) {
            return null;
        }

        $user = new User($gDb, userId: $userId);
        if (!$user->getValue('usr_valid')) {
            return null;
        }

        return $user;
    }

    /**
     * The login name part of a principal path like principals/loginname.
     * @param string $principalUri
     * @return string
     */
    protected function getLoginNameFromPrincipalUri(string $principalUri): string
    {
        $parts = explode('/', ltrim($principalUri, '/'));
        return $parts[1] ?? '';
    }

    /**
     * The database id of the role with the given UUID, or 0 if there is no such role.
     * @param string $roleUuid
     * @return int
     */
    protected function getRoleId(string $roleUuid): int
    {
        global $gDb;

        $role = new Role($gDb);
        if (!$role->readDataByUuid($roleUuid)) {
            return 0;
        }
        return (int) $role->getValue('rol_id');
    }

    /**
     * A text from the database for the DAV clients. Values written by older Admidio versions can
     * keep HTML entities like &rsquo; in them: the web interface outputs them into HTML, where
     * the browser resolves them, the DAV clients would show them literally. The entities are
     * decoded here, like the CSV export of Admidio does with the same legacy values.
     * @param string $value
     * @return string
     */
    protected function decodeHtmlEntities(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
