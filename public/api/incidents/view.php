<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$allowedOrigins = [
    'https://mdrrmo-constituents-q8h5.hatchable.site',
    'https://mdrrmo-command-magi.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: {$origin}");
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    http_response_code(405);

    echo json_encode([
        'success' => false,
        'message' => 'Only GET requests are allowed.'
    ]);
    exit;
}

require_once __DIR__ . '/../../../src/db_connection.php';

try {
    if (!isset($_GET['id']) || !ctype_digit((string) $_GET['id'])) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'message' => 'A valid incident ID is required.'
        ]);
        exit;
    }

    $id = (int) $_GET['id'];

    $pdo = getDatabaseConnection();

    $sql = "
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            reported_at
        FROM public.emergency_incidents
        WHERE incident_id = :id
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $id]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        http_response_code(404);

        echo json_encode([
            'success' => false,
            'message' => 'Incident not found.'
        ]);
        exit;
    }

    $incident['incident_id'] = (int) $incident['incident_id'];
    $incident['persons_affected'] = (int) $incident['persons_affected'];

    foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
        if ($incident[$field] !== null && is_numeric($incident[$field])) {
            $incident[$field] = (float) $incident[$field];
        }
    }

    echo json_encode([
        'success' => true,
        'message' => 'Incident details retrieved successfully.',
        'data' => $incident
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

} catch (Throwable $e) {
    error_log('MDRRMO: Incident details error: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Unable to retrieve incident details.'
    ]);
}
