<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use Admidio\Events\Entity\Event;
use Admidio\Events\Service\EventICalSchedulingService;
use Admidio\Events\Service\EventParticipationService;
use Admidio\Infrastructure\Exception as AdmidioException;
use Sabre\CalDAV\Schedule\IOutbox;
use Sabre\CalDAV\Schedule\Plugin as BaseSchedulePlugin;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\ParseException;
use Sabre\VObject\Reader;

/**
 * CalDAV scheduling plugin of the DAV plugin.
 *
 * The plugin advertises the scheduling properties of RFC 6638 so clients offer accept / maybe /
 * decline for the events in the projected calendars. A client sends its answer as an iTIP REPLY
 * to the scheduling outbox. That reply is the only write operation of the DAV endpoint: it
 * changes the participation state of the authenticated user through the core participation
 * service and never modifies the calendar resources themselves.
 *
 * The inherited scheduling plugin implements only free-busy requests on the outbox. This class
 * adds iTIP REPLY handling and rejects every other calendar object write path through the
 * read-only ACL of the calendars.
 */
class DavSchedulePlugin extends BaseSchedulePlugin
{
    use BackendFunctions;

    /**
     * Do not trigger sabre's automatic iTIP delivery when a calendar object is changed.
     *
     * Participation responses are applied directly by the calendar backend and the outbox handler.
     * Letting sabre's broker send invitations or replies would create scheduling messages that the
     * projected calendars cannot store.
     *
     * @param RequestInterface $request HTTP request of the write operation
     * @param ResponseInterface $response HTTP response of the write operation
     * @param VCalendar $vCal Parsed calendar data of the request
     * @param string $calendarPath Path of the calendar collection
     * @param bool $modified Whether a plugin modified the calendar data
     * @param bool $isNew Whether the calendar object is new
     * @return void
     */
    public function calendarObjectChange(RequestInterface $request, ResponseInterface $response, VCalendar $vCal, $calendarPath, &$modified, $isNew)
    {
    }

    /**
     * Handle a POST to a principal's scheduling outbox.
     *
     * An iTIP REPLY is applied to the participation of the authenticated user. Other requests,
     * such as free-busy queries, are passed to the sabre implementation.
     *
     * @param IOutbox $outboxNode Outbox the request was posted to
     * @param RequestInterface $request Incoming HTTP request
     * @param ResponseInterface $response Response that is sent back to the client
     * @return void
     * @throws BadRequest If the request body is not a valid iTIP message
     * @throws Forbidden If the outbox does not belong to the authenticated user
     * @throws NotFound If the referenced event is not visible to the authenticated user
     */
    public function outboxRequest(IOutbox $outboxNode, RequestInterface $request, ResponseInterface $response)
    {
        try {
            $vObject = Reader::read($request->getBody());
        } catch (ParseException $exception) {
            throw new BadRequest('The request body must be a valid iCalendar object. Parse error: ' . $exception->getMessage());
        }

        $method = strtoupper((string)$vObject->METHOD);

        if ($method === 'REPLY' && count($this->getVEventComponents($vObject)) > 0) {
            $this->handleReply($outboxNode, $vObject, $response);
            $vObject->destroy();
            return;
        }

        $vObject->destroy();
        parent::outboxRequest($outboxNode, $request, $response);
    }

