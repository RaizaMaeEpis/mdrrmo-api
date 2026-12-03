
<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Accepts JSON requests from the Hatchable Constituents Website.
 * Saves emergency reports, GPS coordinates, PostGIS geometry,
 * and optional compressed photos in PostgreSQL.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-q8h5.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

const MAX_PHOTO_BYTES = 1500000;

function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// Handle browser CORS preflight.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Allow POST requests only.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'ok' => false,
        'error' => 'Use POST to submit an emergency report.'
    ]);
}

try {
    // Load the PostgreSQL connection helper.
    require_once dirname(__DIR__, 3) . '/src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    // Read the JSON request.
    $rawBody = file_get_contents('php://input');

    $body = json_decode($rawBody, true);

    if (!is_array($body) || json_last_error() !== JSON_ERROR_NONE) {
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

    // Read emergency report fields.
    $emergencyType = trim(
        (string)($body['emergency_type'] ?? '')
    );

    $description = trim(
        (string)($body['description'] ?? '')
    );

    $personsRaw = $body['persons_affected'] ?? null;
    $latitudeRaw = $body['latitude'] ?? null;
    $longitudeRaw = $body['longitude'] ?? null;
    $accuracyRaw = $body['gps_accuracy_m'] ?? null;

    // Validate emergency type.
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

    // Validate description.
    if (
        strlen($description) < 10 ||
        strlen($description) > 3000
    ) {
        respond(422, [
            'ok' => false,
            'error' => 'Description must be between 10 and 3,000 characters.'
        ]);
    }

    // Validate persons affected.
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

    // Validate GPS coordinates.
    if (
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'ok' => false,
            'error' => 'Please capture your GPS location before submitting.'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;
    $personsAffected = (int)$personsRaw;

    if (
        !is_finite($latitude) ||
        !is_finite($longitude) ||
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {
        respond(422, [
            'ok' => false,
            'error' => 'GPS coordinates are invalid.'
        ]);
    }

    // Validate GPS accuracy.
    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (
            !is_numeric($accuracyRaw) ||
            !is_finite((float)$accuracyRaw) ||
            (float)$accuracyRaw < 0 ||
            (float)$accuracyRaw > 100000
        ) {
            respond(422, [
                'ok' => false,
                'error' => 'GPS accuracy must be a valid non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    // Prepare optional photo data.
    $photoData = null;
    $photoContentType = null;
    $photoBytes = null;

    if (
        isset($body['photo_data_url']) &&
        $body['photo_data_url'] !== ''
    ) {
        $photoDataUrl = $body['photo_data_url'];

        if (
            !is_string($photoDataUrl) ||
            strlen($photoDataUrl) > 2100000
        ) {
            respond(413, [
                'ok' => false,
                'error' => 'Photo is too large. Please choose a smaller image.'
            ]);
        }

        // Accept JPEG, PNG, and WEBP data URLs only.
        if (!preg_match(
            '/^data:(image\/(?:jpeg|png|webp));base64,([A-Za-z0-9+\/=]+)$/',
            $photoDataUrl,
            $matches
        )) {
            respond(415, [
                'ok' => false,
                'error' => 'Photo must be a JPG, PNG, or WEBP image.'
            ]);
        }

        $declaredType = $matches[1];
        $encodedImage = $matches[2];

        $decodedImage = base64_decode($encodedImage, true);

        if ($decodedImage === false || strlen($decodedImage) === 0) {
            respond(415, [
                'ok' => false,
                'error' => 'The uploaded photo is invalid.'
            ]);
        }

        if (strlen($decodedImage) > MAX_PHOTO_BYTES) {
            respond(413, [
                'ok' => false,
                'error' => 'Photo must be 1.5 MB or smaller after compression.'
            ]);
        }

        // Check the actual image signature.
        $isJpeg =
            strlen($decodedImage) >= 3 &&
            substr($decodedImage, 0, 3) === "\xFF\xD8\xFF";

        $isPng =
            strlen($decodedImage) >= 8 &&
            substr($decodedImage, 0, 8) === "\x89PNG\r\n\x1a\n";

        $isWebp =
            strlen($decodedImage) >= 12 &&
            substr($decodedImage, 0, 4) === 'RIFF' &&
            substr($decodedImage, 8, 4) === 'WEBP';

        $validImage =
            ($declaredType === 'image/jpeg' && $isJpeg) ||
            ($declaredType === 'image/png' && $isPng) ||
            ($declaredType === 'image/webp' && $isWebp);

        if (!$validImage) {
            respond(415, [
                'ok' => false,
                'error' => 'The uploaded file does not match its declared image type.'
            ]);
        }

        $photoData = $decodedImage;
        $photoContentType = $declaredType;
        $photoBytes = strlen($decodedImage);
    }

    // Connect to PostgreSQL.
    $pdo = getDatabaseConnection();

    // Insert report and optional photo.
    // Longitude must come before latitude in ST_MakePoint.
    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            photo_data,
            photo_content_type,
            photo_bytes,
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
            :photo_data,
            :photo_content_type,
            :photo_bytes,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->bindValue(
        ':emergency_type',
        $emergencyType,
        PDO::PARAM_STR
    );

    $stmt->bindValue(
        ':description',
        $description,
        PDO::PARAM_STR
    );

    $stmt->bindValue(
        ':persons_affected',
        $personsAffected,
        PDO::PARAM_INT
    );

    $stmt->bindValue(
        ':latitude',
        $latitude
    );

    $stmt->bindValue(
        ':longitude',
        $longitude
    );

    $stmt->bindValue(
        ':gps_accuracy',
        $accuracy
    );

    $stmt->bindValue(
        ':geom_longitude',
        $longitude
    );

    $stmt->bindValue(
        ':geom_latitude',
        $latitude
    );

    if ($photoData !== null) {
        $stmt->bindValue(
            ':photo_data',
            $photoData,
            PDO::PARAM_LOB
        );

        $stmt->bindValue(
            ':photo_content_type',
            $photoContentType,
            PDO::PARAM_STR
        );

        $stmt->bindValue(
            ':photo_bytes',
            $photoBytes,
            PDO::PARAM_INT
        );
    } else {
        $stmt->bindValue(':photo_data', null, PDO::PARAM_NULL);
        $stmt->bindValue(':photo_content_type', null, PDO::PARAM_NULL);
        $stmt->bindValue(':photo_bytes', null, PDO::PARAM_NULL);
    }

    $stmt->execute();

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Incident was not returned.'
        );
    }

    // Return the format expected by Hatchable app.js.
    respond(201, [
        'ok' => true,
        'message' => 'Your emergency report was successfully submitted.',
        'report' => [
            'id' => (int)$incident['incident_id'],
            'created_at' => $incident['reported_at']
        ]
    ]);

} catch (Throwable $e) {
    // Keep technical details in Render logs.
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'ok' => false,
        'error' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
