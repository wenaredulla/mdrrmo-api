
<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * Endpoint: POST /api/incidents/create.php
 */

header('Content-Type: application/json; charset=utf-8');

// ==========================================
// 1. CORS CONFIGURATION
// ==========================================

$allowedOrigins = [
    'https://mdrrmo-community.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
}

header('Vary: Origin');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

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
// 3. HANDLE REQUEST METHODS
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'Method not allowed. Use POST.'
    ]);
}

// ==========================================
// 4. DATABASE CONNECTION
// ==========================================

try {
    // Expected structure:
    // project/
    // ├── api/
    // │   └── incidents/
    // │       └── create.php
    // └── src/
    //     └── db_connection.php

    require_once __DIR__ . '/../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() was not found.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database connection did not return a PDO instance.'
        );
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // ==========================================
    // 5. GET AND VALIDATE FORM DATA
    // ==========================================

    $emergencyType = trim($_POST['emergency_type'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $personsAffected = $_POST['persons_affected'] ?? null;

    $latitude = $_POST['latitude'] ?? null;
    $longitude = $_POST['longitude'] ?? null;
    $gpsAccuracy = $_POST['gps_accuracy'] ?? null;

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, [
            'success' => false,
            'message' => 'Invalid emergency type.'
        ]);
    }

    if ($description === '' || strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'Description is required and must not exceed 5000 characters.'
        ]);
    }

    if (
        filter_var(
            $personsAffected,
            FILTER_VALIDATE_INT
        ) === false ||
        (int)$personsAffected < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Persons affected must be a valid non-negative number.'
        ]);
    }

    if (
        !is_numeric($latitude) ||
        !is_numeric($longitude)
    ) {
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
            'message' => 'Invalid latitude.'
        ]);
    }

    if ($longitude < -180 || $longitude > 180) {
        respond(422, [
            'success' => false,
            'message' => 'Invalid longitude.'
        ]);
    }

    $gpsAccuracy = null;

    if ($gpsAccuracy !== '' && isset($_POST['gps_accuracy'])) {
        if (!is_numeric($_POST['gps_accuracy']) ||
            (float)$_POST['gps_accuracy'] < 0) {
            respond(422, [
                'success' => false,
                'message' => 'Invalid GPS accuracy.'
            ]);
        }

        $gpsAccuracy = (float)$_POST['gps_accuracy'];
    }

    // ==========================================
    // 6. VALIDATE OPTIONAL PHOTO
    // ==========================================

    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {
        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'Photo upload failed.'
            ]);
        }

        if ($_FILES['photo']['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'Photo must not exceed 5 MB.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($_FILES['photo']['tmp_name']);

        $allowedMimeTypes = [
            'image/jpeg',
            'image/png',
            'image/webp'
        ];

        if (!in_array($mimeType, $allowedMimeTypes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Only JPG, PNG, and WEBP photos are allowed.'
            ]);
        }
    }

    // ==========================================
    // 7. INSERT REPORT INTO POSTGRESQL
    // ==========================================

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
                ST_MakePoint(:geom_longitude, :geom_latitude),
                4326
            ),
            :description,
            :persons_affected,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $gpsAccuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude,
        ':description' => $description,
        ':persons_affected' => (int)$personsAffected
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'The emergency report was not returned after insertion.'
        );
    }

    // ==========================================
    // 8. SUCCESS RESPONSE
    // ==========================================

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'data' => [
            'incident_id' => (int)$incident['incident_id'],
            'emergency_type' => $emergencyType,
            'reported_at' => $incident['reported_at']
        ],
        'photo_stored' => false
    ]);

} catch (Throwable $e) {

    // Save detailed error in Render logs.
    error_log(
        'MDRRMO API ERROR: ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Server error while saving the emergency report.'
    ]);
}
