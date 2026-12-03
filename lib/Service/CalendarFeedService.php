<?php

declare(strict_types=1);

namespace OCA\Reservas\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Reservas\AppInfo\Application;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\EventIterator;

class CalendarFeedService
{
    private const CONFIG_KEY = 'calendar_feeds';
    private const FEED_DIRECTORY = 'calendar-feeds';
    private const MAX_FEEDS = 20;
    private const MAX_ICS_BYTES = 1_000_000;
    private const MAX_EVENTS_PER_RANGE = 5000;
    private const MAX_RECURRENCES_TO_SKIP = 3000;
    private const EVENT_COLOR = '#64748b';

    public function __construct(
        private IConfig $config,
        private IAppData $appData,
        private IClientService $clientService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<array{id: string, name: string, url: string, lastSynced: string, eventCount: int}>
     */
    public function listFeeds(): array
    {
        return array_map(
            static fn (array $feed): array => self::metadata($feed),
            $this->readFeeds(),
        );
    }

    /**
     * @return array{id: string, name: string, url: string, lastSynced: string, eventCount: int}
     */
    public function addFeed(string $url, string $name = ''): array
    {
        $url = $this->validateUrl($url);
        $name = $this->validateName($name);
        $feeds = $this->readFeeds();
        if (count($feeds) >= self::MAX_FEEDS) {
            throw new InvalidArgumentException('Se alcanzó el máximo de calendarios externos.');
        }
        foreach ($feeds as $feed) {
            if ($feed['url'] === $url) {
                throw new InvalidArgumentException('Ese calendario ya está importado.');
            }
        }

        [$ics, $calendarName, $eventCount] = $this->downloadCalendar($url);
        $feed = [
            'id' => bin2hex(random_bytes(16)),
            'name' => $name !== '' ? $name : ($calendarName !== '' ? $calendarName : 'Calendario importado'),
            'url' => $url,
            'lastSynced' => (new DateTimeImmutable())->format(DATE_ATOM),
            'eventCount' => $eventCount,
        ];

        $this->getFeedFolder()->newFile($feed['id'] . '.ics', $ics);
        $feeds[] = $feed;
        $this->saveFeeds($feeds);

        return self::metadata($feed);
    }

    /**
     * @return array{id: string, name: string, url: string, lastSynced: string, eventCount: int}|null
     */
    public function syncFeed(string $feedId): ?array
    {
        $feeds = $this->readFeeds();
        foreach ($feeds as $index => $feed) {
            if ($feed['id'] !== $feedId) {
                continue;
            }

            [$ics, $calendarName, $eventCount] = $this->downloadCalendar($feed['url']);
            $folder = $this->getFeedFolder();
            if ($folder->fileExists($feedId . '.ics')) {
                $folder->getFile($feedId . '.ics')->putContent($ics);
            } else {
                $folder->newFile($feedId . '.ics', $ics);
            }

            if ($feed['name'] === 'Calendario importado' && $calendarName !== '') {
                $feed['name'] = $calendarName;
            }
            $feed['lastSynced'] = (new DateTimeImmutable())->format(DATE_ATOM);
            $feed['eventCount'] = $eventCount;
            $feeds[$index] = $feed;
            $this->saveFeeds($feeds);

            return self::metadata($feed);
        }

        return null;
    }

    public function deleteFeed(string $feedId): bool
    {
        $feeds = $this->readFeeds();
        $index = null;
        foreach ($feeds as $feedIndex => $feed) {
            if ($feed['id'] === $feedId) {
                $index = $feedIndex;
                break;
            }
        }
        if ($index === null) {
            return false;
        }

        $folder = $this->getFeedFolder();
        if ($folder->fileExists($feedId . '.ics')) {
            $folder->getFile($feedId . '.ics')->delete();
        }
        array_splice($feeds, $index, 1);
        $this->saveFeeds($feeds);

        return true;
    }

    /**
     * @return list<array{event: array<string, mixed>, conflict: array<string, mixed>}>
     */
    public function getEvents(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $events = [];
        foreach ($this->readFeeds() as $feed) {
            $ics = $this->readFeedContent($feed['id']);
            $calendar = $this->parseCalendar($ics);
            $events = array_merge(
                $events,
                $this->expandCalendar(
                    $calendar,
                    $feed,
                    $from,
                    $to,
                    self::MAX_EVENTS_PER_RANGE - count($events),
                ),
            );
            if (count($events) > self::MAX_EVENTS_PER_RANGE) {
                throw new \RuntimeException('Los calendarios importados generan demasiados eventos para este período.');
            }
        }

        return $events;
    }

    /**
     * @return list<array{id: string, name: string, url: string, lastSynced: string, eventCount: int}>
     */
    private function readFeeds(): array
    {
        $json = $this->config->getAppValue(Application::APP_ID, self::CONFIG_KEY, '[]');
        $feeds = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($feeds)) {
            throw new \RuntimeException('No se pudo leer la configuración de calendarios externos.');
        }

        return array_values(array_filter($feeds, static fn (mixed $feed): bool =>
            is_array($feed)
            && isset($feed['id'], $feed['name'], $feed['url'], $feed['lastSynced'], $feed['eventCount'])
            && is_string($feed['id'])
            && is_string($feed['name'])
            && is_string($feed['url'])
            && is_string($feed['lastSynced'])
            && is_numeric($feed['eventCount'])
        ));
    }

