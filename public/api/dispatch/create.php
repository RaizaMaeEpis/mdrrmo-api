
<?php
declare(strict_types=1);

/**
 * MDRRMO Dispatch API
 * POST /api/dispatch/create.php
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

header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit a dispatch.'
    ]);
}

try {
    require_once dirname(__DIR__, 3) . '/src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException('Database connection helper was not loaded.');
    }

    $body = json_decode(file_get_contents('php://input'), true);

    if (!is_array($body)) {
        respond(400, [
            'success' => false,
            'message' => 'Invalid JSON request.'
        ]);
    }

    $incidentId = filter_var(
        $body['incident_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $responderName = trim((string)($body['responder_name'] ?? ''));
    $responderContact = trim((string)($body['responder_contact'] ?? ''));
    $instructions = trim((string)($body['instructions'] ?? ''));

    if ($incidentId === false || $incidentId === null || $incidentId < 1) {
        respond(422, [
            'success' => false,
            'message' => 'A valid incident ID is required.'
        ]);
    }

    if ($responderName === '' || strlen($responderName) > 150) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a responder name (maximum 150 characters).'
        ]);
    }

    if (strlen($responderContact) > 50 || strlen($instructions) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'Contact or instructions exceed the allowed length.'
        ]);
    }

    $pdo = getDatabaseConnection();

    $pdo->beginTransaction();

    $check = $pdo->prepare(
        "SELECT incident_id, status
         FROM public.emergency_incidents
         WHERE incident_id = :id
         FOR UPDATE"
    );

    $check->execute([':id' => $incidentId]);
    $incident = $check->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        $pdo->rollBack();
        respond(404, [
            'success' => false,
            'message' => 'Incident not found.'
        ]);
    }

    if (strtolower((string)$incident['status']) === 'resolved') {
        $pdo->rollBack();
        respond(409, [
            'success' => false,
            'message' => 'A resolved incident cannot be dispatched.'
        ]);
    }

    $insert = $pdo->prepare(
        "INSERT INTO public.incident_dispatches
            (incident_id, responder_name, responder_contact, instructions)
         VALUES
            (:incident_id, :responder_name, :responder_contact, :instructions)
         RETURNING dispatch_id, dispatched_at"
    );

    $insert->execute([
        ':incident_id' => $incidentId,
        ':responder_name' => $responderName,
        ':responder_contact' => $responderContact !== '' ? $responderContact : null,
        ':instructions' => $instructions !== '' ? $instructions : null
    ]);

    $dispatch = $insert->fetch(PDO::FETCH_ASSOC);

    $update = $pdo->prepare(
        "UPDATE public.emergency_incidents
         SET status = 'dispatched',
             updated_at = CURRENT_TIMESTAMP
         WHERE incident_id = :id"
    );

    $update->execute([':id' => $incidentId]);

    $pdo->commit();

    respond(201, [
        'success' => true,
        'message' => 'Responder dispatch saved successfully.',
        'dispatch_id' => (int)$dispatch['dispatch_id'],
        'incident_id' => (int)$incidentId,
        'dispatched_at' => $dispatch['dispatched_at']
    ]);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'MDRRMO dispatch API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save dispatch. Check Render server logs.'
    ]);
}
