<?php
/**
 * Router for `php -S`: a stand-in TackQuote API for AdminPageTest.php. Bodies are
 * TackQuote's real shapes (see ConnectionTest.php). Every request is appended to the
 * log file named by TACK_FAKE_LOG, so a test can prove that no request was made.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$key = isset($_SERVER['HTTP_X_API_KEY']) ? $_SERVER['HTTP_X_API_KEY'] : '';
file_put_contents(getenv('TACK_FAKE_LOG'), $_SERVER['REQUEST_METHOD'] . ' ' . $path . "\n", FILE_APPEND);
file_put_contents(getenv('TACK_FAKE_LOG') . '.ua', (isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '') . "\n", FILE_APPEND);
header('Content-Type: application/json');

if ($path === '/health' || $path === '/v1/health') {
    echo '{"status":"ok","database":"connected","redis":"writable","version":"unknown","uptime":12.5,"timestamp":"2026-11-27T00:00:00.000Z"}';
    return true;
}
if ($path === '/v1/integrations/zencart/ping') {
    if ($key === 'good_key') {
        echo '{"ok":true,"tenantId":"00000000-0000-4000-8000-000000000001","capabilities":["lifecycle"]}';
    } elseif ($key === 'old_key' || $key === 'grid_key') {
        // The workspace may use the grid: `old_key` was made without storefront:read.
        echo '{"ok":true,"tenantId":"00000000-0000-4000-8000-000000000001","capabilities":["lifecycle","'
            . ($key === 'grid_key' ? 'option_grid' : 'option_grid_needs_key') . '"]}';
    } elseif ($key === 'html_key') {
        http_response_code(403);
        echo '{"statusCode":403,"message":"Plan <img src=x onerror=alert(1)> limit","error":"Forbidden"}';
    } else {
        http_response_code(401);
        echo '{"statusCode":401,"code":"api_key_invalid","message":"Invalid API key"}';
    }
    return true;
}
if ($path === '/v1/integrations/zencart/general-forms') {
    if ($key === 'good_key') {
        echo '{"forms":[{"id":"0f8fad5b-d9cb-469f-a165-70867728950e","name":"Contact <b>us</b>","slug":"contact-us","embedUrl":"https://tackquote.com/f/acme/contact-us?embed=1"},'
            . '{"id":"7c9e6679-7425-40de-944b-e07fc1f90ae7","name":"Bad","slug":"x","embedUrl":"https://evil.example/f/acme/x?embed=1"}]}';
    } else {
        http_response_code(401);
        echo '{"statusCode":401,"code":"api_key_invalid","message":"Invalid API key"}';
    }
    return true;
}
// Connect with TackQuote (1.3.0): tack `/v1/storefront-connect/zencart/*` answer shapes.
if ($path === '/v1/storefront-connect/zencart/requests' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    file_put_contents(getenv('TACK_FAKE_LOG') . '.body', (string) file_get_contents('php://input'));
    http_response_code(201);
    echo '{"requestId":"zcr_AAAAAAAAAAAAAAAAAAAAAA","connectUrl":"https://app.tackquote.com/auth/connect/zencart?request=zcr_AAAAAAAAAAAAAAAAAAAAAA","expiresIn":900}';
    return true;
}
http_response_code(404);
echo '{"statusCode":404,"code":"NOTFOUND","message":"Cannot GET ' . $path . '"}';
return true;
