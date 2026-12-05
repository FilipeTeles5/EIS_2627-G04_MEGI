<?php
declare(strict_types=1);

use Movio\BLL\DeliveryProposalWorkflowFactory;

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DeliveryProposalWorkflowFactory.php';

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
        movioRespond(200, ['proposals' => $proposals]);
    }

    $request = movioReadJsonRequest();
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
