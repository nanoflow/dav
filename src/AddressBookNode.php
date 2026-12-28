<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CardDAV\AddressBook;

/**
 * CardDAV address book node with a lazily calculated RFC 6578 sync token.
 *
 * The sabre address book node reads its sync token from the info array returned by
 * getAddressBooksForUser(). That method runs for every address book request, so this node asks
 * the backend for the token only when sabre requests the sync-token or getctag property or a
 * sync-collection report.
 */
class AddressBookNode extends AddressBook
{
    /**
     * Return the current sync token of this address book for the requesting user.
     *
     * @return string|null The current sync token, or null if no sync information is available
     */
    public function getSyncToken()
    {
        if ($this->carddavBackend instanceof CarddavBackend) {
            return $this->carddavBackend->getSyncTokenForAddressBook((string)$this->addressBookInfo['id']);
        }

        return null;
    }

    /**
     * Add the legacy sabre sync-token property to the properties of this node.
     *
     * The address book info array cannot carry the token without calculating it on every request,
     * so the property is added here when a client explicitly asks for it.
     *
     * @param array<int,string> $requestedProperties Requested property names in clark notation
     * @return array<string,mixed> Property values keyed by clark notation name
     */
    public function getProperties($requestedProperties)
    {
        $response = parent::getProperties($requestedProperties);
        if (in_array('{http://sabredav.org/ns}sync-token', $requestedProperties, true)) {
            $token = $this->getSyncToken();
            if ($token !== null) {
                $response['{http://sabredav.org/ns}sync-token'] = $token;
            }
        }

        return $response;
    }
}
