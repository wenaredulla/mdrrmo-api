<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * Endpoint: POST /api/incidents/create.php
 *
 * Saves emergency reports to:
 * public.emergency_incidents
 */

// ==========================================
// 1. CORS CONFIGURATION
// ==========================================

header('Content-Type: application/json; charset=utf-8');

$allowedOrigins = [
    'https://mdrrmo-community.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
}

header('Vary: Origin');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Access-Control-Max-Age: 86400');

// Handle browser preflight request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ==========================================
// 2. JSON RESPONSE FUNCTION
// ==========================================

function respond(int $status, array $data): void
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// ==========================================
// 3. CHECK REQUEST METHOD
// ==========================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'Method not allowed. Use POST.'
    ]);
}

// ==========================================
// 4. LOAD DATABASE CONNECTION
// ==========================================

try {
    require_once dirname(__DIR__, 3) . '/src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        respond(500, [
            'success' => false,
            'message' => 'Database connection function is not available.'
        ]);
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        respond(500, [
            'success' => false,
            'message' => 'Database connection failed.'
        ]);
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

} catch (Throwable $e) {
    error_log('MDRRMO database connection error: ' . $e->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'Unable to connect to the database.'
    ]);
}

// ==========================================
// 5. GET AND VALIDATE FORM DATA
// ==========================================

$emergencyType = trim($_POST['emergency_type'] ?? '');
$description = trim($_POST['description'] ?? '');
$personsAffected = $_POST['persons_affected'] ?? null;

$latitude = $_POST['latitude'] ?? null;
$longitude = $_POST['longitude'] ?? null;
$gpsAccuracy = $_POST['gps_accuracy'] ?? null;

// Required fields
if ($emergencyType === '') {
    respond(422, [
        'success' => false,
        'message' => 'Emergency type is required.'
    ]);
}

if ($description === '') {
    respond(422, [
        'success' => false,
        'message' => 'Description is required.'
    ]);
}

if (
    $personsAffected === null ||
    $personsAffected === '' ||
    !is_numeric($personsAffected) ||
    (int)$personsAffected < 0
) {
    respond(422, [
        'success' => false,
        'message' => 'Please enter a valid number of persons affected.'
    ]);
}

if (!is_numeric($latitude) || !is_numeric($longitude)) {
    respond(422, [
        'success' => false,
        'message' => 'Valid GPS latitude and longitude are required.'
    ]);
}

$latitude = (float)$latitude;
$longitude = (float)$longitude;

if ($latitude < -90 || $latitude > 90) {
    respond(422, [
        'success' => false,
        'message' => 'Latitude must be between -90 and 90.'
    ]);
}

if ($longitude < -180 || $longitude > 180) {
    respond(422, [
        'success' => false,
        'message' => 'Longitude must be between -180 and 180.'
    ]);
}

$personsAffected = (int)$personsAffected;

if ($gpsAccuracy !== null && $gpsAccuracy !== '') {
    if (!is_numeric($gpsAccuracy) || (float)$gpsAccuracy < 0) {
        respond(422, [
            'success' => false,
            'message' => 'GPS accuracy must be a valid non-negative number.'
        ]);
    }

    $gpsAccuracy = (float)$gpsAccuracy;
} else {
    $gpsAccuracy = null;
}

// ==========================================
// 6. VALIDATE OPTIONAL PHOTO
// ==========================================

$photoReceived = false;

if (isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {

    if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
        respond(400, [
            'success' => false,
            'message' => 'Photo upload failed.'
        ]);
    }

    $allowedMimeTypes = [
        'image/jpeg',
        'image/png',
        'image/webp'
    ];

    $maxFileSize = 5 * 1024 * 1024; // 5 MB

    if ($_FILES['photo']['size'] > $maxFileSize) {
        respond(422, [
            'success' => false,
            'message' => 'Photo must not exceed 5 MB.'
        ]);
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($_FILES['photo']['tmp_name']);

    if (!in_array($mimeType, $allowedMimeTypes, true)) {
        respond(422, [
            'success' => false,
            'message' => 'Only JPG, PNG, and WEBP photos are allowed.'
        ]);
    }

    $photoReceived = true;
}

// ==========================================
// 7. INSERT INCIDENT INTO DATABASE
// ==========================================

try {
    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(:longitude_geom, :latitude_geom),
                4326
            ),
            :description,
            :persons_affected,
            :status,
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING *
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $gpsAccuracy,
        ':longitude_geom' => $longitude,
        ':latitude_geom' => $latitude,
        ':description' => $description,
        ':persons_affected' => $personsAffected,
        ':status' => 'Pending'
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        respond(500, [
            'success' => false,
            'message' => 'The incident report could not be saved.'
        ]);
    }

    // ==========================================
    // 8. SUCCESS RESPONSE
    // ==========================================

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => $incident['incident_id'] ?? null,
        'reference_number' => $incident['reference_number'] ?? null,
        'photo_received' => $photoReceived,
        'photo_stored' => false,
        'data' => $incident
    ]);

} catch (Throwable $e) {

    error_log('MDRRMO incident submission error: ' . $e->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'An error occurred while saving the emergency report.'
    ]);
}
