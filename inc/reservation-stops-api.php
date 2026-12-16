<?php
/** Staff-operated booking intake switch; the Operations plugin owns transactions. */
if (!defined('ABSPATH')) exit;

function wowthai_reservation_stop_permission($request = null) {
    if (current_user_can('manage_options') || current_user_can('manage_woocommerce') || current_user_can('edit_shop_orders')) return true;
    return wowthai_hours_api_error('reservation_stop_forbidden', 'Keine Berechtigung.', is_user_logged_in() ? 403 : 401);
}

function wowthai_reservation_stop_date($value) {
    $date = wowthai_hours_api_date($value);
    if (is_wp_error($date)) return $date;
    $today = wowthai_now()->setTime(0,0);
    if ($date < $today || $date > $today->modify('+90 days')) return wowthai_hours_api_error('reservation_stop_date', 'Datum muss innerhalb der nächsten 90 Tage liegen.');
    return $date;
}

/** Compare per-date state, so independent dates do not overwrite each other. */
function wowthai_reservation_stop_snapshot(DateTimeImmutable $date, array $stops): array {
    $ymd = $date->format('Y-m-d');
    $scope = wowthai_reservation_stop_scope($date,$stops);
    return ['date'=>$ymd, 'scope'=>$scope, 'revision'=>hash('sha256',wp_json_encode([$ymd,$scope])),
        'timezone'=>'Europe/Vienna', 'can_edit'=>wowthai_reservation_stop_permission() === true];
}

function wowthai_reservation_stop_read($request) {
    $permission = wowthai_reservation_stop_permission(); if (is_wp_error($permission)) return $permission;
    $date = wowthai_reservation_stop_date($request['date']); if (is_wp_error($date)) return $date;
    $stops = wowthai_reservation_stops_config(); if (is_wp_error($stops)) return $stops;
    return wowthai_reservation_stop_snapshot($date,$stops);
}

function wowthai_reservation_stop_save($request) {
    global $wpdb;
    $permission = wowthai_reservation_stop_permission(); if (is_wp_error($permission)) return $permission;
    if (!wp_verify_nonce((string)$request->get_header('X-WP-Nonce'),'wp_rest')) return wowthai_hours_api_error('reservation_stop_nonce', 'Sitzung abgelaufen. Bitte neu anmelden.',403);
    $body = $request->get_json_params();
    if (!is_array($body)) return wowthai_hours_api_error('reservation_stop_payload', 'Ungültige Anfrage.');
    $date = wowthai_reservation_stop_date($body['date'] ?? null); if (is_wp_error($date)) return $date;
    if (!in_array($body['scope'] ?? null,['open','all','lunch','dinner'],true)) return wowthai_hours_api_error('reservation_stop_scope', 'Bitte einen gültigen Bereich wählen.');
    $lock = wowthai_hours_api_lock_name();
    if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock)) !== '1') return wowthai_hours_api_error('reservation_stop_busy', 'Stand wird gerade gespeichert. Bitte erneut versuchen.',503);
    try {
        wowthai_hours_api_refresh_options();
        $stops = wowthai_reservation_stops_config(); if (is_wp_error($stops)) return $stops;
        $current = wowthai_reservation_stop_snapshot($date,$stops);
        if (($body['revision'] ?? '') !== $current['revision']) return wowthai_hours_api_error('reservation_stop_stale', 'Ein anderer Mitarbeiter hat diesen Tag geändert. Bitte neu laden.',409);
        $next = $stops; $key = $date->format('Y-m-d');
        if ($body['scope'] === 'open') unset($next[$key]); else $next[$key] = $body['scope'];
        ksort($next);
        if ($next !== $stops && !update_option('wowthai_reservation_stops',$next,false)) return wowthai_hours_api_error('reservation_stop_write', 'Änderung konnte nicht gespeichert werden.',503);
        wowthai_hours_api_refresh_options();
        $stored = wowthai_reservation_stops_config();
        if (is_wp_error($stored) || $stored !== $next) return wowthai_hours_api_error('reservation_stop_write', 'Gespeicherter Stand konnte nicht bestätigt werden.',503);
        wowthai_hours_api_invalidate_public();
        return wowthai_reservation_stop_snapshot($date,$stored);
    } catch (Throwable $e) {
        return wowthai_hours_api_error('reservation_stop_unavailable', 'Reservierungsstand derzeit nicht verfügbar. Bitte neu laden.',503);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}

/** Run after authentication and immediately before the existing create callback. */
function wowthai_reservation_stop_guard($response, $request) {
    if ($response !== null || $request->get_method() !== 'POST' || rtrim($request->get_route(),'/') !== '/wowthai-operations/v1/reservations') return $response;
    $date = wowthai_hours_api_date($request->get_param('date'));
    $time = $request->get_param('time');
    if (is_wp_error($date) || !is_string($time) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$time)) return wowthai_hours_api_error('reservation_fields', 'Bitte gültiges Datum und Uhrzeit wählen.');
    wowthai_hours_api_refresh_options();
    if (wowthai_reservation_stop_blocks($date,$time)) return wowthai_hours_api_error('reservation_stopped',wowthai_reservation_stop_message($date),409);
    return $response;
}
add_filter('rest_dispatch_request','wowthai_reservation_stop_guard',10,2);

add_action('rest_api_init',static function () {
    register_rest_route('wowthai-hours/v1','/reservation-stop',[
        ['methods'=>'GET','permission_callback'=>'wowthai_reservation_stop_permission','callback'=>static fn($r)=>wowthai_hours_api_response(wowthai_reservation_stop_read($r))],
        ['methods'=>'PUT','permission_callback'=>'wowthai_reservation_stop_permission','callback'=>static fn($r)=>wowthai_hours_api_response(wowthai_reservation_stop_save($r))],
    ]);
});
