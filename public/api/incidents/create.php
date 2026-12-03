
<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-q8h5.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, [
        'ok' => false,
        'error' => 'Use POST to submit an emergency report.'
    ]);
}

try {
    require_once dirname(__DIR__, 3) . '/src/db_connection.php';

    $body = json_decode(
        file_get_contents('php://input'),
        true
    );

    if (!is_array($body)) {
        respond(400, [
            'ok' => false,
            'error' => 'Invalid JSON request.'
        ]);
    }

    // Honeypot field for spam prevention.
    if (!empty($body['website'])) {
        respond(201, [
            'ok' => true,
            'message' => 'Report received.'
        ]);
    }

    $emergencyType = trim((string)($body['emergency_type'] ?? ''));
    $description = trim((string)($body['description'] ?? ''));
    $personsRaw = $body['persons_affected'] ?? null;
    $latitudeRaw = $body['latitude'] ?? null;
    $longitudeRaw = $body['longitude'] ?? null;
    $accuracyRaw = $body['gps_accuracy_m'] ?? null;

    $allowedTypes = [
        'Medical emergency',
        'Fire',
        'Flood',
        'Road accident',
        'Landslide',
        'Typhoon / severe weather',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, [
            'ok' => false,
            'error' => 'Please select a valid emergency type.'
        ]);
    }

    if (strlen($description) < 10 || strlen($description) > 3000) {
        respond(422, [
            'ok' => false,
            'error' => 'Description must be between 10 and 3,000 characters.'
        ]);
    }

    if (
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0 ||
        (int)$personsRaw > 100000
    ) {
        respond(422, [
            'ok' => false,
            'error' => 'Enter a valid number of persons affected.'
        ]);
    }

    if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw)) {
        respond(422, [
            'ok' => false,
            'error' => 'Please capture your GPS location before submitting.'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;
    $personsAffected = (int)$personsRaw;

    if (
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, [
            'ok' => false,
            'error' => 'GPS coordinates are invalid.'
        ]);
    }

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, [
                'ok' => false,
                'error' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    $pdo = getDatabaseConnection();

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :description,
            :persons_affected,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(:geom_longitude, :geom_latitude),
                4326
            ),
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':description' => $description,
        ':persons_affected' => $personsAffected,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException('Incident was not returned.');
    }

    respond(201, [
        'ok' => true,
        'message' => 'Your emergency report was successfully submitted.',
        'report' => [
            'id' => (int)$incident['incident_id'],
            'created_at' => $incident['reported_at']
        ]
    ]);

} catch (Throwable $e) {
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'ok' => false,
        'error' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
