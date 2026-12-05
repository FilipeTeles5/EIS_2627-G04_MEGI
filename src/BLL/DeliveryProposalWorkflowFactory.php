<?php
declare(strict_types=1);

namespace Movio\BLL;

use Movio\DAL\CourierOrderHistoryRepository;
use Movio\DAL\CourierProximityRepository;
use Movio\DAL\CourierVehicleRepository;
use Movio\DAL\DeliveryProposalRepository;
use Movio\DAL\RoutePoolRepository;
use Movio\Services\VehicleDocumentStorage;
use PDO;

require_once dirname(__DIR__) . '/DAL/CourierOrderHistoryRepository.php';
require_once dirname(__DIR__) . '/DAL/CourierProximityRepository.php';
require_once dirname(__DIR__) . '/DAL/CourierVehicleRepository.php';
require_once dirname(__DIR__) . '/DAL/DeliveryProposalRepository.php';
require_once dirname(__DIR__) . '/DAL/RoutePoolRepository.php';
require_once dirname(__DIR__) . '/BLL/CourierOrderHistoryService.php';
require_once dirname(__DIR__) . '/BLL/CourierRouteMapService.php';
require_once dirname(__DIR__) . '/BLL/CourierVehicleService.php';
require_once dirname(__DIR__) . '/BLL/CourierProximityService.php';
require_once dirname(__DIR__) . '/BLL/RoutePoolService.php';
require_once dirname(__DIR__) . '/BLL/DeliveryProposalService.php';
require_once dirname(__DIR__) . '/BLL/DeliveryProposalWorkflowService.php';
require_once dirname(__DIR__) . '/Services/VehicleDocumentStorage.php';

final class DeliveryProposalWorkflowFactory
{
    public static function create(PDO $pdo): DeliveryProposalWorkflowService
    {
        $documentStorage = new VehicleDocumentStorage();
        $vehicleService = new CourierVehicleService(
            new CourierVehicleRepository($pdo),
            $documentStorage
        );
        $proposalRepository = new DeliveryProposalRepository($pdo);
        $proposalService = new DeliveryProposalService(
            $pdo,
            $proposalRepository,
            new RoutePoolService(new RoutePoolRepository($pdo), $documentStorage),
            $vehicleService
        );
        $proximityService = new CourierProximityService(
            new CourierProximityRepository($pdo),
            new CourierOrderHistoryRepository($pdo),
            $vehicleService
        );

        return new DeliveryProposalWorkflowService(
            $proposalService,
            $proximityService,
            $proposalRepository
        );
    }
}
