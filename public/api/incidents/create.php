<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Website:
 * https://mdrrmo-constituents-nnxw.hatchable.site
 */

// --------------------------------------------------
// 1. BASIC HEADERS
// --------------------------------------------------

header('Content-Type: application/json; charset=utf-8');
header('Vary: Origin');

// --------------------------------------------------
// 2. CORS CONFIGURATION
// --------------------------------------------------

$allowedOrigins = [
    'https://mdrrmo-constituents-nnxw.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
}

header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Access-Control-Max-Age: 86400');

// --------------------------------------------------
// 3. JSON RESPONSE FUNCTION
// --------------------------------------------------

function respond(int $status, array $data): void
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// --------------------------------------------------
// 4. HANDLE OPTIONS PREFLIGHT
// --------------------------------------------------

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// --------------------------------------------------
// 5. ALLOW POST ONLY
// --------------------------------------------------

if ($method !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

// --------------------------------------------------
// 6. PROCESS EMERGENCY REPORT
// --------------------------------------------------

try {

    // Load database connection.
   $databaseFile = dirname(__DIR__, 3) . '/src/db_connection.php';

if (!is_file($databaseFile)) {
    error_log('MDRRMO: Database file not found: ' . $databaseFile);

    throw new RuntimeException(
        'Database connection file is missing.'
    );
}

require_once $databaseFile;

$pdo = getDatabaseConnection();
    // --------------------------------------------------
    // 7. READ FORM DATA
    // --------------------------------------------------

    $emergencyType = trim(
        (string) ($_POST['emergency_type'] ?? '')
    );

    $description = trim(
        (string) ($_POST['description'] ?? '')
    );

    $personsRaw = $_POST['persons_affected'] ?? null;
    $latitudeRaw = $_POST['latitude'] ?? null;
    $longitudeRaw = $_POST['longitude'] ?? null;
    $accuracyRaw = $_POST['gps_accuracy'] ?? null;

    // --------------------------------------------------
    // 8. VALIDATE EMERGENCY TYPE
    // --------------------------------------------------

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
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    // --------------------------------------------------
    // 9. VALIDATE DESCRIPTION
    // --------------------------------------------------

    if (
        $description === '' ||
        strlen($description) > 5000
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Please provide a description up to 5000 characters.'
        ]);
    }

    // --------------------------------------------------
    // 10. VALIDATE PERSONS AFFECTED
    // --------------------------------------------------

    if (
        !is_scalar($personsRaw) ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int) $personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    $personsAffected = (int) $personsRaw;

    // --------------------------------------------------
    // 11. VALIDATE GPS COORDINATES
    // --------------------------------------------------

    if (
        !is_scalar($latitudeRaw) ||
        !is_scalar($longitudeRaw) ||
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float) $latitudeRaw;
    $longitude = (float) $longitudeRaw;

    if (
        !is_finite($latitude) ||
        !is_finite($longitude) ||
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are invalid.'
        ]);
    }

    // --------------------------------------------------
    // 12. VALIDATE OPTIONAL GPS ACCURACY
    // --------------------------------------------------

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (
            !is_scalar($accuracyRaw) ||
            !is_numeric($accuracyRaw) ||
            !is_finite((float) $accuracyRaw) ||
            (float) $accuracyRaw < 0
        ) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a valid number.'
            ]);
        }

        $accuracy = (float) $accuracyRaw;
    }

    // --------------------------------------------------
    // 13. VALIDATE OPTIONAL PHOTO
    // --------------------------------------------------
    // IMPORTANT:
    // This version validates the photo but does not save
    // the image file or its path in the database.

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

        if ((int) $_FILES['photo']['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'Photo must not exceed 5 MB.'
            ]);
        }

        if (
            empty($_FILES['photo']['tmp_name']) ||
            !is_uploaded_file($_FILES['photo']['tmp_name'])
        ) {
            respond(422, [
                'success' => false,
                'message' => 'Invalid uploaded photo.'
            ]);
        }

        if (!class_exists('finfo')) {
            throw new RuntimeException(
                'PHP fileinfo extension is not enabled.'
            );
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($_FILES['photo']['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Only JPEG, PNG, WebP, and GIF images are allowed.'
            ]);
        }
    }

    // --------------------------------------------------
    // 14. CONNECT TO POSTGRESQL
    // --------------------------------------------------

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid database connection.'
        );
    }

    // --------------------------------------------------
    // 15. INSERT INCIDENT INTO DATABASE
    // --------------------------------------------------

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
                    :geom_longitude,
                    :geom_latitude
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
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude,
        ':description' => $description,
        ':persons_affected' => $personsAffected
    ]);

    // --------------------------------------------------
    // 16. GET INSERTED INCIDENT
    // --------------------------------------------------

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Database did not return an incident ID.'
        );
    }

    // --------------------------------------------------
    // 17. RETURN SUCCESS RESPONSE
    // --------------------------------------------------

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully!',
        'incident_id' => (int) $incident['incident_id'],
        'reported_at' => $incident['reported_at']
    ]);

} catch (Throwable $e) {

    // Write technical details to Render logs only.
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' .
        $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Please try again.'
    ]);
}
