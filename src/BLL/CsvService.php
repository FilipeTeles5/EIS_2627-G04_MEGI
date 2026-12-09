<?php
declare(strict_types=1);

namespace Movio\BLL;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use Movio\DAL\CsvRepository;
use Movio\Services\CsvFormat;
use Movio\Services\ProductCategory;

require_once dirname(__DIR__) . '/Services/ProductCategory.php';
require_once dirname(__DIR__) . '/BLL/VehicleDocumentPolicy.php';

// Business rules for CSV import/export (spec section 6): which columns each file has,
// how every row is validated, and the rule "all rows are valid or nothing is imported".
final class CsvService
{
    public const TYPES = ['users', 'staff', 'vehicles', 'orders'];

    // Columns of the files accepted for import (the template the Admin downloads).
    private const IMPORT_COLUMNS = [
        'users' => ['username', 'email', 'name', 'phone', 'role', 'approved_status', 'password'],
        'staff' => ['username', 'email', 'name', 'phone', 'approved_status', 'password'],
        'vehicles' => ['courier_email', 'type_name', 'license_plate', 'model', 'insurance_expiry_date', 'inspection_expiry_date'],
        'orders' => ['client_email', 'origin_lat', 'origin_long', 'dest_lat', 'dest_long', 'description', 'category', 'weight_kg', 'volume_m3', 'total_price'],
    ];

    // One example row per template, so the Admin sees the expected format.
    private const TEMPLATE_EXAMPLES = [
        'users' => ['username' => 'joana.reis', 'email' => 'joana.reis@example.test', 'name' => 'Joana Reis', 'phone' => '912345678', 'role' => 'client', 'approved_status' => 'approved', 'password' => 'ChangeMe2026'],
        'staff' => ['username' => 'nuno.alves', 'email' => 'nuno.alves@example.test', 'name' => 'Nuno Alves', 'phone' => '913456789', 'approved_status' => 'approved', 'password' => 'ChangeMe2026'],
        'vehicles' => ['courier_email' => 'tiago.costa@example.test', 'type_name' => 'Van', 'license_plate' => 'AA-00-ZZ', 'model' => 'Renault Kangoo', 'insurance_expiry_date' => '2027-06-30', 'inspection_expiry_date' => '2027-03-31'],
        'orders' => ['client_email' => 'mariana.silva@example.test', 'origin_lat' => '41.177900', 'origin_long' => '-8.598000', 'dest_lat' => '41.149600', 'dest_long' => '-8.610900', 'description' => 'Books', 'category' => 'Documents', 'weight_kg' => '2.5', 'volume_m3' => '0.010', 'total_price' => '6.20'],
    ];

    private const EXPORT_COLUMNS = [
        'users' => ['user_id', 'username', 'email', 'name', 'phone', 'role', 'approved_status', 'created_at'],
        'staff' => ['user_id', 'username', 'email', 'name', 'phone', 'role', 'approved_status', 'created_at'],
        'vehicles' => ['vehicle_id', 'courier_email', 'type_name', 'license_plate', 'model', 'max_weight_kg', 'max_vol_m3', 'insurance_expiry_date', 'inspection_expiry_date', 'approval_status', 'created_at'],
        'orders' => ['order_id', 'client_email', 'route_id', 'origin_lat', 'origin_long', 'dest_lat', 'dest_long', 'status', 'attempt', 'total_price', 'product_count', 'declared_weight_kg', 'volume_m3', 'actual_weight_kg', 'created_at', 'completed_at'],
    ];

    private CsvRepository $repository;

    public function __construct(CsvRepository $repository)
    {
        $this->repository = $repository;
    }

