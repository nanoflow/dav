<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Admidio\Users\Entity\User;
use Sabre\DAV\Auth\Backend\AbstractBasic;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * This is an Admidio authentication backend for Sabre DAV.
 */
class AuthBackend extends AbstractBasic
{
    use BackendFunctions;

    /**
     * The stored login name of the authenticated user, used to build the canonical principal URI.
     * @var string|null
     */
    private ?string $authenticatedLoginName = null;

    /**
     * Authenticate the request and return the canonical principal URI of the logged-in user.
     *
     * Basic auth supplies the username as the client typed it, while DAV principals and their ACL
     * owner use the login name as stored in Admidio. Returning the stored spelling makes owner
     * checks work when the client sends a different letter case.
     *
     * @param RequestInterface $request The incoming HTTP request
     * @param ResponseInterface $response The HTTP response the auth challenge is added to
     * @return array{0: bool, 1: string|array<int,string>} Authentication result and principal URI or reasons
     */
    public function check(RequestInterface $request, ResponseInterface $response)
    {
        $this->authenticatedLoginName = null;
        $result = parent::check($request, $response);

        if ($result[0] === true && $this->authenticatedLoginName !== null) {
            return array(true, $this->principalPrefix . $this->authenticatedLoginName);
        }

        return $result;
    }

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
        $this->authenticatedLoginName = (string)$gCurrentUser->getValue('usr_login_name', 'database');

        return true;
    }
}
