<?php
/** Reservation intake only. Never change kitchen hours or existing bookings. */
if (!defined('ABSPATH')) exit;

/** Read-only; no saved option means every day is open for new requests. */
function wowthai_reservation_stops_config() {
    $stops = get_option('wowthai_reservation_stops', []);
    if (!is_array($stops)) return new WP_Error('reservation_stop_storage', 'Reservierungsstand ist ungültig.', ['status'=>503]);
    foreach ($stops as $key => $scope) {
        $date = is_string($key) ? DateTimeImmutable::createFromFormat('!Y-m-d', $key, wowthai_timezone()) : false;
        if (!$date || $date->format('Y-m-d') !== $key || !in_array($scope, ['all','lunch','dinner'], true)) {
            return new WP_Error('reservation_stop_storage', 'Reservierungsstand ist ungültig.', ['status'=>503]);
        }
    }
    return $stops;
}

function wowthai_reservation_stop_scope(DateTimeImmutable $date, ?array $stops = null): string {
    $stops = $stops ?? wowthai_reservation_stops_config();
    // Corrupt intake configuration must not silently reopen booking slots.
    return is_array($stops) ? ($stops[$date->setTimezone(wowthai_timezone())->format('Y-m-d')] ?? 'open') : 'all';
}

function wowthai_reservation_stop_blocks(DateTimeImmutable $date, string $time, ?array $stops = null): bool {
    $scope = wowthai_reservation_stop_scope($date, $stops);
    if ($scope === 'open') return false;
    if ($scope === 'all' || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) return true;
    // Match the existing Betrieb operational grouping: Mittag before 16 Uhr.
    return $scope === ($time < '16:00' ? 'lunch' : 'dinner');
}

function wowthai_reservation_stop_message(DateTimeImmutable $date): string {
    $scope = wowthai_reservation_stop_scope($date);
    if ($scope === 'open') return '';
    if ($scope === 'all') return 'Für diesen Tag werden keine weiteren Reservierungen angenommen. Bitte wählen Sie ein anderes Datum.';
    return ($scope === 'lunch' ? 'Mittags' : 'Abends') . ' werden keine weiteren Reservierungen angenommen. Bitte wählen Sie eine andere verfügbare Uhrzeit.';
}
