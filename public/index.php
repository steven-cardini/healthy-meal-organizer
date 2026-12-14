<?php

declare(strict_types=1);

require __DIR__ . '/../src/app.php';

ini_set('display_errors', PHP_SAPI === 'cli-server' ? '1' : '0');
date_default_timezone_set(TIME_ZONE);

header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' https://cdn.jsdelivr.net; "
    . "img-src 'self' data:; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Strict-Transport-Security: max-age=31536000');

set_exception_handler(function (Throwable $e): void {
    error_log((string)$e);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    render_error(500, 'Es ist ein Fehler aufgetreten. Versuche es später nochmals.');
});

const ROUTES = [
    'GET /' => 'day_page',
    'GET /week' => 'week_page',
    'GET /planning' => 'planning_page',
    'GET /grocery-list' => 'grocery_list_page',
    'POST /planning/blueprint' => 'choose_blueprint_action',
    'POST /planning/leftovers' => 'planning_leftovers_action',
    'GET /planning/complete' => 'complete_page',
    'POST /planning/complete' => 'complete_action',
    'GET /week-blueprints' => 'week_blueprints_page',
    'POST /week-blueprints/slot' => 'save_blueprint_slot_action',
    'POST /week-blueprints/leftovers' => 'blueprint_leftovers_action',
    'GET /swap' => 'swap_page',
    'POST /swap/exchange' => 'swap_exchange_action',
    'POST /swap/move' => 'swap_move_action',
    'POST /swap/meal' => 'swap_meal_action',
    'GET /swap/skip' => 'skip_page',
    'POST /swap/skip' => 'skip_action',
    'POST /swap/reset' => 'reset_action',
    'GET /meals' => 'meals_page',
    'GET /meals/new' => 'new_meal_page',
    'POST /meals/new' => 'new_meal_action',
    'GET /meals/edit' => 'edit_meal_page',
    'POST /meals/edit' => 'edit_meal_action',
    'POST /meals/delete' => 'delete_meal_action',
    'GET /login' => 'login_page',
    'POST /login' => 'login_action',
];

$config = load_config(getenv('MENUPLAN_CONFIG') ?: ROOT_DIR . '/config.php');
$db = open_db($config['data_dir']);
start_session($config['data_dir']);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] === 'HEAD' ? 'GET' : $_SERVER['REQUEST_METHOD'];

if ($path !== '/login' && !logged_in()) {
    redirect('/login');
}
if (logged_in()) {
    plan_current_week($db);
}
$handler = ROUTES["$method $path"] ?? null;
if ($handler === null) {
    $pathExists = array_filter(array_keys(ROUTES), fn(string $route): bool => str_ends_with($route, " $path")) !== [];
    render_error($pathExists ? 405 : 404, 'Diese Seite gibt es nicht.');
}
if ($method === 'POST' && !csrf_valid()) {
    render_error(400, 'Die Anfrage ist abgelaufen. Lade die Seite neu und versuche es nochmals.');
}
$handler($db, $config);
