<?php
declare(strict_types=1);

use Movio\BLL\DeliveryProposalWorkflowFactory;

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DeliveryProposalWorkflowFactory.php';

// List pending proposals and available orders, or accept an order or respond to a proposal.
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or POST.']);
}
$courierId = movioRequireRole('courier');

try {
    $pdo = movioDatabase();
    $workflow = DeliveryProposalWorkflowFactory::create($pdo);

    if ($method === 'GET') {
        $proposals = $workflow->getPendingProposalsForCourier($courierId);
        $availableOrders = $workflow->getGenerallyAvailableOrdersForCourier($courierId);
        movioRespond(200, [
            'proposals' => $proposals,
            'available_orders' => $availableOrders,
        ]);
    }

    $request = movioReadJsonRequest();
    if (($request['action'] ?? null) === 'accept_available_order') {
        $orderId = filter_var($request['order_id'] ?? null, FILTER_VALIDATE_INT);
        if ($orderId === false || $orderId === null || $orderId < 1) {
            movioRespond(422, ['error' => 'order_id must be a positive integer.']);
        }
        movioRespond(
            200,
            $workflow->acceptGenerallyAvailableOrder((int) $orderId, $courierId)
        );
    }

    $proposalId = filter_var($request['proposal_id'] ?? null, FILTER_VALIDATE_INT);
    $decision = $request['decision'] ?? null;
    if ($proposalId === false || $proposalId === null || $proposalId < 1) {
        movioRespond(422, ['error' => 'proposal_id must be a positive integer.']);
    }
    if (!is_string($decision) || !in_array($decision, ['accepted', 'rejected'], true)) {
        movioRespond(422, ['error' => 'decision must be accepted or rejected.']);
    }

    $result = $workflow->respondToProposal((int) $proposalId, $courierId, $decision);
    movioRespond(200, $result);
} catch (InvalidArgumentException $exception) {
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (OutOfBoundsException $exception) {
    movioRespond(404, ['error' => $exception->getMessage()]);
} catch (OverflowException | DomainException $exception) {
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not process delivery proposals.']);
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not process delivery proposals.']);
}
