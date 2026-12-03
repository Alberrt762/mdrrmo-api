
<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 */

$allowedOrigin = 'https://mdrrmo-constituents-nnxw.hatchable.site';

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
}

header('Vary: Origin');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Access-Control-Max-Age: 86400');
header('Content-Type: application/json; charset=utf-8');

// JSON response helper
function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// Handle browser preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Only POST is allowed
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

try {

    // Database connection
    $databaseFile = __DIR__ . '/../../src/db_connection.php';

    if (!is_file($databaseFile)) {
        throw new RuntimeException(
            'Database connection file not found.'
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() was not found.'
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

    // Get submitted form data
    $emergencyType = trim(
        (string)($_POST['emergency_type'] ?? '')
    );

    $description = trim(
        (string)($_POST['description'] ?? '')
    );

    $personsRaw = $_POST['persons_affected'] ?? null;
    $latitudeRaw = $_POST['latitude'] ?? null;
    $longitudeRaw = $_POST['longitude'] ?? null;
    $accuracyRaw = $_POST['gps_accuracy'] ?? null;

    // Allowed emergency types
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

    // Validate description
    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'Description must not exceed 5000 characters.'
        ]);
    }

    // Validate affected persons
    if (
        !is_scalar($personsRaw) ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    $personsAffected = (int)$personsRaw;

    // Validate GPS coordinates
    if (
        !is_scalar($latitudeRaw) ||
        !is_scalar($longitudeRaw) ||
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS coordinates are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;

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
            'message' => 'Invalid GPS coordinates.'
        ]);
    }

    // Validate GPS accuracy
    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (
            !is_scalar($accuracyRaw) ||
            !is_numeric($accuracyRaw) ||
            !is_finite((float)$accuracyRaw) ||
            (float)$accuracyRaw < 0
        ) {
            respond(422, [
                'success' => false,
                'message' => 'Invalid GPS accuracy.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    // Validate optional photo (not stored yet)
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
                'message' => 'Invalid uploaded photo.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($photo['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Unsupported photo format.'
            ]);
        }
    }

    // Insert incident into PostgreSQL/PostGIS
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

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Database did not return the new incident.'
        );
    }

    // Successful response
    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reported_at' => $incident['reported_at']
    ]);

} catch (Throwable $e) {

    // Log actual error in Render
    error_log(
        'MDRRMO API ERROR: ' .
        get_class($e) . ': ' .
        $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save emergency report. Check server logs.'
    ]);
}