    /**
     * Apply an iTIP REPLY to the participation of the authenticated user.
     *
     * @param IOutbox $outboxNode Outbox the reply was posted to
     * @param VCalendar $vObject Parsed iTIP message
     * @param ResponseInterface $response Response that is sent back to the client
     * @return void
     * @throws BadRequest If the reply has no usable attendee or participation status
     * @throws Forbidden If the outbox belongs to another principal
     * @throws NotFound If the referenced event is not visible to the user
     */
    private function handleReply(IOutbox $outboxNode, VCalendar $vObject, ResponseInterface $response): void
    {
        global $gDb;

        $owner = (string)$outboxNode->getOwner();
        $aclPlugin = $this->server->getPlugin('acl');
        $currentPrincipal = $aclPlugin !== null ? $aclPlugin->getCurrentUserPrincipal() : null;
        if ($currentPrincipal === null || (string)$currentPrincipal !== $owner) {
            throw new Forbidden('A scheduling reply may only be sent to the outbox of the authenticated user');
        }

        $user = $this->getUserByLoginName($this->getLoginNameFromPrincipalUri($owner));
        if ($user === null) {
            throw new Forbidden('The authenticated principal is not an active user');
        }

        $schedulingService = new EventICalSchedulingService($gDb);
        $userAddresses = array_map(
            static fn(string $address): string => strtolower(trim($address)),
            $schedulingService->getCalendarUserAddresses($user)
        );

        $eventUid = null;
        $organizer = '';
        $participationStates = array();

        foreach ($this->getVEventComponents($vObject) as $component) {
            $componentUid = trim((string)$component->UID);
            if ($componentUid === '') {
                throw new BadRequest('A scheduling reply must contain a UID');
            }
            if ($eventUid === null) {
                $eventUid = $componentUid;
            } elseif ($eventUid !== $componentUid) {
                throw new BadRequest('A scheduling reply must refer to one event UID');
            }

            if ($organizer === '' && isset($component->ORGANIZER)) {
                $organizer = trim((string)$component->ORGANIZER);
            }

            foreach ($component->SELECT('ATTENDEE') as $attendee) {
                $address = strtolower(trim((string)$attendee->getValue()));
                if (!in_array($address, $userAddresses, true)) {
                    continue;
                }

                $partstatProperty = $attendee['PARTSTAT'] ?? null;
                $partstat = $partstatProperty !== null ? strtoupper(trim((string)$partstatProperty->getValue())) : '';
                if ($partstat === '') {
                    throw new BadRequest('The attendee of a scheduling reply must contain a PARTSTAT');
                }
                $participationStates[$partstat] = true;
            }
        }

        if (count($participationStates) === 0) {
            throw new BadRequest('The reply does not contain an attendee address of the authenticated user');
        }
        if (count($participationStates) > 1) {
            throw new BadRequest('The reply contains conflicting participation statuses');
        }

        $partstat = (string)array_key_first($participationStates);
        $mode = match ($partstat) {
            'ACCEPTED' => EventParticipationService::MODE_ATTEND,
            'TENTATIVE' => EventParticipationService::MODE_TENTATIVE,
            'DECLINED' => EventParticipationService::MODE_CANCEL,
            default => throw new BadRequest('Unsupported participation status "' . $partstat . '"')
        };

        $event = new Event($gDb);
        if ($eventUid === null || !$event->readDataByUuid($eventUid)) {
            throw new NotFound('The event of the scheduling reply was not found');
        }

        $calendarIds = array_column((new CalendarBackend())->getCalendarsForUser($owner), 'id');
        $categoryUuid = (string)$event->getValue('cat_uuid', 'database');
        if (!in_array($categoryUuid, $calendarIds, true)) {
            throw new NotFound('The event of the scheduling reply is not visible to the user');
        }

        $recipient = $organizer !== ''
            ? $organizer
            : ($userAddresses[0] ?? ('urn:uuid:' . (string)$user->getValue('usr_uuid', 'database')));

        try {
            (new EventParticipationService($gDb))->changeParticipation($event, $user, $mode, $user);
        } catch (AdmidioException $exception) {
            $this->sendScheduleResponse($response, $recipient, '3.5;' . $this->formatStatusText($exception->getMessage()));
            return;
        }

        if ($this->getSyncMaxStalenessMinutes() > 0) {
            (new SyncState())->invalidateCachedHead(SyncState::TYPE_CALENDAR, $categoryUuid);
        }

        $this->sendScheduleResponse($response, $recipient, '2.0;Success');
    }

    /**
     * Return the VEVENT components of a parsed iCalendar object.
     *
     * @param VCalendar $vObject Parsed iCalendar object
     * @return array<int,\Sabre\VObject\Component> VEVENT components in document order
     */
    private function getVEventComponents(VCalendar $vObject): array
    {
        $components = array();
        foreach ($vObject->getComponents() as $component) {
            if ($component->name === 'VEVENT') {
                $components[] = $component;
            }
        }

        return $components;
    }

    /**
     * Write the CalDAV schedule-response document for one recipient.
     *
     * @param ResponseInterface $response Response to write to
     * @param string $recipient Calendar user address of the recipient
     * @param string $requestStatus RFC 6638 request-status value
     * @return void
     */
    private function sendScheduleResponse(ResponseInterface $response, string $recipient, string $requestStatus): void
    {
        $document = new \DOMDocument('1.0', 'utf-8');
        $scheduleResponse = $document->createElement('cal:schedule-response');
        $scheduleResponse->setAttribute('xmlns:cal', self::NS_CALDAV);
        $scheduleResponse->setAttribute('xmlns:d', 'DAV:');
        $document->appendChild($scheduleResponse);

        $responseElement = $document->createElement('cal:response');
        $recipientElement = $document->createElement('cal:recipient');
        $hrefElement = $document->createElement('d:href');
        $hrefElement->appendChild($document->createTextNode($recipient));
        $recipientElement->appendChild($hrefElement);
        $responseElement->appendChild($recipientElement);

        $statusElement = $document->createElement('cal:request-status');
        $statusElement->appendChild($document->createTextNode($requestStatus));
        $responseElement->appendChild($statusElement);

        $scheduleResponse->appendChild($responseElement);

        $response->setStatus(200);
        $response->setHeader('Content-Type', 'application/xml; charset=utf-8');
        $response->setBody($document->saveXML());
    }

    /**
     * Make an Admidio error message usable as the text part of a request-status value.
     *
     * @param string $message Error message
     * @return string Single-line status text
     */
    private function formatStatusText(string $message): string
    {
        return trim((string)preg_replace('/\s+/', ' ', $message));
    }
}
