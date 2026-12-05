<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not Found\n";
    exit;
}

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

try {
    $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    $statement = database()->prepare(
        'SELECT destination_url FROM redirect_rules WHERE starts_at <= :now ORDER BY starts_at DESC LIMIT 1'
    );
    $statement->execute(['now' => $now]);
    $destination = $statement->fetchColumn();
} catch (RuntimeException $exception) {
    error_log((string) $exception);
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Service unavailable</title>'
        . '<h1>Service temporarily unavailable</h1><p>Please try again shortly.</p></html>';
    exit;
}

if (is_string($destination) && isValidDestinationUrl($destination)) {
    header('Location: ' . $destination, true, 302);
    exit;
}

if (is_string($destination)) {
    error_log('A redirect rule contains an invalid destination URL.');
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Redirect configuration error\n";
    exit;
}

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>No redirect scheduled</title>
</head>
<body>
    <main>
        <h1>No redirect is currently scheduled</h1>
        <p>Please check back later.</p>
    </main>
</body>
</html>
