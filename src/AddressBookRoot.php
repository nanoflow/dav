<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Sabre\CardDAV\AddressBookRoot as BaseAddressBookRoot;

/**
 * CardDAV root collection that creates the plugin's address book home.
 */
class AddressBookRoot extends BaseAddressBookRoot
{
    /**
     * Return the address book home node of a principal.
     *
     * @param array<string,mixed> $principal Principal data from the principal backend
     * @return AddressBookHome Address book home node
     */
    public function getChildForPrincipal(array $principal)
    {
        return new AddressBookHome($this->carddavBackend, $principal['uri']);
    }
}
