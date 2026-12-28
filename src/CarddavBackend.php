<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CardDAV\Backend\AbstractBackend;
use Sabre\CardDAV\Backend\SyncSupport;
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
 * The roles the administrator made available are exposed as address books, reduced to the
 * ones whose member profiles the requesting user may view; the cards are the vCards of their
 * members. The id of an address book is the UUID of its role, so the ids Admidio hands out
 * here are UUIDs, not the database ids of other backends. The one exception is the combined
 * address book of the same roles, whose fixed id is COMBINED_ADDRESSBOOK_URI.
 */
class CarddavBackend extends AbstractBackend implements SyncSupport
{
    use BackendFunctions;

    /**
     * Version of the vCard ETag input structure. It is part of the sync cache fingerprint so a
     * change to the card representation can invalidate all cached CardDAV maps even when the
     * source rows did not change.
     */
    private const ETAG_FORMAT_VERSION = 1;

    /**
     * The id and URI of the combined address book. The ids of the other address books are the
     * UUIDs of their roles, 36 characters long, so this name cannot collide with one of them.
     *
     * Apple Contacts synchronizes only one address book per account and picks the one with the
     * lexically smallest URI - sabre documents the limitation at
     * https://sabre.io/dav/clients/osx-addressbook/ without naming the pick rule; the rule was
     * established by testing against macOS Sequoia, which takes the combined book with this
     * URI and ignores both the order the server offers the books in and their display names.
     * The "0-" prefix makes this URI sort ahead of every role UUID: those are hexadecimal,
     * and after a leading "0" the hyphen is smaller than every hex character. The URI is
     * invisible to the users, they see the display name of the book only.
     */
    public const COMBINED_ADDRESSBOOK_URI = '0-all-contacts';

    /**
     * @var array<int,array<int,string>> The roles that are address books, per user and cached
     * for the request: the card methods ask for them once per card.
     */
    protected array $addressBookRoleUuidsCache = array();

    /**
     * Sync resource maps of address books in this request, keyed by address book id.
     * @var array<string, array<string,string>>
     */
    private array $syncResources = array();

    /**
     * The UUIDs of the roles that are address books for the requesting user: the roles the
     * administrator made available on the preference page - all of them without a choice -
     * reduced to the ones whose member profiles the user may view. Event participation roles
     * are never part of it, like they are no address books of their own.
     *
     * @param User $user
     * @return array<int,string> Array with role UUIDs
     */
    protected function getAddressBookRoleUuids(User $user): array
    {
        global $gDb;

        $userId = (int) $user->getValue('usr_id', 'database');
        if (isset($this->addressBookRoleUuidsCache[$userId])) {
            return $this->addressBookRoleUuidsCache[$userId];
        }

        $configuredRoleIds = $this->getSettingValues()['dav_addressbook_roles'] ?? array();

        $roleUuids = array();
        foreach ($user->getRolesViewProfiles() as $roleUuid) {
            $role = new Role($gDb);
            if (!$role->readDataByUuid($roleUuid)) {
                continue;
            }
            // Event participation roles are the participants of a single event, not address books.
            if ($role->getValue('cat_name_intern') === 'EVENTS') {
                continue;
            }
            if ($configuredRoleIds !== array()
                && !in_array((int) $role->getValue('rol_id', 'database'), $configuredRoleIds, true)) {
                continue;
            }
            $roleUuids[] = $roleUuid;
        }

        $this->addressBookRoleUuidsCache[$userId] = $roleUuids;
        return $roleUuids;
    }

