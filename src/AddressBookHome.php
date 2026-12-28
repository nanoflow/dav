<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CardDAV\AddressBookHome as BaseAddressBookHome;

/**
 * Address book home that builds this plugin's address book nodes.
 *
 * The sabre base class constructs its own AddressBook objects, which cannot calculate the sync
 * token lazily. The inherited getChild() iterates getChildren(), so overriding getChildren() is
 * enough to serve both single-book lookups and the collection listing.
 */
class AddressBookHome extends BaseAddressBookHome
{
    /**
     * Return all address books of the principal as plugin address book nodes.
     *
     * @return AddressBookNode[] Address book nodes
     */
    public function getChildren()
    {
        $addressBooks = array();
        foreach ($this->carddavBackend->getAddressBooksForUser($this->principalUri) as $addressBook) {
            $addressBooks[] = new AddressBookNode($this->carddavBackend, $addressBook);
        }

        return $addressBooks;
    }
}
