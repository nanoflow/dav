<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Admidio\Events\Entity\Event;
use Admidio\Events\Service\EventParticipationService;
use Admidio\Events\ValueObject\Participants;
use Admidio\Infrastructure\Database;
use Admidio\Users\Entity\User;
use Sabre\VObject\Reader;

/**
 * Builds the iCalendar scheduling properties of an event for one viewer.
 *
 * The event export stays read-only calendar data. For CalDAV clients the projection additionally
 * carries the organizer and the attendee list, so a client can show the invitees and offer
 * yes / maybe / no for the requesting user. Other participants are exported with their display
 * name and an opaque account UUID instead of their email address. The organizer is a fixed
 * technical identity that matches no user, because an event can have several leaders and the
 * leadership can change, and clients hide the participation response from the organizer.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class EventSchedulingService
{
    /**
     * Calendar user address of the technical organizer identity.
     */
    private const TECHNICAL_ORGANIZER_URI = 'urn:uuid:3c2b1a09-8e7f-4d5c-9b6a-1029384756ab';

    /**
     * Display name of the technical organizer identity.
     */
    private const TECHNICAL_ORGANIZER_NAME = 'Admidio Kalender (System)';

    /**
     * @param Database $database The database connection.
     */
    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Return the calendar user address that identifies a user in iCalendar data.
     *
     * Users with an email address are identified by mailto:, everybody else by the stable UUID
     * of the user account. The same addresses are advertised by the DAV principal, so a client
     * can match its own ATTENDEE line.
     *
     * @param User $user User whose calendar user address should be built.
     * @return string Calendar user address URI.
     */
    public function getCalendarUserUri(User $user): string
    {
        $addresses = $this->getCalendarUserAddresses($user);
        return $addresses[0];
    }

    /**
     * Return all calendar user addresses that identify a user.
     *
     * @param User $user User whose addresses should be built.
     * @return array<int,string> Calendar user address URIs, most preferred first.
     */
    public function getCalendarUserAddresses(User $user): array
    {
        $addresses = array();
        $email = trim((string)$user->getValue('EMAIL', 'database'));
        if ($email !== '') {
            $addresses[] = 'mailto:' . html_entity_decode($email, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $userUuid = (string)$user->getValue('usr_uuid', 'database');
        if ($userUuid !== '') {
            $addresses[] = 'urn:uuid:' . $userUuid;
        }

        return $addresses;
    }

    /**
     * Return the scheduling properties of one event record for the given viewer.
     *
     * @param array<string,mixed> $eventRecord Event database row.
     * @param User|null $viewer The requesting user, or null for a viewer-independent export.
     * @return array{organizer:array{uri:string,name:string},attendees:array<int,array{uri:string,name:string,partstat:string,rsvp:bool}>}|null
     *         Organizer and attendee data, or null if the event has no participation.
     */
    public function getRecordSchedulingProperties(array $eventRecord, ?User $viewer): ?array
    {
        if ($viewer === null) {
            return null;
        }

        $event = new Event($this->database);
        $event->setArray($eventRecord);

        return $this->getSchedulingProperties($event, $viewer);
    }

    /**
     * Return the scheduling properties of an event for the given viewer.
     *
     * @param Event $event Event to build the properties for.
     * @param User|null $viewer The requesting user, or null for a viewer-independent export.
     * @return array{organizer:array{uri:string,name:string},attendees:array<int,array{uri:string,name:string,partstat:string,rsvp:bool}>}|null
     *         Organizer and attendee data, or null if the event has no participation.
     */
    public function getSchedulingProperties(Event $event, ?User $viewer): ?array
    {
        if ($viewer === null || (int)$event->getValue('dat_rol_id') <= 0) {
            return null;
        }

        $participationService = new EventParticipationService($this->database);
        $eventRoleId = (int)$event->getValue('dat_rol_id');
        $viewerId = (int)$viewer->getValue('usr_id');
        $viewerState = $participationService->getActiveState($event, $viewer);
        $viewerCanParticipate = $viewerState !== null || $event->possibleToParticipate($viewer);

        // The participant list is only exported if the viewer could also see the names of the
        // other participants in the event view of the web UI: the right to view the members of
        // the event role (this includes the per-event participant list setting), the leadership
        // of the event role or the event administrator right. Every other viewer only gets
        // their own attendee line, like the web UI shows only the own participation status.
        $viewerSeesParticipants = $viewer->hasRightViewRole($eventRoleId)
            || $viewer->isLeaderOfRole($eventRoleId)
            || $viewer->isAdministratorEvents();

        $attendees = array();
        $attendeeIds = array();
        if ($viewerSeesParticipants) {
            foreach ($this->getActiveParticipants($event) as $participant) {
                $participantId = (int)$participant['usr_id'];
                $attendee = $this->getAttendee($participant['user'], $participant['state'], $participantId === $viewerId);
                if ($attendee !== null) {
                    $attendees[] = $attendee;
                    $attendeeIds[$participantId] = true;
                }
            }
        }

        if ($viewerCanParticipate && !isset($attendeeIds[$viewerId])) {
            $viewerAttendee = $this->getAttendee($viewer, $viewerState, true);
            if ($viewerAttendee !== null) {
                $attendees[] = $viewerAttendee;
            }
        }

        if (count($attendees) === 0) {
            return null;
        }

        return array(
            'organizer' => array(
                'uri' => self::TECHNICAL_ORGANIZER_URI,
                'name' => self::TECHNICAL_ORGANIZER_NAME
            ),
            'attendees' => $attendees
        );
    }

    /**
     * Add the scheduling properties of one event resource to exported calendar data.
     *
     * The core iCalendar export renders the event data without viewer context. This method adds
     * the ORGANIZER and ATTENDEE properties to every VEVENT of the resource, which includes the
     * recurrence overrides of a recurring event.
     *
     * @param string $calendarData iCalendar data exported by the core export service.
     * @param array<string,mixed> $eventRecord Event row of the resource, the master row for a recurrence.
     * @param User|null $viewer The requesting user, or null to leave the data unchanged.
     * @return string iCalendar data with the scheduling properties of the viewer.
     */
    public function addSchedulingProperties(string $calendarData, array $eventRecord, ?User $viewer): string
    {
        if ($viewer === null) {
            return $calendarData;
        }

        $scheduling = $this->getRecordSchedulingProperties($eventRecord, $viewer);
        if ($scheduling === null) {
            return $calendarData;
        }

        $vObject = Reader::read($calendarData);
        foreach ($vObject->getComponents() as $component) {
            if ($component->name !== 'VEVENT') {
                continue;
            }

            if (isset($scheduling['organizer'])) {
                $parameters = array();
                if (($scheduling['organizer']['name'] ?? '') !== '') {
                    $parameters['CN'] = (string)$scheduling['organizer']['name'];
                }
                $parameters['SCHEDULE-AGENT'] = 'SERVER';
                $component->add('ORGANIZER', (string)$scheduling['organizer']['uri'], $parameters);
            }

            foreach ($scheduling['attendees'] ?? array() as $attendee) {
                $parameters = array(
                    'CUTYPE' => 'INDIVIDUAL',
                    'ROLE' => 'REQ-PARTICIPANT',
                    'PARTSTAT' => (string)$attendee['partstat']
                );
                if (!empty($attendee['rsvp'])) {
                    $parameters['RSVP'] = 'TRUE';
                }
                if (($attendee['name'] ?? '') !== '') {
                    $parameters['CN'] = (string)$attendee['name'];
                }
                $parameters['SCHEDULE-AGENT'] = 'SERVER';
                $component->add('ATTENDEE', (string)$attendee['uri'], $parameters);
            }
        }

        return $vObject->serialize();
    }

    /**
     * Return a stable fingerprint of the scheduling properties of a resource.
     *
     * The CalDAV backend adds the fingerprint to the content-based ETag. A response of the
     * requesting user therefore changes the ETag of exactly that user's resource, while the
     * resource of every other user stays unchanged.
     *
     * @param array<int,array<string,mixed>> $eventRecords Rows that form one calendar resource.
     * @param User|null $viewer The requesting user.
     * @return array<int,array<string,mixed>> Fingerprint data suitable for hashing.
     */
    public function getFingerprint(array $eventRecords, ?User $viewer): array
    {
        if ($viewer === null) {
            return array();
        }

        $fingerprint = array();
        foreach ($eventRecords as $eventRecord) {
            $fingerprint[] = array(
                'id' => (int)($eventRecord['dat_id'] ?? 0),
                'role' => (int)($eventRecord['dat_rol_id'] ?? 0),
                'scheduling' => $this->getRecordSchedulingProperties($eventRecord, $viewer)
            );
        }

        return $fingerprint;
    }

    /**
     * Return the active participants of the event participation role.
     *
     * @param Event $event Event whose participation role should be read.
     * @return array<int,array{usr_id:int,state:int,user:User}> Active participants with normalized state.
     */
    private function getActiveParticipants(Event $event): array
    {
        $roleId = (int)$event->getValue('dat_rol_id');
        if ($roleId <= 0) {
            return array();
        }

        $participants = new Participants($this->database, $roleId);
        $entries = $participants->getParticipantsArray();
        if (!is_array($entries)) {
            return array();
        }

        $activeParticipants = array();
        foreach ($entries as $entry) {
            $userId = (int)$entry['usrId'];
            $user = new User($this->database, userId: $userId);
            if ((string)$user->getValue('usr_uuid', 'database') === '') {
                continue;
            }
            $activeParticipants[] = array(
                'usr_id' => $userId,
                'state' => (int)$entry['approved'],
                'user' => $user
            );
        }

        return $activeParticipants;
    }

    /**
     * Build the attendee data of one participant.
     *
     * The requesting user gets their calendar user address so the client can match its own
     * ATTENDEE line. Other participants are exported with their opaque account UUID and display
     * name, without exposing their email address.
     *
     * @param User $user Participant user.
     * @param int|null $state Participation state, or null if the user has not responded yet.
     * @param bool $isViewer Whether this attendee is the requesting user.
     * @return array{uri:string,name:string,partstat:string,rsvp:bool}|null Attendee data, or null if the user has no URI.
     */
    private function getAttendee(User $user, ?int $state, bool $isViewer): ?array
    {
        $addresses = $this->getCalendarUserAddresses($user);
        if (count($addresses) === 0) {
            return null;
        }

        $uri = $isViewer ? $addresses[0] : 'urn:uuid:' . (string)$user->getValue('usr_uuid', 'database');
        $partstat = match ($state) {
            Participants::STATE_ATTENDING => 'ACCEPTED',
            Participants::STATE_TENTATIVE => 'TENTATIVE',
            Participants::STATE_REFUSED => 'DECLINED',
            default => 'NEEDS-ACTION'
        };

        return array(
            'uri' => $uri,
            'name' => $this->getDisplayName($user),
            'partstat' => $partstat,
            'rsvp' => $isViewer && ($state === null || $state === Participants::STATE_INVITED)
        );
    }

    /**
     * Return the display name of a user for the CN parameter.
     *
     * @param User $user User whose name should be read.
     * @return string Decoded display name, or an empty string if the user has no name.
     */
    private function getDisplayName(User $user): string
    {
        $name = trim(
            html_entity_decode(
                trim((string)$user->getValue('FIRST_NAME', 'database')) . ' '
                . trim((string)$user->getValue('LAST_NAME', 'database')),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            )
        );

        return $name === '' ? (string)$user->getValue('usr_login_name', 'database') : $name;
    }
}