    /**
     * Returns the list of addressbooks for a specific user.
     *
     * @param string $principalUri
     *
     * @return array
     */
    public function getAddressBooksForUser($principalUri)
    {
        global $gDb, $gL10n;

        $user = $this->getUserByLoginName($this->getLoginNameFromPrincipalUri($principalUri));
        if ($user === null) {
            return [];
        }

        // An address book hands out the profile data of its members, so the user needs the right
        // to view the profiles of a role, not only its memberships; the administrator chooses
        // which roles are offered at all.
        $addressBookRoleUuids = $this->getAddressBookRoleUuids($user);
        if ($addressBookRoleUuids === array()) {
            return [];
        }

        // The combined address book comes first: the clients that synchronize only one address
        // book per account (Apple Contacts, see the README) pick the book with the lexically
        // smallest URI, not the first book the server offers, so the book made for them must
        // sort ahead of the role books. It is made of the same roles as the role books.
        $addressBooks = [];
        if ($this->getSettingValues()['dav_combined_addressbook_enabled'] ?? false) {
            $addressBooks[] = [
                'id' => self::COMBINED_ADDRESSBOOK_URI,
                'uri' => self::COMBINED_ADDRESSBOOK_URI,
                'principaluri' => $principalUri,
                '{DAV:}displayname' => $gL10n->get('SYS_ALL_CONTACTS'),
                '{' . CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' => $gL10n->get('PLG_DAV_COMBINED_ADDRESSBOOK_DESC'),
            ];
        }

        foreach ($addressBookRoleUuids as $roleUuid) {
            $role = new Role($gDb);
            if (!$role->readDataByUuid($roleUuid)) {
                continue;
            }

            // The database format keeps the names as they are; sabre XML-escapes them itself.
            $addressBooks[] = [
                'id' => $role->getValue('rol_uuid', 'database'),
                'uri' => $role->getValue('rol_uuid', 'database'),
                'principaluri' => $principalUri,
                // The names of default roles can be translation IDs in the database, like the
                // names of the default categories; the translation turns them into text. Legacy
                // values keep HTML entities, which the DAV clients would show literally.
                '{DAV:}displayname' => $this->decodeHtmlEntities(Language::translateIfTranslationStrId($role->getValue('rol_name', 'database'))),
                '{' . CardDAV\Plugin::NS_CARDDAV . '}addressbook-description' => $this->decodeHtmlEntities(Language::translateIfTranslationStrId($role->getValue('rol_description', 'database'))),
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
        global $gCurrentUser, $gDb;

        // The members of the role, read through the member list of Admidio so that the same
        // users appear here as in the web interface. The UUID of every member comes with the
        // showUserUUID option of the list; a usr_uuid column composed through addColumn would
        // be reserved to users who may edit all users, and the list needs one column besides
        // it anyway to build a valid SELECT.
        $list = new ListConfiguration($gDb);
        $list->addColumn('usr_login_name');

        $roleUuids = array();
        if ((string) $addressbookId === self::COMBINED_ADDRESSBOOK_URI) {
            // The members of all the roles the combined address book is made of; a user who is
            // member of several of them appears once, the list selects the users DISTINCT.
            $roleUuids = $this->getAddressBookRoleUuids($gCurrentUser);
        } elseif (in_array((string) $addressbookId, $this->getAddressBookRoleUuids($gCurrentUser), true)) {
            $roleUuids = array((string) $addressbookId);
        } else {
            // The book is not one of the roles offered to the requesting user, so its members
            // are none of their business - the same check getCard makes for every single card.
            return array();
        }

        $listData = new ListData();
        $listData->setDataByConfiguration($list, array(
            'showRolesMembers' => $roleUuids,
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

        $user = new User($gDb);
        if (!$user->readDataByUuid(str_replace('.vcf', '', $cardUri))) {
            return false;
        }

        if ((string) $addressBookId === self::COMBINED_ADDRESSBOOK_URI) {
            // The requesting user must still have the right to view the profiles of every role
            // the card is read through here; the list of address books alone would not protect
            // a direct request for a card. A member of several of the roles appears in the
            // combined address book once, but is read through any one of them.
            $isMemberOfAddressBookRole = false;
            foreach ($this->getAddressBookRoleUuids($gCurrentUser) as $roleUuid) {
                if ($user->isMemberOfRole($this->getRoleId($roleUuid))) {
                    $isMemberOfAddressBookRole = true;
                    break;
                }
            }
            if (!$isMemberOfAddressBookRole) {
                return false;
            }
        } else {
            // The requesting user must still have the right to view the profiles of this role;
            // the list of address books alone would not protect a direct request for a card.
            if (!in_array((string) $addressBookId, $this->getAddressBookRoleUuids($gCurrentUser), true)) {
                return false;
            }

            if (!$user->isMemberOfRole($this->getRoleId((string) $addressBookId))) {
                return false;
            }
        }

        $lastModified = $user->getValue('usr_timestamp_change', 'database') ?: $user->getValue('usr_timestamp_create', 'database');
        $cardData = $user->getVCard();

        return [
            'carddata' => $cardData,
            'uri' => $user->getValue('usr_uuid', 'database') . '.vcf',
            'lastmodified' => strtotime((string) $lastModified),
            'etag' => '"' . hash('sha256', $cardData) . '"',
            'size' => strlen($cardData)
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

    /**
     * The current sync token of an address book for the requesting user.
     *
     * The token is the hash of the current resource map (URI => ETag) and its snapshot is stored
     * so a client can use the advertised token for a later incremental sync report. It is
     * calculated lazily by the address book node only when a client asks for the sync-token or
     * getctag property.
     *
     * @param string $addressBookId UUID of the role, or COMBINED_ADDRESSBOOK_URI
     * @return string|null The current sync token, or null if the book is not offered to the user
     */
    public function getSyncTokenForAddressBook($addressBookId): ?string
    {
        $addressBookId = (string)$addressBookId;
        if (!$this->isAddressBookAvailable($addressBookId)) {
            return null;
        }

        return (new SyncState())->getToken(
            SyncState::TYPE_ADDRESSBOOK,
            $addressBookId,
            fn(): array => $this->getSyncResourcesForAddressBook($addressBookId),
            $this->getSyncSettingsHash(),
            $this->getSyncMaxStalenessMinutes()
        );
    }

    /**
     * Return the changes in an address book since the supplied sync token.
     *
     * @param mixed $addressBookId UUID of the role, or COMBINED_ADDRESSBOOK_URI
     * @param string|null $syncToken Token supplied by the client, or null for the initial sync
     * @param int $syncLevel Sync depth requested by the client
     * @param int|null $limit Maximum number of changed resources requested by the client
     * @return array|null Change set for sabre, or null if the token is invalid
     */
    public function getChangesForAddressBook($addressBookId, $syncToken, $syncLevel, $limit = null)
    {
        $addressBookId = (string)$addressBookId;
        if (!$this->isAddressBookAvailable($addressBookId)) {
            return null;
        }

        return (new SyncState())->getChanges(
            SyncState::TYPE_ADDRESSBOOK,
            $addressBookId,
            $syncToken === null ? null : (string)$syncToken,
            fn(): array => $this->getSyncResourcesForAddressBook($addressBookId),
            $this->getSyncSettingsHash(),
            $this->getSyncMaxStalenessMinutes(),
            $limit === null ? null : (int)$limit
        );
    }

    /**
     * Build the settings fingerprint of a CardDAV collection cache.
     *
     * @return string 64 character SHA-256 hash
     */
    private function getSyncSettingsHash(): string
    {
        $settings = $this->getSettingValues();

        return $this->createSyncSettingsHash(array(
            'addressbook_roles' => $this->normalizeSyncSettingIds($settings['dav_addressbook_roles'] ?? array()),
            'combined_addressbook' => (bool)($settings['dav_combined_addressbook_enabled'] ?? false),
            'etag_format_version' => self::ETAG_FORMAT_VERSION
        ));
    }

    /**
     * The resource map (URI => ETag) of an address book for the requesting user.
     *
     * @param string $addressBookId UUID of the role, or COMBINED_ADDRESSBOOK_URI
     * @return array<string,string> Map of card URI to ETag
     */
    private function getSyncResourcesForAddressBook(string $addressBookId): array
    {
        if (isset($this->syncResources[$addressBookId])) {
            return $this->syncResources[$addressBookId];
        }

        $resources = array();
        foreach ($this->getCards($addressBookId) as $card) {
            if (is_array($card) && isset($card['uri'], $card['etag'])) {
                $resources[(string)$card['uri']] = (string)$card['etag'];
            }
        }

        $this->syncResources[$addressBookId] = $resources;

        return $resources;
    }

    /**
     * Whether the address book exists and is offered to the current DAV user.
     *
     * The same rules as in getCards() apply: the combined book is available when the user has at
     * least one offered role, a role book only when its UUID is one of those roles.
     *
     * @param string $addressBookId UUID of the role, or COMBINED_ADDRESSBOOK_URI
     * @return bool True if the collection is available to the requesting user
     */
    private function isAddressBookAvailable(string $addressBookId): bool
    {
        global $gCurrentUser;

        if (!is_object($gCurrentUser)) {
            return false;
        }

        $roleUuids = $this->getAddressBookRoleUuids($gCurrentUser);
        if ($roleUuids === array()) {
            return false;
        }

        return $addressBookId === self::COMBINED_ADDRESSBOOK_URI
            || in_array($addressBookId, $roleUuids, true);
    }
}
