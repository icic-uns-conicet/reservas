<?php

declare(strict_types=1);

namespace OCA\Reservas\Controller;

use OCA\Reservas\AppInfo\Application;
use OCA\Reservas\Service\CalendarFeedService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class SettingsController extends Controller
{
    public function __construct(
        string $appName,
        IRequest $request,
        private IConfig $config,
        private IGroupManager $groupManager,
        private LoggerInterface $logger,
        private CalendarFeedService $calendarFeedService,
    ) {
        parent::__construct($appName, $request);
    }

    public function save(
        ?array $recurringGroups = null,
        ?array $applicationGroups = null,
        string $recurringGroup = '',
        string $applicationGroup = '',
        string $calendarFeedAction = '',
        string $feedId = '',
        string $url = '',
        string $name = '',
    ): JSONResponse {
        if ($calendarFeedAction !== '') {
            return $this->handleCalendarFeedAction($calendarFeedAction, $feedId, $url, $name);
        }

        $this->logger->debug(
          'Reservas: ingreso al metodo save',
            ['app' => 'reservas']
        );

        $recurringGroups = $this->normalizeGroups($recurringGroups ?? ($recurringGroup === '' ? [] : [$recurringGroup]));
        $applicationGroups = $this->normalizeGroups($applicationGroups ?? ($applicationGroup === '' ? [] : [$applicationGroup]));
        if ($recurringGroups === null || $applicationGroups === null) {
            return new JSONResponse(['error' => 'La selección de grupos no es válida.'], Http::STATUS_BAD_REQUEST);
        }

        foreach ([...$recurringGroups, ...$applicationGroups] as $gid) {
            if ($gid !== '' && $this->groupManager->get($gid) === null) {
                return new JSONResponse([
                    'error' => 'El grupo seleccionado no existe.',
                ], Http::STATUS_BAD_REQUEST);
            }
        }

        $this->config->setAppValue(Application::APP_ID, 'recurring_group', json_encode($recurringGroups, JSON_THROW_ON_ERROR));
        $this->config->setAppValue(Application::APP_ID, 'application_group', json_encode($applicationGroups, JSON_THROW_ON_ERROR));

        return new JSONResponse(['success' => true]);
    }

    public function saveLegacy(
        string $recurringGroup = '',
        string $applicationGroup = '',
    ): JSONResponse {
        return $this->save(null, null, $recurringGroup, $applicationGroup);
    }

    private function handleCalendarFeedAction(
        string $action,
        string $feedId,
        string $url,
        string $name,
    ): JSONResponse {
        try {
            if ($action === 'add') {
                return new JSONResponse(
                    ['feed' => $this->calendarFeedService->addFeed($url, $name)],
                    Http::STATUS_CREATED,
                );
            }
            if ($action === 'sync') {
                $feed = $this->calendarFeedService->syncFeed($feedId);
                if ($feed === null) {
                    return new JSONResponse(['error' => 'No se encontró el calendario importado.'], Http::STATUS_NOT_FOUND);
                }

                return new JSONResponse(['feed' => $feed]);
            }
            if ($action === 'delete') {
                if (!$this->calendarFeedService->deleteFeed($feedId)) {
                    return new JSONResponse(['error' => 'No se encontró el calendario importado.'], Http::STATUS_NOT_FOUND);
                }

                return new JSONResponse(['success' => true]);
            }
        } catch (\InvalidArgumentException $exception) {
            return new JSONResponse(['error' => $exception->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\RuntimeException $exception) {
            $this->logger->warning('Could not process external calendar action', ['exception' => $exception]);
            return new JSONResponse(['error' => $exception->getMessage()], Http::STATUS_BAD_GATEWAY);
        }

        return new JSONResponse(['error' => 'La operación solicitada no es válida.'], Http::STATUS_BAD_REQUEST);
    }

    /**
     * @return list<string>|null
     */
    private function normalizeGroups(array $groups): ?array
    {
        foreach ($groups as $group) {
            if (!is_string($group)) {
                return null;
            }
        }

        return array_values(array_unique(array_filter(
            array_map('trim', $groups),
            static fn (string $group): bool => $group !== '',
        )));
    }
}
