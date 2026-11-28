<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CardDAV\Backend\AbstractBackend;
use Sabre\CardDAV;
use Sabre\DAV\Exception\NotImplemented;
use Sabre\DAV\PropPatch;

use Admidio\Infrastructure\Language;
use Admidio\Roles\Entity\ListConfiguration;
use Admidio\Roles\Entity\Role;
use Admidio\Roles\ValueObject\ListData;
use Admidio\Users\Entity\User;

/**
 * Admidio CardDAV backend.
 *
 * Every role the requesting user may view the profiles of is exposed as an address book; the
 * cards are the vCards of its members. The id of an address book is the UUID of its role, so
 * the ids Admidio hands out here are UUIDs, not the database ids of other backends.
 */
class CarddavBackend extends AbstractBackend
{
    use BackendFunctions;

    /**
     * Returns the list of addressbooks for a specific user.
     *
     * @param string $principalUri
     *
     * @return array
     */
    public function getAddressBooksForUser($principalUri)
    {
        global $gDb;

        $user = $this->getUserByLoginName($this->getLoginNameFromPrincipalUri($principalUri));
        if ($user === null) {
            return [];
        }

        // An address book hands out the profile data of its members, so the user needs the right
        // to view the profiles of a role, not only its memberships.
        $user->checkRolesRight();
        $visibleRoleUuids = $user->getRolesViewProfiles();

        $addressBooks = [];
        foreach ($visibleRoleUuids as $roleUuid) {
            $role = new Role($gDb);
            if (!$role->readDataByUuid($roleUuid)) {
                continue;
            }
            // Event participation roles are the participants of a single event, not address books.
            if ($role->getValue('cat_name_intern') === 'EVENTS') {
                continue;
            }

            // The database format keeps the names as they are; sabre XML-escapes them itself.
            $addressBooks[] = [
                'id' => $role->getValue('rol_uuid', 'database'),
                'uri' => $role->getValue('rol_uuid', 'database'),
                'principaluri' => $principalUri,
                // The names of default roles can be translation IDs in the database, like the
                // names of the default categories; the translation turns them into text.
                '{DAV:}displayname' => Language::translateIfTranslationStrId($role->getValue('rol_name', 'database')),
                '{' . CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' => Language::translateIfTranslationStrId($role->getValue('rol_description', 'database')),
            ];
        }

        return $addressBooks;
    }

    /**
     * Updates properties for an address book.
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
     * @param string $addressBookId
     */
    public function updateAddressBook($addressBookId, PropPatch $propPatch)
    {
        throw new NotImplemented('Updating addressbooks is not supported');
    }

    /**
     * Creates a new address book.
     *
     * @param string $principalUri
     * @param string $url          just the 'basename' of the url
     *
     * @return int Last insert id
     */
    public function createAddressBook($principalUri, $url, array $properties)
    {
        throw new NotImplemented('Creating addressbooks is not supported');
    }

    /**
     * Deletes an entire addressbook and all its contents.
     *
     * @param int $addressBookId
     */
    public function deleteAddressBook($addressBookId)
    {
        throw new NotImplemented('Deleting addressbooks is not supported');
    }

    /**
     * Returns all cards for a specific addressbook id.
     *
     * This method should return the following properties for each card:
     *   * carddata - raw vcard data
     *   * uri - Some unique url
     *   * lastmodified - A unix timestamp
     *
     * It's recommended to also return the following properties:
     *   * etag - A unique etag. This must change every time the card changes.
     *   * size - The size of the card in bytes.
     *
     * If these last two properties are provided, less time will be spent
     * calculating them. If they are specified, you can also omit carddata.
     * This may speed up certain requests, especially with large cards.
     *
     * @param mixed $addressbookId
     *
     * @return array
     */
    public function getCards($addressbookId)
    {
        global $gDb;

        // The members of the role, read through the member list of Admidio so that the same
        // users appear here as in the web interface. The UUID of every member comes with the
        // showUserUUID option of the list; a usr_uuid column composed through addColumn would
        // be reserved to users who may edit all users, and the list needs one column besides
        // it anyway to build a valid SELECT.
        $list = new ListConfiguration($gDb);
        $list->addColumn('usr_login_name');

        $listData = new ListData();
        $listData->setDataByConfiguration($list, array(
            'showRolesMembers' => array((string) $addressbookId),
            'showUserUUID' => true
        ));

        $result = [];
        foreach ($listData->getData() as $member) {
            $card = $this->getCard($addressbookId, $member['usr_uuid'] . '.vcf');
            if ($card !== false) {
                $result[] = $card;
            }
        }
        return $result;
    }

