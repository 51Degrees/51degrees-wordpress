<?php
/**
 * For the integration tests. The test server loads this before every request
 * through auto_prepend_file, so its log has a line for each request. PHP's
 * built-in server writes no line for a script that ends with exit, which
 * wp-login.php does. The line leaves out the query string.
 */

if (PHP_SAPI === 'cli-server') {
    $fiftyonedegrees_request_start = microtime(true);
    register_shutdown_function(function () use ($fiftyonedegrees_request_start) {
        file_put_contents('php://stderr', sprintf(
            "[%s] request: %s %s %d %dms\n",
            date('D M d H:i:s Y'),
            $_SERVER['REQUEST_METHOD'] ?? '',
            strtok($_SERVER['REQUEST_URI'] ?? '', '?'),
            http_response_code(),
            (microtime(true) - $fiftyonedegrees_request_start) * 1000));
    });
}
