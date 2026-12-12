<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\StaffVehicleReviewRepository;
use Movio\Services\VehicleDocumentStorage;
use RuntimeException;

// Loads vehicle review data and applies staff approval decisions.
final class StaffVehicleReviewService
{
    private StaffVehicleReviewRepository $repository;
    private VehicleDocumentStorage $documentStorage;

    public function __construct(
        StaffVehicleReviewRepository $repository,
        VehicleDocumentStorage $documentStorage
    ) {
        $this->repository = $repository;
        $this->documentStorage = $documentStorage;
    }

    // Calculate document eligibility, review flags, and decision history for staff.
    public function getReviewData(): array
    {
        $vehicles = $this->repository->getVehiclesForReview();
        foreach ($vehicles as &$vehicle) {
            if (VehicleDocumentPolicy::requiresDocuments($vehicle['type_name'])) {
                $vehicle['insurance_document_status'] = $this->documentStorage->documentStatus(
                    is_string($vehicle['insurance_expiry_date'])
                        ? $vehicle['insurance_expiry_date']
                        : null,
                    is_string($vehicle['insurance_expiry_doc'])
                        ? $vehicle['insurance_expiry_doc']
                        : null
                );
                $vehicle['inspection_document_status'] = $this->documentStorage->documentStatus(
                    is_string($vehicle['inspection_expiry_date'])
                        ? $vehicle['inspection_expiry_date']
                        : null,
                    is_string($vehicle['inspection_expiry_doc'])
                        ? $vehicle['inspection_expiry_doc']
                        : null
                );
                $vehicle['documents_eligible'] =
                    in_array($vehicle['insurance_document_status'], ['valid', 'expiring'], true) &&
                    in_array($vehicle['inspection_document_status'], ['valid', 'expiring'], true);
            } else {
                $vehicle['insurance_document_status'] = 'not_required';
                $vehicle['inspection_document_status'] = 'not_required';
                $vehicle['documents_eligible'] = true;
            }
            $vehicle['needs_review'] = $vehicle['approval_status'] === 'pending' ||
                ($vehicle['approval_status'] === 'approved' && !$vehicle['documents_eligible']);

            unset($vehicle['insurance_expiry_doc'], $vehicle['inspection_expiry_doc']);
        }
        unset($vehicle);

        return [
            'vehicles' => $vehicles,
            'applications' => array_values(array_filter(
                $vehicles,
                static fn(array $vehicle): bool => $vehicle['needs_review']
            )),
            'history' => $this->repository->getDecisionHistory(),
        ];
    }

    // Validate a status transition and required documents before saving and auditing the staff decision.
    public function decide(int $staffId, int $vehicleId, mixed $decision, mixed $comment): array
    {
        if ($vehicleId < 1) {
            throw new InvalidArgumentException('A valid vehicle ID is required.');
        }
        if (!is_string($decision) || !in_array($decision, ['pending', 'approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Decision must be pending, approved or rejected.');
        }
        if (!is_string($comment)) {
            throw new InvalidArgumentException('Review comment must be text.');
        }
        $comment = trim($comment);
        if ($decision === 'rejected' && preg_match('/^.{10,2000}$/us', $comment) !== 1) {
            throw new InvalidArgumentException('A rejection reason of 10 to 2000 characters is required.');
        }
        if ($decision === 'approved' && $comment === '') {
            $comment = 'Vehicle approved by Staff.';
        } elseif ($decision === 'pending' && $comment === '') {
            $comment = 'Vehicle returned for Staff review.';
        }
        if (strlen($comment) > 2000) {
            throw new InvalidArgumentException('Review comment must not exceed 2000 bytes.');
        }

        $vehicle = $this->repository->getVehicleForDecision($vehicleId);
        if ($vehicle === false) {
            throw new \OutOfBoundsException('Vehicle application was not found.');
        }
        $currentStatus = $vehicle['approval_status'];
        $allowedTransitions = [
            'pending' => ['approved', 'rejected'],
            'approved' => ['rejected'],
            'rejected' => ['pending'],
        ];
        if (!in_array($decision, $allowedTransitions[$currentStatus] ?? [], true)) {
            throw new DomainException('This vehicle cannot make that status transition.');
        }
        if ($this->repository->hasActiveRoute($vehicleId)) {
            throw new DomainException('Vehicle status cannot be changed while it is on an active route.');
        }
        if ($decision === 'approved' &&
            VehicleDocumentPolicy::requiresDocuments($vehicle['type_name']) &&
            (!$this->documentStorage->isDocumentEligible(
                is_string($vehicle['insurance_expiry_date'])
                    ? $vehicle['insurance_expiry_date']
                    : null,
                is_string($vehicle['insurance_expiry_doc'])
                    ? $vehicle['insurance_expiry_doc']
                    : null
            ) || !$this->documentStorage->isDocumentEligible(
                is_string($vehicle['inspection_expiry_date'])
                    ? $vehicle['inspection_expiry_date']
                    : null,
                is_string($vehicle['inspection_expiry_doc'])
                    ? $vehicle['inspection_expiry_doc']
                    : null
            ))) {
            throw new DomainException('Valid, unexpired insurance and inspection documents are required for approval.');
        }
        if (!$this->repository->applyDecision($vehicleId, $currentStatus, $decision)) {
            throw new RuntimeException('The vehicle application changed before the decision could be saved.');
        }

        if ($decision !== 'pending') {
            $this->repository->addAudit($vehicleId, $staffId, $decision, $comment);
        }
        return ['vehicle_id' => $vehicleId, 'approval_status' => $decision];
    }

    // Return the requested stored insurance or inspection reference for an existing vehicle.
    public function getDocumentReference(int $vehicleId, string $documentType): string
    {
        if ($vehicleId < 1 || !in_array($documentType, ['insurance', 'inspection'], true)) {
            throw new InvalidArgumentException('A valid vehicle and document type are required.');
        }
        $reference = $this->repository->getDocumentReference($vehicleId, $documentType);
        if ($reference === false || $reference === null || $reference === '') {
            throw new \OutOfBoundsException('Vehicle document was not found.');
        }
        return $reference;
    }
}