    /**
     * Returns a specific card.
     *
     * The same set of properties must be returned as with getCards. The only
     * exception is that 'carddata' is absolutely required.
     *
     * If the card does not exist, you must return false.
     *
     * @param mixed  $addressBookId
     * @param string $cardUri
     *
     * @return array|bool
     */
    public function getCard($addressBookId, $cardUri)
    {
        global $gCurrentUser, $gDb;

        // The requesting user must still have the right to view the profiles of this role; the
        // list of address books alone would not protect a direct request for a card.
        if (!in_array((string) $addressBookId, $gCurrentUser->getRolesViewProfiles(), true)) {
            return false;
        }

        $user = new User($gDb);
        if (!$user->readDataByUuid(str_replace('.vcf', '', $cardUri))) {
            return false;
        }

        if (!$user->isMemberOfRole($this->getRoleId((string) $addressBookId))) {
            return false;
        }

        $lastModified = $user->getValue('usr_timestamp_change', 'database') ?: $user->getValue('usr_timestamp_create', 'database');

        return [
            'carddata' => $user->getVCard(),
            'uri' => $user->getValue('usr_uuid', 'database') . '.vcf',
            'lastmodified' => strtotime((string) $lastModified)
        ];
    }

    /**
     * Returns a list of cards.
     *
     * This method should work identical to getCard, but instead return all the
     * cards in the list as an array.
     *
     * If the backend supports this, it may allow for some speed-ups.
     *
     * @param mixed $addressBookId
     *
     * @return array
     */
    public function getMultipleCards($addressBookId, array $uris)
    {
        $cards = [];
        foreach ($uris as $uri) {
            $cards[] = $this->getCard($addressBookId, $uri);
        }
        return $cards;
    }

    /**
     * Creates a new card.
     *
     * The addressbook id will be passed as the first argument. This is the
     * same id as it is returned from the getAddressBooksForUser method.
     *
     * The cardUri is a base uri, and doesn't include the full path. The
     * cardData argument is the vcard body, and is passed as a string.
     *
     * It is possible to return an ETag from this method. This ETag is for the
     * newly created resource, and must be enclosed with double quotes (that
     * is, the string itself must contain the double quotes).
     *
     * You should only return the ETag if you store the carddata as-is. If a
     * subsequent GET request on the same card does not have the same body,
     * byte-by-byte and you did return an ETag here, clients tend to get
     * confused.
     *
     * If you don't return an ETag, you can just return null.
     *
     * @param mixed  $addressBookId
     * @param string $cardUri
     * @param string $cardData
     *
     * @return string|null
     */
    public function createCard($addressBookId, $cardUri, $cardData)
    {
        throw new NotImplemented('Creating cards is not supported');
    }

    /**
     * Updates a card.
     *
     * The addressbook id will be passed as the first argument. This is the
     * same id as it is returned from the getAddressBooksForUser method.
     *
     * The cardUri is a base uri, and doesn't include the full path. The
     * cardData argument is the vcard body, and is passed as a string.
     *
     * It is possible to return an ETag from this method. This ETag should
     * match that of the updated resource, and must be enclosed with double
     * quotes (that is: the string itself must contain the actual quotes).
     *
     * You should only return the ETag if you store the carddata as-is. If a
     * subsequent GET request on the same card does not have the same body,
     * byte-by-byte and you did return an ETag here, clients tend to get
     * confused.
     *
     * If you don't return an ETag, you can just return null.
     *
     * @param mixed  $addressBookId
     * @param string $cardUri
     * @param string $cardData
     *
     * @return string|null
     */
    public function updateCard($addressBookId, $cardUri, $cardData)
    {
        throw new NotImplemented('Updating cards is not yet supported');
    }

    /**
     * Deletes a card.
     *
     * @param mixed  $addressBookId
     * @param string $cardUri
     *
     * @return bool
     */
    public function deleteCard($addressBookId, $cardUri)
    {
        throw new NotImplemented('Deleting cards is not supported');
    }
}