    public static function assertType(string $type): void
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('type must be users, staff, vehicles or orders.');
        }
    }

    // ---- Export ------------------------------------------------------------

    public function export(string $type): array
    {
        self::assertType($type);
        $rows = match ($type) {
            // "users" = Clients, Couriers and Admins; Staff has its own file as the spec lists them apart.
            'users' => $this->repository->exportUsers(['client', 'courier', 'admin']),
            'staff' => $this->repository->exportUsers(['staff']),
            'vehicles' => $this->repository->exportVehicles(),
            'orders' => $this->repository->exportOrders(),
        };
        return ['header' => self::EXPORT_COLUMNS[$type], 'rows' => $rows];
    }

    public function template(string $type): array
    {
        self::assertType($type);
        return ['header' => self::IMPORT_COLUMNS[$type], 'rows' => [self::TEMPLATE_EXAMPLES[$type]]];
    }

    // ---- Import ------------------------------------------------------------

    // Must run inside a transaction started by the caller. Validates every row first;
    // if any row is invalid nothing is inserted and all errors are reported together.
    public function import(string $type, string $filePath): int
    {
        self::assertType($type);
        $csv = CsvFormat::read($filePath);
        $expected = self::IMPORT_COLUMNS[$type];

        $missing = array_diff($expected, $csv['header']);
        $unknown = array_diff($csv['header'], $expected);
        if ($missing !== [] || $unknown !== [] || count($csv['header']) !== count($expected)) {
            throw new CsvValidationException([
                'Line 1: the header must contain exactly these columns: ' . implode(', ', $expected) . '.'
                . ($missing !== [] ? ' Missing: ' . implode(', ', $missing) . '.' : '')
                . ($unknown !== [] ? ' Not expected: ' . implode(', ', $unknown) . '.' : ''),
            ]);
        }
        if ($csv['rows'] === []) {
            throw new CsvValidationException(['The file has no data rows.']);
        }

        $errors = [];
        $records = [];
        $seen = [];
        foreach ($csv['rows'] as $row) {
            if (count($row['values']) !== count($expected)) {
                $errors[] = 'Line ' . $row['line'] . ': expected ' . count($expected) . ' values, found ' . count($row['values']) . '.';
                continue;
            }
            $values = array_combine($csv['header'], $row['values']);
            $rowErrors = [];
            $record = match ($type) {
                'users' => $this->validateAccount($values, null, $rowErrors, $seen),
                'staff' => $this->validateAccount($values, 'staff', $rowErrors, $seen),
                'vehicles' => $this->validateVehicle($values, $rowErrors, $seen),
                'orders' => $this->validateOrder($values, $rowErrors),
            };
            foreach ($rowErrors as $message) {
                $errors[] = 'Line ' . $row['line'] . ': ' . $message;
            }
            if ($rowErrors === []) {
                $records[] = $record;
            }
        }
        if ($errors !== []) {
            throw new CsvValidationException($errors);
        }

        foreach ($records as $record) {
            match ($type) {
                'users', 'staff' => $this->repository->insertUser($record),
                'vehicles' => $this->repository->insertVehicle($record),
                'orders' => $this->repository->insertOrderWithProduct($record),
            };
        }
        return count($records);
    }

    // Same rules as the registration form, plus uniqueness in the database and inside the file.
    private function validateAccount(array $values, ?string $fixedRole, array &$errors, array &$seen): array
    {
        $username = strtolower($values['username']);
        $email = strtolower($values['email']);
        $role = $fixedRole ?? strtolower($values['role']);
        $status = strtolower($values['approved_status']);

        if (!preg_match('/^[a-z0-9._-]{3,80}$/D', $username)) {
            $errors[] = 'username must have 3 to 80 characters (letters, numbers, dot, dash or underscore).';
        } elseif (isset($seen['username'][$username]) || $this->repository->usernameExists($username)) {
            $errors[] = 'username "' . $username . '" is already used.';
        }
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'email is not valid.';
        } elseif (isset($seen['email'][$email]) || $this->repository->emailExists($email)) {
            $errors[] = 'email "' . $email . '" is already used.';
        }
        if ($values['name'] === '' || mb_strlen($values['name']) > 120) {
            $errors[] = 'name is required (up to 120 characters).';
        }
        if ($values['phone'] !== '' && !preg_match('/^[0-9]{9,15}$/D', $values['phone'])) {
            $errors[] = 'phone must have 9 to 15 digits, or be empty.';
        }
        if ($fixedRole === null && !in_array($role, ['client', 'courier'], true)) {
            $errors[] = 'role must be client or courier (Staff has its own file; Admins are not imported).';
        }
        if ($status === '') {
            // Default follows the registration rules: Clients are approved, the others wait for review.
            $status = $role === 'client' ? 'approved' : 'pending';
        } elseif (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $errors[] = 'approved_status must be pending, approved, rejected or empty.';
        }
        $password = $values['password'];
        if (strlen($password) < 6 || strlen($password) > 72) {
            $errors[] = 'password must have 6 to 72 characters.';
        }

        $seen['username'][$username] = true;
        $seen['email'][$email] = true;

        return [
            'username' => $username,
            'email' => $email,
            'name' => $values['name'],
            'phone' => $values['phone'] === '' ? null : $values['phone'],
            'role' => $role,
            'approved_status' => $status,
            // Only the hash is stored, never the password from the file.
            'password_hash' => $errors === [] ? password_hash($password, PASSWORD_DEFAULT) : '',
        ];
    }

    private function validateVehicle(array $values, array &$errors, array &$seen): array
    {
        $courierId = $this->repository->findUserIdByEmailAndRole(strtolower($values['courier_email']), 'courier');
        if ($courierId === false) {
            $errors[] = 'courier_email does not belong to a Courier account.';
        }
        $type = $this->repository->findVehicleType($values['type_name']);
        if ($type === false) {
            $errors[] = 'type_name must be an existing vehicle type (Bike, Moto, Van or Truck).';
        }
        $plate = strtoupper($values['license_plate']);
        if ($type !== false && !VehicleDocumentPolicy::requiresLicensePlate($type['type_name'])) {
            $plate = null;
        } else {
            if (!preg_match('/^[A-Z0-9-]{2,20}$/D', $plate)) {
                $errors[] = 'license_plate must have 2 to 20 letters, numbers or dashes.';
            } elseif (isset($seen['plate'][$plate]) || $this->repository->licensePlateExists($plate)) {
                $errors[] = 'license_plate "' . $plate . '" is already registered.';
            }
            $seen['plate'][$plate] = true;
        }
        if ($values['model'] === '' || mb_strlen($values['model']) > 100) {
            $errors[] = 'model is required (up to 100 characters).';
        }
        $insurance = $this->optionalDate($values['insurance_expiry_date'], 'insurance_expiry_date', $errors);
        $inspection = $this->optionalDate($values['inspection_expiry_date'], 'inspection_expiry_date', $errors);

        return [
            'courier_id' => $courierId,
            'type_id' => $type === false ? null : (int) $type['type_id'],
            // Capacity comes from the vehicle type, as in the rest of the system.
            'max_weight_kg' => $type === false ? null : $type['max_weight_kg'],
            'max_vol_m3' => $type === false ? null : $type['max_vol_m3'],
            'license_plate' => $plate,
            'model' => $values['model'],
            'insurance_expiry_date' => $insurance,
            'inspection_expiry_date' => $inspection,
        ];
    }

    private function validateOrder(array $values, array &$errors): array
    {
        $clientId = $this->repository->findUserIdByEmailAndRole(strtolower($values['client_email']), 'client');
        if ($clientId === false) {
            $errors[] = 'client_email does not belong to a Client account.';
        }
        $originLat = $this->number($values['origin_lat'], 'origin_lat', -90, 90, $errors);
        $originLong = $this->number($values['origin_long'], 'origin_long', -180, 180, $errors);
        $destLat = $this->number($values['dest_lat'], 'dest_lat', -90, 90, $errors);
        $destLong = $this->number($values['dest_long'], 'dest_long', -180, 180, $errors);
        if ($values['description'] === '' || mb_strlen($values['description']) > 255) {
            $errors[] = 'description is required (up to 255 characters).';
        }
        if (!ProductCategory::isValid($values['category'])) {
            $errors[] = 'category must be one of: ' . implode(', ', ProductCategory::VALUES) . '.';
        }
        $weight = $this->number($values['weight_kg'], 'weight_kg', 0.001, 5000, $errors);
        $volume = $this->number($values['volume_m3'], 'volume_m3', 0.001, 100, $errors);
        $price = $this->number($values['total_price'], 'total_price', 0.01, 100000, $errors);

        return [
            'client_id' => $clientId,
            'origin_lat' => $originLat,
            'origin_long' => $originLong,
            'dest_lat' => $destLat,
            'dest_long' => $destLong,
            'description' => $values['description'],
            'category' => $values['category'],
            'weight_kg' => $weight,
            'volume_m3' => $volume,
            'total_price' => $price === null ? null : round($price, 2),
        ];
    }

    // Accepts "8.5" and the Portuguese "8,5".
    private function number(string $value, string $field, float $min, float $max, array &$errors): ?float
    {
        $normalized = str_replace(',', '.', $value);
        if ($normalized === '' || !is_numeric($normalized)) {
            $errors[] = $field . ' must be a number.';
            return null;
        }
        $number = (float) $normalized;
        if (!is_finite($number) || $number < $min || $number > $max) {
            $errors[] = $field . ' must be between ' . $min . ' and ' . $max . '.';
            return null;
        }
        return $number;
    }

    private function optionalDate(string $value, string $field, array &$errors): ?string
    {
        if ($value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            $errors[] = $field . ' must be a date in the format YYYY-MM-DD, or be empty.';
            return null;
        }
        return $value;
    }
}

// Carries every validation error of an import so the Admin can fix the whole file at once.
final class CsvValidationException extends DomainException
{
    private array $errors;

    public function __construct(array $errors)
    {
        parent::__construct('The file has ' . count($errors) . ' error(s). Nothing was imported.');
        $this->errors = $errors;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}