    /**
     * @param list<array<string, mixed>> $feeds
     */
    private function saveFeeds(array $feeds): void
    {
        $this->config->setAppValue(
            Application::APP_ID,
            self::CONFIG_KEY,
            json_encode($feeds, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array<string, mixed> $feed
     * @return array{id: string, name: string, url: string, lastSynced: string, eventCount: int}
     */
    private static function metadata(array $feed): array
    {
        return [
            'id' => $feed['id'],
            'name' => $feed['name'],
            'url' => $feed['url'],
            'lastSynced' => $feed['lastSynced'],
            'eventCount' => (int)$feed['eventCount'],
        ];
    }

    private function validateUrl(string $url): string
    {
        $url = trim($url);
        if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Indica una URL válida de calendario ICS.');
        }

        $parts = parse_url($url);
        if (!is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)
        ) {
            throw new InvalidArgumentException('La URL debe ser HTTPS pública y usar el puerto estándar.');
        }

        $host = strtolower(rtrim((string)$parts['host'], '.'));
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $this->assertPublicAddress($host);
            return $url;
        }

        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($records) || $records === []) {
            throw new InvalidArgumentException('No se pudo resolver el dominio público de la URL.');
        }
        $resolvedAddresses = 0;
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $resolvedAddresses++;
                $this->assertPublicAddress($address);
            }
        }
        if ($resolvedAddresses === 0) {
            throw new InvalidArgumentException('La URL debe resolver a una dirección IP pública.');
        }

        return $url;
    }

    private function assertPublicAddress(string $address): void
    {
        if (filter_var(
            $address,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false) {
            throw new InvalidArgumentException('La URL debe resolver a una dirección IP pública.');
        }
    }

    private function validateName(string $name): string
    {
        $name = trim($name);
        if (mb_strlen($name) > 120 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new InvalidArgumentException('El nombre del calendario no puede superar los 120 caracteres.');
        }

        return $name;
    }

    /**
     * @return array{string, string, int}
     */
    private function downloadCalendar(string $url): array
    {
        try {
            $response = $this->clientService->newClient()->get($url, [
                'allow_redirects' => false,
                'connect_timeout' => 10,
                'timeout' => 20,
            ]);
        } catch (\Exception $exception) {
            $this->logger->warning('Could not fetch external calendar feed', ['exception' => $exception]);
            throw new \RuntimeException('No se pudo acceder al calendario remoto. Verifica la URL HTTPS pública.');
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new \RuntimeException('El calendario remoto respondió con un error HTTP.');
        }

        $body = $response->getBody();
        if (is_resource($body)) {
            $ics = stream_get_contents($body, self::MAX_ICS_BYTES + 1);
        } elseif (is_string($body)) {
            $ics = $body;
        } else {
            throw new \RuntimeException('No se pudo leer el contenido del calendario remoto.');
        }
        if (!is_string($ics) || $ics === '' || strlen($ics) > self::MAX_ICS_BYTES) {
            throw new \RuntimeException('El calendario remoto está vacío o supera el tamaño máximo permitido.');
        }

        $calendar = $this->parseCalendar($ics);
        $name = isset($calendar->{'X-WR-CALNAME'}) ? trim((string)$calendar->{'X-WR-CALNAME'}) : '';

        return [$ics, $name, count($calendar->select('VEVENT'))];
    }

    private function parseCalendar(string $ics): VCalendar
    {
        try {
            $calendar = Reader::read($ics);
        } catch (\Exception $exception) {
            $this->logger->warning('Invalid external calendar feed', ['exception' => $exception]);
            throw new \RuntimeException('La respuesta no contiene un calendario ICS válido.');
        }

        if (!$calendar instanceof VCalendar || $calendar->select('VEVENT') === []) {
            throw new \RuntimeException('El calendario ICS no contiene eventos.');
        }
        foreach ($calendar->select('VEVENT') as $component) {
            if (!isset($component->UID) || trim((string)$component->UID) === '' || !isset($component->DTSTART)) {
                throw new \RuntimeException('El calendario ICS contiene un evento sin UID o fecha de inicio.');
            }
        }

        return $calendar;
    }

    /**
     * @param array<string, mixed> $feed
     * @return list<array{event: array<string, mixed>, conflict: array<string, mixed>}>
     */
    private function expandCalendar(
        VCalendar $calendar,
        array $feed,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        int $remainingLimit,
    ): array {
        $eventsByUid = [];
        foreach ($calendar->select('VEVENT') as $component) {
            $uid = isset($component->UID) ? trim((string)$component->UID) : '';
            if ($uid !== '') {
                $eventsByUid[$uid][] = $component;
            }
        }

        $events = [];
        foreach ($eventsByUid as $uid => $components) {
            $iterator = new EventIterator($components, null, $from->getTimezone());
            $skipped = 0;
            while ($iterator->valid() && $iterator->getDtEnd() <= $from) {
                if (++$skipped > self::MAX_RECURRENCES_TO_SKIP) {
                    throw new \RuntimeException('Un calendario contiene una serie demasiado extensa para expandir.');
                }
                $iterator->next();
            }

            while ($iterator->valid() && $iterator->getDtStart() < $to) {
                if (count($events) >= $remainingLimit) {
                    throw new \RuntimeException('Los calendarios importados generan demasiados eventos para este período.');
                }
                $component = $iterator->getEventObject();
                if (strtoupper((string)($component->STATUS ?? '')) !== 'CANCELLED') {
                    $start = $iterator->getDtStart();
                    $end = $iterator->getDtEnd();
                    if ($start instanceof DateTimeInterface && $end instanceof DateTimeInterface && $end > $start) {
                        $allDay = !$component->DTSTART->hasTime();
                        $startValue = $allDay ? $start->format('Y-m-d') : $start->format(DATE_ATOM);
                        $endValue = $allDay ? $end->format('Y-m-d') : $end->format(DATE_ATOM);
                        $title = isset($component->SUMMARY) ? trim((string)$component->SUMMARY) : '(Sin título)';
                        $id = 'feed:' . $feed['id'] . ':' . hash('sha256', $uid) . ':' . $start->format('Ymd\THis');
                        $events[] = [
                            'event' => [
                                'id' => $id,
                                'title' => $title !== '' ? $title : '(Sin título)',
                                'start' => $startValue,
                                'end' => $endValue,
                                'allDay' => $allDay,
                                'roomKey' => null,
                                'location' => $feed['name'],
                                'isImported' => true,
                                'isRecurring' => isset($component->RRULE)
                                    || isset($component->RDATE)
                                    || count($components) > 1,
                                'backgroundColor' => self::EVENT_COLOR,
                                'borderColor' => self::EVENT_COLOR,
                                'textColor' => '#fff',
                            ],
                            'conflict' => [
                                'uid' => $id,
                                'allDay' => $allDay,
                                'objects' => [[
                                    'DTSTART' => DateTimeImmutable::createFromInterface($start),
                                    'DTEND' => DateTimeImmutable::createFromInterface($end),
                                    'SUMMARY' => $title,
                                    'STATUS' => 'CONFIRMED',
                                ]],
                            ],
                        ];
                    }
                }
                $iterator->next();
            }
        }

        return $events;
    }

    private function readFeedContent(string $feedId): string
    {
        $folder = $this->getFeedFolder();
        try {
            return $folder->getFile($feedId . '.ics')->getContent();
        } catch (NotFoundException $exception) {
            $this->logger->error('Imported calendar file is missing', ['feedId' => $feedId]);
            throw new \RuntimeException('No se encontró el contenido de un calendario importado.', 0, $exception);
        }
    }

    private function getFeedFolder(): ISimpleFolder
    {
        try {
            return $this->appData->getFolder(self::FEED_DIRECTORY);
        } catch (NotFoundException) {
            return $this->appData->newFolder(self::FEED_DIRECTORY);
        }
    }
}
