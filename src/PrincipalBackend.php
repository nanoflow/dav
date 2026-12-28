<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\DAV;
use Sabre\DAVACL\PrincipalBackend\AbstractBackend;
use Sabre\DAV\Exception\NotImplemented;

use Admidio\Roles\Entity\ListConfiguration;
use Admidio\Roles\ValueObject\ListData;

/**
 * Admidio principal backend.
 *
 * This backend provides the users with a login to admidio as principals for Sabre DAV.
 */
class PrincipalBackend extends AbstractBackend
{
    use BackendFunctions;

    /**
     * Returns a list of principals based on a prefix.
     *
     * This prefix will often contain something like 'principals'. You are only
     * expected to return principals that are in this base path.
     *
     * You are expected to return at least a 'uri' for every user, you can
     * return any additional properties if you wish so. Common properties are:
     *   {DAV:}displayname
     *   {http://sabredav.org/ns}email-address - This is a custom SabreDAV
     *     field that's actually injected in a number of other properties. If
     *     you have an email address, use this property.
     *
     * @param string $prefixPath
     *
     * @return array
     */
    public function getPrincipalsByPrefix($prefixPath)
    {
        global $gDb, $gL10n;

        // The members list of the organization, restricted to the users with a login name. The
        // "not empty" condition goes through the translation system, so it works in every
        // installed language.
        $list = new ListConfiguration($gDb);
        $list->addColumn('usr_login_name', filter: $gL10n->get('SYS_NOT_EMPTY'));

        $listData = new ListData();
        $listData->setDataByConfiguration($list, []);

        $principals = [];
        foreach ($listData->getData() as $member) {
            $principal = $this->getPrincipalByPath($prefixPath . '/' . $member['usr_login_name']);
            if ($principal !== null) {
                $principals[] = $principal;
            }
        }
        return $principals;
    }

    /**
     * Returns a specific principal, specified by it's path.
     * The returned structure should be the exact same as from
     * getPrincipalsByPrefix.
     *
     * @param string $path
     *
     * @return array|null
     */
    public function getPrincipalByPath($path)
    {
        $user = $this->getUserByLoginName($this->getLoginNameFromPrincipalUri($path));
        if ($user === null) {
            return null;
        }

        // Everything is read in the database format: getValue() HTML-encodes text and localizes
        // dates otherwise, and sabre does its own XML escaping when it serializes the response.
        // Legacy values keep HTML entities, which the DAV clients would show literally.
        $emailAddress = $this->decodeHtmlEntities((string)$user->getValue('EMAIL', 'database'));
        $principal = array(
            'id' => $user->getValue('usr_uuid', 'database'),
            'uri' => 'principals/' . $user->getValue('usr_login_name', 'database'),
            '{DAV:}displayname' => $this->decodeHtmlEntities($user->getValue('FIRST_NAME', 'database') . ' ' . $user->getValue('LAST_NAME', 'database')),
        );
        if ($emailAddress !== '') {
            // An empty email property would make sabre create an invalid "mailto:" entry of the
            // calendar-user-address-set, so it is only returned when the user has a profile email.
            $principal['{http://sabredav.org/ns}email-address'] = $emailAddress;
        } else {
            // Users without an email address are identified by their stable account UUID in the
            // iCalendar scheduling data. Advertise the same address to CalDAV clients so they can
            // match their own ATTENDEE line.
            $principal['{DAV:}alternate-URI-set'] = array('urn:uuid:' . $user->getValue('usr_uuid', 'database'));
        }

        return $principal;
    }

    /**
     * Updates one ore more webdav properties on a principal.
     *
     * The list of mutations is stored in a Sabre\DAV\PropPatch object.
     * To do the actual updates, you must tell this object which properties
     * you're going to process with the handle() method.
     *
     * Calling the handle method is like telling the PropPatch object "I
     * promise I can handle updating this property".
     *
     * Read the PropPatch documentation for more info and examples.
     *
     * @param string $path
     */
    public function updatePrincipal($path, DAV\PropPatch $propPatch)
    {
        throw new NotImplemented('Updating principals is not yet supported');
    }

    /**
     * This method is used to search for principals matching a set of
     * properties.
     *
     * This search is specifically used by RFC3744's principal-property-search
     * REPORT.
     *
     * The actual search should be a unicode-non-case-sensitive search. The
     * keys in searchProperties are the WebDAV property names, while the values
     * are the property values to search on.
     *
     * By default, if multiple properties are submitted to this method, the
     * various properties should be combined with 'AND'. If $test is set to
     * 'anyof', it should be combined using 'OR'.
     *
     * This method should simply return an array with full principal uri's.
     *
     * If somebody attempted to search on a property the backend does not
     * support, you should simply return 0 results.
     *
     * You can also just return 0 results if you choose to not support
     * searching at all, but keep in mind that this may stop certain features
     * from working.
     *
     * @param string $prefixPath
     * @param string $test
     *
     * @return array
     */
    public function searchPrincipals($prefixPath, array $searchProperties, $test = 'allof')
    {
        throw new NotImplemented('Searching principals is not supported');
    }

    /**
     * Finds a principal by its URI.
     *
     * This method may receive any type of uri, but mailto: addresses will be
     * the most common.
     *
     * Implementation of this API is optional. It is currently used by the
     * CalDAV system to find principals based on their email addresses. If this
     * API is not implemented, some features may not work correctly.
     *
     * This method must return a relative principal path, or null, if the
     * principal was not found or you refuse to find it.
     *
     * @param string $uri
     * @param string $principalPrefix
     *
     * @return string|null
     */
    public function findByUri($uri, $principalPrefix)
    {
        throw new NotImplemented('Finding principals by uri is not supported');
    }

    /**
     * Returns the list of members for a group-principal.
     *
     * @param string $principal
     *
     * @return array
     */
    public function getGroupMemberSet($principal)
    {
        return [];
    }

    /**
     * Returns the list of groups a principal is a member of.
     *
     * @param string $principal
     *
     * @return array
     */
    public function getGroupMembership($principal)
    {
        return [];
    }

    /**
     * Updates the list of group members for a group principal.
     *
     * The principals should be passed as a list of uri's.
     *
     * @param string $principal
     */
    public function setGroupMemberSet($principal, array $members)
    {
        throw new NotImplemented('Updating group members is not supported');
    }
}
