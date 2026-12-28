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
