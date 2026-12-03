
<?php
declare(strict_types=1);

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
// 3. HANDLE OPTIONS REQUEST
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ==========================================
// 4. ALLOW POST REQUEST ONLY
// ==========================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'Method not allowed. Use POST.'
    ]);
}

// ==========================================
// 5. DATABASE CONNECTION AND SUBMISSION
// ==========================================

try {

    // Load database connection
    require_once __DIR__ . '/../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection function not found.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid database connection.'
        );
    }

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    // ==========================================
    // 6. GET FORM DATA
    // ==========================================

    $emergencyType = trim($_POST['emergency_type'] ?? '');
    $description = trim($_POST['description'] ?? '');

    $personsAffected = $_POST['persons_affected'] ?? null;
    $latitude = $_POST['latitude'] ?? null;
    $longitude = $_POST['longitude'] ?? null;
    $accuracyInput = $_POST['gps_accuracy'] ?? null;

    // ==========================================
    // 7. VALIDATE EMERGENCY TYPE
    // ==========================================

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

    // ==========================================
    // 8. VALIDATE DESCRIPTION
    // ==========================================

    if (
        $description === '' ||
        strlen($description) > 5000
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Description is required and must not exceed 5000 characters.'
        ]);
    }

    // ==========================================
    // 9. VALIDATE PERSONS AFFECTED
    // ==========================================

    if (
        $personsAffected === null ||
        filter_var(
            $personsAffected,
            FILTER_VALIDATE_INT
        ) === false ||
        (int) $personsAffected < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Invalid number of persons affected.'
        ]);
    }

    // ==========================================
    // 10. VALIDATE GPS COORDINATES
    // ==========================================

    if (
        $latitude === null ||
        $longitude === null ||
        $latitude === '' ||
        $longitude === '' ||
        !is_numeric($latitude) ||
        !is_numeric($longitude)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS coordinates are required.'
        ]);
    }

    $latitude = (float) $latitude;
    $longitude = (float) $longitude;

    if (
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Invalid GPS coordinates.'
        ]);
    }

    // ==========================================
    // 11. VALIDATE GPS ACCURACY
    // ==========================================

    $gpsAccuracy = null;

    if (
        $accuracyInput !== null &&
        $accuracyInput !== ''
    ) {
        if (
            !is_numeric($accuracyInput) ||
            (float) $accuracyInput < 0
        ) {
            respond(422, [
                'success' => false,
                'message' => 'Invalid GPS accuracy.'
            ]);
        }

        $gpsAccuracy = (float) $accuracyInput;
    }

    // ==========================================
    // 12. VALIDATE OPTIONAL PHOTO
    // ==========================================

    $photoReceived = false;

    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {
        $photo = $_FILES['photo'];

        if ($photo['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'Photo upload failed.'
            ]);
        }

        if ($photo['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'Photo must not exceed 5 MB.'
            ]);
        }

        if (!is_uploaded_file($photo['tmp_name'])) {
            respond(422, [
                'success' => false,
                'message' => 'Invalid photo upload.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($photo['tmp_name']);

        $allowedMimeTypes = [
            'image/jpeg',
            'image/png',
            'image/webp'
        ];

        if (!in_array($mime, $allowedMimeTypes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Only JPG, PNG, and WebP photos are allowed.'
            ]);
        }

        $photoReceived = true;
    }

    // ==========================================
    // 13. SAVE INCIDENT TO POSTGRESQL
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
                ST_MakePoint(
                    :longitude_geom,
                    :latitude_geom
                ),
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
        ':longitude_geom' => $longitude,
        ':latitude_geom' => $latitude,
        ':description' => $description,
        ':persons_affected' => (int) $personsAffected
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Incident was not saved.'
        );
    }

    // ==========================================
    // 14. SUCCESS RESPONSE
    // ==========================================

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int) $incident['incident_id'],

        'data' => [
            'incident_id' => (int) $incident['incident_id'],
            'emergency_type' => $emergencyType,
            'reported_at' => $incident['reported_at']
        ],

        'photo_received' => $photoReceived,
        'photo_stored' => false
    ]);

} catch (Throwable $e) {

    // Save detailed error in Render logs
    error_log(
        'MDRRMO API ERROR: ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Server error while saving the emergency report.'
    ]);
}
