<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Admidio\Users\Entity\User;
use Sabre\DAV\Auth\Backend\AbstractBasic;

/**
 * This is an Admidio authentication backend for Sabre DAV.
 */
class AuthBackend extends AbstractBasic
{
    use BackendFunctions;

    /**
     * Validates a username and password.
     *
     * This method should return true or false depending on if login
     * succeeded.
     *
     * @param string $username
     * @param string $password
     *
     * @return bool
     */
    protected function validateUserPass($username, $password)
    {
        global $gCurrentUser, $gCurrentUserId, $gCurrentUserUUID;

        $user = $this->getUserByLoginName($username);
        if ($user === null) {
            error_log('Dav plugin: login of "' . preg_replace('/\s+/', ' ', $username) . '" failed: no such user or user not valid');
            return false;
        }

        try {
            // DAV clients send their credentials with every request, so neither the session cookies
            // nor the password hash are touched here. Admidio still counts failed logins and throws
            // after too many of them, which is its brute-force protection and becomes a rejected
            // login here.
            if (!$user->checkLogin($password, updateSessionCookies: false, updateHash: false)) {
                return false;
            }
        } catch (\Throwable $e) {
            // For the client this is a plain 401 like any wrong password. The reason goes to the
            // error log, because the administrator must be able to see it: a locked account after
            // too many attempts, a TOTP secret the basic auth cannot supply, a deactivated user.
            error_log('Dav plugin: login of "' . preg_replace('/\s+/', ' ', $username) . '" failed: ' . $e->getMessage());
            return false;
        }

        $gCurrentUser = $user;
        $gCurrentUserId = (int) $gCurrentUser->getValue('usr_id', 'database');
        $gCurrentUserUUID = $gCurrentUser->getValue('usr_uuid', 'database');

        return true;
    }
}
