# DAV plugin for Admidio

This plugin provides a read-only CardDAV and CalDAV server for Admidio 6, built on
[sabre/dav](https://sabre.io/dav/). It is a projection of the Admidio data onto the
DAV model, not a DAV-native data store:

- principals are the Admidio users with a login,
- address books are the roles the administrator made available and whose
  member profiles the requesting user may view, and the cards are the
  vCards of their members. A combined address book with the members of the
  same roles is offered as well, for the clients that synchronize only one
  address book per account,
- calendars are the calendars of the organization visible to the requesting user,
  and their events are handed out as iCalendar data - recurring events included, generated
  by the same export service as the iCal download of the web interface. Each
  series is one calendar resource with its recurrence rule, exceptions and
  cancelled dates, as CalDAV clients expect.

Every request answers with the data of the requesting user only: the basic
authentication runs against the Admidio login, and the address books, calendars,
cards and events are filtered by the rights of that user. The server is read-only:
clients cannot create, modify or delete address book entries, calendars or events.

Optionally, CalDAV clients can answer the participation of the requesting user for
events with participation (yes, maybe, no). See
[Participation responses](#participation-responses-caldav-scheduling) below. The
option is off by default and never changes the read-only calendar data.

Resources carry content-based ETags. The collections also implement RFC 6578
WebDAV collection sync: they expose a `sync-token` / `getctag` property and answer
`sync-collection` reports with added, modified and deleted resources, including
limits and invalid/expired tokens. A sync token identifies the resource snapshot
of the requesting user; the plugin keeps those snapshots in its own database
table (`plugin_dav_sync`) for up to 30 days. The current resource map of a
collection is cached in `plugin_dav_sync_cache` for the configured maximum
staleness (`dav_sync_max_staleness_minutes`), so polling clients do not rebuild
all resources on every request. Installing the plugin creates the tables;
updating an existing installation runs the plugin update script.

## Participation responses (CalDAV scheduling)

When **Calendar participation responses** (`dav_caldav_scheduling_enabled`) is
enabled on the preferences page, the CalDAV endpoint advertises RFC 6638
scheduling properties on the principals. Events with participation then carry an
`ORGANIZER` and the active participants as `ATTENDEE` lines with their current
`PARTSTAT` (`NEEDS-ACTION`, `ACCEPTED`, `TENTATIVE` or `DECLINED`). The organizer
is a fixed technical identity (`CN=Admidio Kalender (System)` with an opaque
`urn:uuid` address) that matches no user: Admidio events can have several leaders
and the leadership can change, while clients hide the participation response from
the organizer of an event. The active participants are only exported when the
requesting user may view the participant list in the event view of the web UI;
every other viewer only receives their own attendee line. The requesting user's
line uses their calendar user address so the client can match it; other
participants are exported with their display name and an opaque account UUID,
without exposing their email address.

A client answers yes / maybe / no either by posting an iTIP `METHOD:REPLY` to
the scheduling outbox of the authenticated user
(`calendars/<login>/outbox/`) or by an implicit scheduling `PUT` of the calendar
object in which only the user's own `ATTENDEE` changes its `PARTSTAT`. The
calendar and event resources stay read-only for every other change: creating or
deleting resources and updating event data are refused. While scheduling
responses are enabled the calendar collection carries the narrow `write-content`
privilege because clients derive the availability of their reply interface from
the calendar privileges; calendar objects restrict the privilege to events with
participation data. Admidio applies the
response as the authenticated user through the same rules as the participation
action of the event module:
the deadline and participant limit are checked, leaders may answer, and the
`events_save_cancellations` setting decides whether a cancellation is stored as
refused or removes the membership. A reply only carries the participation
status, so comments and additional guests stay unchanged. Participation is
per event series, not per occurrence: a `RECURRENCE-ID` in the reply is ignored
and the whole series is answered.

Apple Calendar shows plain events without participation as editable because it
derives the edit interface from the calendar privileges; every write is refused
by the server, so event data stays read-only.

The calendar data stays read-only. The change updates the user's own exported
attendee line and ETag, and it invalidates the cached sync head of that user and
calendar immediately. A reply that violates the event rules is answered
with a non-success `request-status` in the CalDAV schedule-response document.

## Requirements

- Admidio 6
- PHP 8.2 or newer
- [Composer](https://getcomposer.org) to install the sabre/dav library
- HTTPS - the Apple clients refuse the basic authentication without TLS

## Installation

### Using git and Composer

- Clone this repository into the `plugins` folder of your Admidio installation.
- Run `composer install --no-dev` inside the cloned repository.
- Open the plugin manager of Admidio and install and enable the plugin there.
- Enable **CardDAV server** and/or **CalDAV server** on the preferences page of
  the plugin (settings `dav_carddav_enabled` and `dav_caldav_enabled`). Enable
  **Calendar participation responses** (`dav_caldav_scheduling_enabled`) if
  clients should be able to answer yes / maybe / no for their own participation.
  The CardDAV and CalDAV sections also restrict the offered address books to selected
  roles (`dav_addressbook_roles`) and the offered calendars to a selection
  (`dav_calendar_categories`); an empty selection offers everything
  the requesting user may view.
- Optionally enable **HTML view in browser** (`dav_browser_enabled`) to inspect
  the DAV tree in a browser; the preferences page links to the endpoint.
- Configure **Maximum sync staleness** (`dav_sync_max_staleness_minutes`,
  default 15 minutes) to bound how long CardDAV and CalDAV clients may see a
  cached collection state before the plugin checks Admidio again. Set it to `0`
  to disable the cache and recalculate on every request.

### Using the zip file

Unzip the plugin into the `plugins` folder of your Admidio installation. A release
zip contains the sabre/dav library - `composer install` is only needed when you
install from git.

## The endpoint

All DAV requests are answered by one script:

    https://<your-admidio>/plugins/dav/modules/dav.php

Clients authenticate with HTTP basic auth: the username and password of the Admidio
login. Two caveats:

- Failed logins count into the invalid-login counter of Admidio: a client retrying
  with a wrong password can lock the account, exactly like repeated wrong logins on
  the login page.
- A user with a mandatory second factor (TOTP) cannot log in: basic auth has no path
  for the one-time password.

On nginx one more line belongs into the server block: nginx passes no Authorization
header to PHP-FPM on its own, and the DAV authentication needs it. The
[nginx.example](nginx.example) file shows it together with the autodiscovery
locations.

The names of the address books and calendars follow the language rules of
Admidio: there is no member-specific language, so every request is answered in
the system language, negotiated with the `Accept-Language` header the client
sends - a client set to English shows the names of the default calendars in
English, a German one shows them in German.

## Service discovery (optional)

CardDAV and CalDAV clients that are given only the host name ask for
`/.well-known/carddav` and `/.well-known/caldav` (RFC 6764). Redirects from there to
the endpoint let such clients find the server on their own.

This is optional: every client also accepts the full endpoint URL entered by hand,
and Thunderbird ignores the redirects entirely.

**Apache** - put a `.htaccess` file into the root of your website (or add the lines
to your vhost configuration). This repository ships the file
[htaccess.example](htaccess.example) for that: copy it, adjust the paths if your
Admidio is not installed in the root of your website, and rename it to `.htaccess`:

    Redirect 302 /.well-known/carddav /plugins/dav/modules/dav.php
    Redirect 302 /.well-known/caldav  /plugins/dav/modules/dav.php

**nginx** - nginx has no per-directory configuration; add the locations to your
server block. This repository ships the file [nginx.example](nginx.example) with
them, including the hosting-panel caveat:

    location = /.well-known/carddav { return 302 /plugins/dav/modules/dav.php; }
    location = /.well-known/caldav  { return 302 /plugins/dav/modules/dav.php; }

### Debugging

For a look at the raw DAV tree, enable **HTML view in browser** on the
preferences page of the plugin and open the endpoint URL in a browser: sabre/dav
then renders the tree as HTML. GET requests on collections are answered with
HTML instead of an error while it is on (downloads of individual cards and
events are unaffected), so switch it off again after debugging. The HTML view
is read-only and requires the same Admidio login via HTTP Basic authentication
as the DAV clients.

Further information in the [sabre/dav documentation](https://sabre.io/dav/).

## Client configuration

In the following, the server/location entries accept either the full endpoint URL
`https://<your-admidio>/plugins/dav/modules/dav.php`, or just your Admidio URL if
the autodiscovery redirects above are configured.

### CalDAV (calendars)

#### iOS (18.5)

- Settings/Apps/Calendar/Calendar Accounts
- Add Account
- Other
- Add CalDAV Account
- Enter the following information
  - Server: URL of your Admidio Installation (including https://)
  - User: your Admidio User Name (take care of upper/lower case)
  - Password: Your Admidio Password
  - Description: The Name you want to give the calendar
- Next

#### macOS Calendar (Sequoia 15.5)

- open the calendar app
- go to Calendar/Add Account
- select Other CalDAV Account
- Enter the following information
  - Account Type: Manual
  - Username: Your Admidio User Name (take care of upper/lower case)
  - Password: Your Admidio Password
  - Server Address: URL of your Admidio Installation (including https://)
- Sign In
- All calendars that are available for your account will be added to the Calendar App

#### Thunderbird (139.0.1)

- open the calendar in thunderbird
- New Calendar
- Select 'On the Network'
- Enter the following information
  - Username: Your Admidio User Name
  - Location: URL of your Admidio Installation
  - Click 'Find Calendars'
- Enter your Admidio password when asked for it
- Select the calendars that you want to subscribe to
- Click 'Subscribe'

### CardDAV (contacts)

#### iOS (18.5)

- Settings/Apps/Contacts/Contact Accounts
- Add Account
- Other
- Add CardDAV Account
- Enter the following information
  - Server: URL of your Admidio Installation (including https://)
  - User: Your Admidio User Name (take care of upper/lower case)
  - Password: Your Admidio Password
  - Description: The name you want to give this addressbook collection
- Next

#### macOS Contacts

- Contacts/Add Account
- Other Contacts Account...
- Enter the following information
  - CardDAV
  - Account Type: Manual
  - Username: Your Admidio User Name (take care of upper/lower case)
  - Password: Your Admidio Password
  - Server Address: URL of your Admidio Installation (including https://)
- The macOS Contacts App synchronizes only one address book per account, a
  long-known limitation (see the
  [sabre client notes](https://sabre.io/dav/clients/osx-addressbook/)), and
  it picks the address book with the lexically smallest URI. The plugin
  offers a combined address book (named with the Admidio term "All
  contacts", like the filter of the contact list) whose URI is made to
  sort ahead of every role book, so it is the one Apple takes. The
  administrator chooses on the preference page of the plugin which roles
  are offered as address books; the combined address book is made of the
  same roles, and every user sees only the members whose profiles they may
  view.

#### Thunderbird (139.0.1)

- Open the thunderbird address book
- Add CardDAV Address Book
- Enter the following information:
  - Username: Your Admidio User Name (take care of upper/lower case)
  - Location: URL of your Admidio Installation
  - Click 'Continue'
- Enter your Admidio username and password when asked for it
- Select the Addressbooks that you want to subscribe to
- Click 'Continue'
