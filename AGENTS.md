# Dav Plugin Development Rules

Read-only CardDAV/CalDAV server for Admidio 6, built on sabre/dav. It is a
*projection* of Admidio data onto the DAV model, not a DAV-native data store:

- principals     = Admidio users with a login
- addressbooks   = Admidio roles (the ones the requesting user may view; EVENTS
                   roles excluded)
- calendars      = event categories visible to the requesting user
- calendar data  = generated from Admidio events via the core iCal components

## Binding decisions (do not reverse without explicit instruction)

- **Read-only contract.** All mutating backend methods throw `NotImplemented`
  and the calendars carry `{http://sabredav.org/ns}read-only`. Write support is
  a separate, explicitly commissioned project — never "just add" a PUT path.
  The one deliberately scoped exception is the optional CalDAV scheduling reply
  (`dav_caldav_scheduling_enabled`): an iTIP REPLY posted to a user's scheduling
  outbox or an implicit scheduling PUT of a calendar object that changes only
  the user's own `PARTSTAT` changes that user's participation through the core
  participation service. It never changes event data. Event creation or editing
  stays a separate, explicitly commissioned project.
- **Admidio 6 only on main.** The Admidio 5 predecessor is preserved on the
  `adm5` branch; main tracks Admidio 6 and nothing else.
- **Stay close to sabre's reference implementation of the adapters.** Method
  signatures, docblocks and returned array shapes mirror
  `Sabre\CalDAV\Backend\*`, `Sabre\CardDAV\Backend\*` and the sabre.io
  examples. Deviations (permission filtering, read-only, Admidio-specific data
  sources) are deliberate: comment them where they occur. Do not restructure a
  backend away from the sabre shape for taste or brevity.
- **Reuse Admidio core, no parallel schema.** Data access goes through core
  entities and services (`User::getVCard()`, `ListConfiguration`/`ListData`,
  `EventService`, `getAllVisibleCategories`), so permissions stay consistent
  with the web UI. Never read adm_* tables with raw SQL that core already
  guards — the one exception is the changelog date lookup, which must be
  re-verified against the current schema.

## Security

Every backend method must enforce the *requesting* user's permission for the
specific object it returns — listing-level filtering is not enough. Unknown
users, roles, categories, events and cards return "not found" (null/false) so
sabre answers with 404, never a PHP error/500. Basic auth runs through
Admidio's login; document the lockout/brute-force implications before changing
anything about it.

## Endpoint rules

The DAV entry owns the whole HTTP response. Nothing may produce output before
sabre starts (no debug output, no stray whitespace), no session-dependent
redirects, and the base URI is derived from the request, never hardcoded.

## Client compatibility is the spec

After protocol-level changes, re-validate the README's client matrix
(iOS, macOS Calendar/Contacts, Thunderbird) before releasing.

## TODO

Discuss with the maintainer before implementing:

- [x] A combined "all members" addressbook for clients that only show one
  book (macOS Contacts).
- [x] RFC 6578 sync-token support.
