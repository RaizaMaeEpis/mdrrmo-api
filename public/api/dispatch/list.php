
<?php
declare(strict_types=1);

/**
 * MDRRMO Dispatch History API
 * GET /api/dispatch/list.php
 */

header('Content-Type: application/json; charset=utf-8');

$allowedOrigins = [
    'https://mdrrmo-constituents-q8h5.hatchable.site',
    'https://mdrrmo-command-magi.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate');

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

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    respond(405, [
        'success' => false,
        'message' => 'Use GET to retrieve dispatch history.'
    ]);
}

try {
    require_once dirname(__DIR__, 3) . '/src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    $pdo = getDatabaseConnection();

    $sql = "
        SELECT
            d.dispatch_id,
            d.incident_id,
            i.emergency_type,
            d.responder_name,
            d.dispatched_at
        FROM public.incident_dispatches d
        INNER JOIN public.emergency_incidents i
            ON i.incident_id = d.incident_id
        ORDER BY d.dispatched_at DESC
        LIMIT 100
    ";

    $stmt = $pdo->query($sql);
    $dispatches = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($dispatches as &$dispatch) {
        $dispatch['dispatch_id'] = (int)$dispatch['dispatch_id'];
        $dispatch['incident_id'] = (int)$dispatch['incident_id'];
    }
    unset($dispatch);

    respond(200, [
        'success' => true,
        'message' => 'Dispatch history retrieved successfully.',
        'count' => count($dispatches),
        'data' => $dispatches
    ]);

} catch (Throwable $e) {
    error_log(
        'MDRRMO dispatch history API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to retrieve dispatch history. Check Render logs.'
    ]);
}
