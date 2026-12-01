
<?php
/**
 * Tavulani role-aware read-only assistant.
 * Customer/guest: public accommodation names and recorded starting prices only.
 * Accommodation owner/staff: aggregate booking statistics for assigned properties only.
 * Super Admin: system statistics and plan-fee arrears only if a dedicated billing schema is present.
 * No model-generated SQL, no booking writes, no payment writes.
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

if (!isset($pdo) && isset($GLOBALS['pdo'])) {
    $pdo = $GLOBALS['pdo'];
}

function tva_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function tva_role(): string
{
    $role = strtolower(trim((string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? 'guest')));
    $allowed = ['customer', 'accommodation_owner', 'accommodation_staff', 'super_admin'];
    return in_array($role, $allowed, true) ? $role : 'guest';
}

function tva_user_id(): int
{
    return (int)($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
}

function tva_ident(string $name): string
{
    return '`' . str_replace('`', '', $name) . '`';
}

function tva_tables(PDO $pdo): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $cache = [];

    try {
        $stmt = $pdo->query('SHOW TABLES');

        foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN, 0) : []) as $table) {
            $cache[strtolower((string)$table)] = (string)$table;
        }
    } catch (Throwable $e) {
        error_log('Tavulani AI: table discovery failed: ' . $e->getMessage());
    }

    return $cache;
}

function tva_table(PDO $pdo, array $candidates): ?string
{
    $tables = tva_tables($pdo);

    foreach ($candidates as $candidate) {
        if (isset($tables[strtolower($candidate)])) {
            return $tables[strtolower($candidate)];
        }
    }

    return null;
}

function tva_columns(PDO $pdo, string $table): array
{
    static $cache = [];

    $key = strtolower($table);

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $cache[$key] = [];

    if (!in_array($table, tva_tables($pdo), true)) {
        return [];
    }

    try {
        $stmt = $pdo->query('SHOW COLUMNS FROM ' . tva_ident($table));
        $cache[$key] = $stmt ? array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0)) : [];
    } catch (Throwable $e) {
        error_log('Tavulani AI: column discovery failed: ' . $e->getMessage());
    }

    return $cache[$key];
}

function tva_pick(array $columns, array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $columns, true)) {
            return $candidate;
        }
    }

    return null;
}

function tva_count_table(PDO $pdo, string $table): ?int
{
    if (!in_array($table, tva_tables($pdo), true)) {
        return null;
    }

    try {
        $stmt = $pdo->query('SELECT COUNT(*) FROM ' . tva_ident($table));
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('Tavulani AI: count failed for ' . $table . ': ' . $e->getMessage());
        return null;
    }
}

function tva_count_by_values(PDO $pdo, string $table, string $column): array
{
    $columns = tva_columns($pdo, $table);

    if (!in_array($column, $columns, true)) {
        return [];
    }

    try {
        $sql = "SELECT LOWER(COALESCE(" . tva_ident($column) . ", 'unknown')) AS label, COUNT(*) AS total "
             . 'FROM ' . tva_ident($table) . " GROUP BY LOWER(COALESCE(" . tva_ident($column) . ", 'unknown'))";

        $stmt = $pdo->query($sql);
        $out = [];

        foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $row) {
            $out[(string)$row['label']] = (int)$row['total'];
        }

        return $out;
    } catch (Throwable $e) {
        error_log('Tavulani AI: status count failed: ' . $e->getMessage());
        return [];
    }
}

function tva_sum_statuses(array $groups, array $statuses): int
{
    $total = 0;

    foreach ($statuses as $status) {
        $total += (int)($groups[strtolower($status)] ?? 0);
    }

    return $total;
}

function tva_extract_destination(string $message): ?string
{
    if (!preg_match('/\b(?:in|near|around)\s+([a-z][a-z\s\'-]{1,35}?)(?=\s+(?:for|with|under|over|please|and|but|show|find|list|looking|that|which|accommodation|guesthouse|guest\s*house|hotel|lodge|price|prices)\b|[?.!,;]|$)/i', $message, $m)) {
        return null;
    }

    $place = trim(preg_replace('/\s+/', ' ', $m[1]));

    if ($place === '' || in_array(strtolower($place), ['me', 'my area', 'nearby'], true)) {
        return null;
    }

    return substr($place, 0, 60);
}

function tva_type_patterns(string $message): array
{
    $m = strtolower($message);

    if (preg_match('/\bguest\s*house\b|\bguesthouse|\bguesthouses\b/', $m)) {
        return ['%guesthouse%', '%guest_house%', '%guest house%'];
    }

    if (preg_match('/\bhotels?\b/', $m)) {
        return ['%hotel%'];
    }

    if (preg_match('/\bbed\s*(?:and|&)\s*breakfast\b|\bb\s*&\s*b\b|\bbnb\b/', $m)) {
        return ['%bed_and_breakfast%', '%bed and breakfast%', '%b&b%', '%bnb%'];
    }

    if (preg_match('/\blodges?\b/', $m)) {
        return ['%lodge%'];
    }

    if (preg_match('/\bself\s*[- ]?catering\b/', $m)) {
        return ['%self_catering%', '%self catering%'];
    }

    return [];
}

function tva_is_listing_request(string $message): bool
{
    return (bool)preg_match('/\baccommodations?\b|\bproperties\b|\bproperty\b|\bhotels?\b|\bguest\s*houses?\b|\bguesthouses?\b|\blodges?\b|\bb\s*&\s*b\b|\bbnb\b|\bbed\s*(?:and|&)\s*breakfast\b|\bself\s*[- ]?catering\b|\bprices?\b|\bcosts?\b|\bhow much\b|\brates?\b|\bshow me\b|\blist\b/i', $message);
}

function tva_is_booking_action_request(string $message): bool
{
    return (bool)preg_match('/\b(book|booking|reserve|reservation|cancel|cancellation|change my booking|modify my booking|check availability|available room|room availability)\b/i', $message);
}

function tva_public_accommodations(PDO $pdo, string $message): array
{
    $table = tva_table($pdo, ['accommodations']);

    if (!$table) {
        return [];
    }

    $columns = tva_columns($pdo, $table);

    $idCol = tva_pick($columns, ['id', 'accommodation_id']);
    $nameCol = tva_pick($columns, ['name', 'accommodation_name', 'title']);

    if (!$idCol || !$nameCol) {
        return [];
    }

    $cityCol = tva_pick($columns, ['city', 'town', 'suburb', 'location']);
    $typeCol = tva_pick($columns, ['accommodation_type', 'type', 'category']);
    $statusCol = tva_pick($columns, ['status', 'listing_status', 'approval_status']);

    // Do not expose records if public/approved state cannot be checked.
    if (!$statusCol) {
        return [];
    }

    $destination = tva_extract_destination($message);
    $types = tva_type_patterns($message);

    $select = [
        tva_ident($idCol) . ' AS id',
        tva_ident($nameCol) . ' AS name'
    ];

    $select[] = $cityCol ? tva_ident($cityCol) . ' AS city' : "'' AS city";
    $select[] = $typeCol ? tva_ident($typeCol) . ' AS accommodation_type' : "'' AS accommodation_type";

    $where = ['LOWER(' . tva_ident($statusCol) . ') IN (?, ?, ?, ?, ?)'];
    $params = ['approved', 'active', 'published', 'verified', 'live'];

    if ($destination) {
        $parts = [];

        foreach (array_filter([$cityCol, $nameCol]) as $col) {
            $parts[] = 'LOWER(' . tva_ident($col) . ') LIKE LOWER(?)';
            $params[] = '%' . $destination . '%';
        }

        if ($parts) {
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }
    }

    if ($typeCol && $types) {
        $parts = [];

        foreach ($types as $pattern) {
            $parts[] = 'LOWER(' . tva_ident($typeCol) . ') LIKE ?';
            $params[] = $pattern;
        }

        $where[] = '(' . implode(' OR ', $parts) . ')';
    }

    // Optional precise name lookup, for messages such as "price of Coastal Nest".
    if (preg_match('/\b(?:price|prices|cost|costs)\s+(?:of|for|at)\s+(.+?)(?:[?.!,;]|$)/i', $message, $m)) {
        $needle = trim(preg_replace('/\b(?:please|tonight|today|tomorrow)\b/i', '', $m[1]));

        if (strlen($needle) >= 3) {
            $where[] = 'LOWER(' . tva_ident($nameCol) . ') LIKE LOWER(?)';
            $params[] = '%' . substr($needle, 0, 100) . '%';
        }
    }

    $sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . tva_ident($table)
         . ' WHERE ' . implode(' AND ', $where)
         . ' ORDER BY ' . tva_ident($nameCol) . ' ASC LIMIT 12';

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('Tavulani AI: public accommodation search failed: ' . $e->getMessage());
        return [];
    }
}

function tva_price_map(PDO $pdo, array $accommodations): array
{
    if (!$accommodations) return [];

    $ids = array_values(array_unique(array_filter(array_map(
        static fn($row) => (int)($row['id'] ?? 0),
        $accommodations
    ))));

    if (!$ids) return [];

    $map = [];

    $roomTable = tva_table($pdo, ['room_types']);

    if ($roomTable) {
        $cols = tva_columns($pdo, $roomTable);

        $fk = tva_pick($cols, ['accommodation_id']);
        $priceCol = tva_pick($cols, ['base_price', 'price_per_night', 'nightly_rate', 'price']);
        $currencyCol = tva_pick($cols, ['currency', 'currency_code']);
        $roomStatusCol = tva_pick($cols, ['status', 'room_status']);

        if ($fk && $priceCol) {
            $marks = implode(',', array_fill(0, count($ids), '?'));

            $select = [
                tva_ident($fk) . ' AS accommodation_id',
                tva_ident($priceCol) . ' AS listed_price'
            ];

            $select[] = $currencyCol
                ? tva_ident($currencyCol) . ' AS currency_code'
                : "'ZAR' AS currency_code";

            $sql = 'SELECT ' . implode(', ', $select)
                 . ' FROM ' . tva_ident($roomTable)
                 . ' WHERE ' . tva_ident($fk) . ' IN (' . $marks . ')'
                 . ' AND ' . tva_ident($priceCol) . ' > 0';

            $params = $ids;

            if ($roomStatusCol) {
                $sql .= ' AND LOWER(' . tva_ident($roomStatusCol) . ') IN (?, ?, ?, ?)';
                array_push($params, 'active', 'approved', 'published', 'available');
            }

            $sql .= ' ORDER BY ' . tva_ident($priceCol) . ' ASC LIMIT 300';

            try {
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);

                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $id = (int)$row['accommodation_id'];

                    if (
                        $id > 0 &&
                        !isset($map[$id]) &&
                        is_numeric($row['listed_price']) &&
                        (float)$row['listed_price'] > 0
                    ) {
                        $map[$id] = [
                            'price' => (float)$row['listed_price'],
                            'currency' => trim((string)($row['currency_code'] ?? 'ZAR')) ?: 'ZAR'
                        ];
                    }
                }
            } catch (Throwable $e) {
                error_log('Tavulani AI: room price lookup failed: ' . $e->getMessage());
            }
        }
    }

    $accomTable = tva_table($pdo, ['accommodations']);

    if ($accomTable) {
        $cols = tva_columns($pdo, $accomTable);

        $idCol = tva_pick($cols, ['id', 'accommodation_id']);
        $priceCol = tva_pick($cols, ['base_price', 'price_per_night', 'nightly_rate', 'price']);
        $currencyCol = tva_pick($cols, ['currency', 'currency_code']);

        $missing = array_values(array_filter($ids, static fn($id) => !isset($map[$id])));

        if ($idCol && $priceCol && $missing) {
            $marks = implode(',', array_fill(0, count($missing), '?'));

            $select = [
                tva_ident($idCol) . ' AS id',
                tva_ident($priceCol) . ' AS listed_price'
            ];

            $select[] = $currencyCol
                ? tva_ident($currencyCol) . ' AS currency_code'
                : "'ZAR' AS currency_code";

            try {
                $stmt = $pdo->prepare(
                    'SELECT ' . implode(', ', $select) .
                    ' FROM ' . tva_ident($accomTable) .
                    ' WHERE ' . tva_ident($idCol) . ' IN (' . $marks . ')'
                );

                $stmt->execute($missing);

                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    if (is_numeric($row['listed_price']) && (float)$row['listed_price'] > 0) {
                        $map[(int)$row['id']] = [
                            'price' => (float)$row['listed_price'],
                            'currency' => trim((string)($row['currency_code'] ?? 'ZAR')) ?: 'ZAR'
                        ];
                    }
                }
            } catch (Throwable $e) {
                error_log('Tavulani AI: accommodation price lookup failed: ' . $e->getMessage());
            }
        }
    }

    return $map;
}

function tva_guest_answer(PDO $pdo, string $message): string
{
    $disclaimer = 'I can only share accommodation names and their recorded starting prices. I can’t make, change, cancel, or confirm bookings, and I can’t verify live availability. For booking assistance, please contact the accommodation manager or Tavulani support/HR.';

    if (preg_match('/^\s*(hi|hello|hey|good morning|good afternoon|good evening|sawubona)\b/i', $message)) {
        return 'Hello! Welcome to Tavulani. I can list public accommodations and their recorded starting prices. ' . $disclaimer;
    }

    if (preg_match('/\b(what can you do|how can you help|help|your purpose|your job)\b/i', $message)) {
        return 'I provide accommodation names and recorded starting prices only. ' . $disclaimer;
    }

    if (tva_is_booking_action_request($message) && !tva_is_listing_request($message)) {
        return $disclaimer;
    }

    if (!tva_is_listing_request($message)) {
        return $disclaimer;
    }

    $rows = tva_public_accommodations($pdo, $message);

    if (!$rows) {
        $destination = tva_extract_destination($message);

        $notFound = $destination
            ? 'I couldn’t find matching public accommodation listings for ' . $destination . ' in the current records.'
            : 'I couldn’t find matching public accommodation listings in the current records.';

        return $notFound . ' ' . $disclaimer;
    }

    $prices = tva_price_map($pdo, $rows);

    $lines = ['Here are the matching accommodations and their recorded starting prices:'];

    foreach ($rows as $row) {
        $name = trim((string)($row['name'] ?? 'Accommodation')) ?: 'Accommodation';
        $city = trim((string)($row['city'] ?? ''));
        $type = trim(str_replace('_', ' ', (string)($row['accommodation_type'] ?? '')));

        $line = '- ' . $name;

        if ($city !== '') {
            $line .= ' — ' . $city;
        }

        if ($type !== '') {
            $line .= ' (' . $type . ')';
        }

        $id = (int)($row['id'] ?? 0);

        if (isset($prices[$id])) {
            $p = $prices[$id];
            $currency = strtoupper((string)$p['currency']);
            $amount = number_format((float)$p['price'], 2, '.', ',');

            $line .= ' — from ' .
                (($currency === 'ZAR' || $currency === 'R') ? 'R ' : $currency . ' ') .
                $amount . ' per night';
        } else {
            $line .= ' — price not listed';
        }

        $lines[] = $line;
    }

    $lines[] = 'These are recorded starting prices, not a confirmation of room availability or a final booking price.';
    $lines[] = $disclaimer;

    return implode("\n", $lines);
}

function tva_allowed_property_ids(PDO $pdo, int $userId, string $role): array
{
    if ($userId <= 0) return [];

    $accomTable = tva_table($pdo, ['accommodations']);
    if (!$accomTable) return [];

    $accomCols = tva_columns($pdo, $accomTable);
    $idCol = tva_pick($accomCols, ['id', 'accommodation_id']);

    if (!$idCol) return [];

    $ids = [];

    if ($role === 'accommodation_owner') {
        $ownerCol = tva_pick($accomCols, ['owner_user_id', 'owner_id', 'user_id']);

        if ($ownerCol) {
            try {
                $stmt = $pdo->prepare(
                    'SELECT ' . tva_ident($idCol) .
                    ' FROM ' . tva_ident($accomTable) .
                    ' WHERE ' . tva_ident($ownerCol) . ' = ?'
                );

                $stmt->execute([$userId]);
                $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
            } catch (Throwable $e) {
                error_log('Tavulani AI: owner property lookup failed: ' . $e->getMessage());
            }
        }
    } elseif ($role === 'accommodation_staff') {
        $staffTable = tva_table($pdo, ['accommodation_staff']);

        if ($staffTable) {
            $staffCols = tva_columns($pdo, $staffTable);

            $staffUserCol = tva_pick($staffCols, ['user_id', 'staff_user_id']);
            $staffAccomCol = tva_pick($staffCols, ['accommodation_id', 'property_id']);
            $staffStatusCol = tva_pick($staffCols, ['status', 'assignment_status']);
            $staffActiveCol = tva_pick($staffCols, ['is_active', 'active', 'enabled']);
            $staffDeletedCol = tva_pick($staffCols, ['deleted_at', 'removed_at']);

            if ($staffUserCol && $staffAccomCol) {
                try {
                    $sql = 'SELECT ' . tva_ident($staffAccomCol) .
                           ' FROM ' . tva_ident($staffTable) .
                           ' WHERE ' . tva_ident($staffUserCol) . ' = ?';

                    $params = [$userId];

                    if ($staffStatusCol) {
                        $sql .= ' AND LOWER(' . tva_ident($staffStatusCol) . ') IN (?, ?, ?)';
                        array_push($params, 'active', 'approved', 'enabled');
                    }

                    if ($staffActiveCol) {
                        $sql .= ' AND ' . tva_ident($staffActiveCol) . ' = 1';
                    }

                    if ($staffDeletedCol) {
                        $sql .= ' AND ' . tva_ident($staffDeletedCol) . ' IS NULL';
                    }

                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);

                    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
                } catch (Throwable $e) {
                    error_log('Tavulani AI: staff assignment lookup failed: ' . $e->getMessage());
                }
            }
        }
    }

    $ids = array_values(array_unique(array_filter($ids, static fn($id) => $id > 0)));

    return $ids;
}

function tva_property_names(PDO $pdo, array $ids): array
{
    if (!$ids) return [];

    $table = tva_table($pdo, ['accommodations']);
    if (!$table) return [];

    $cols = tva_columns($pdo, $table);

    $idCol = tva_pick($cols, ['id', 'accommodation_id']);
    $nameCol = tva_pick($cols, ['name', 'accommodation_name', 'title']);

    if (!$idCol || !$nameCol) return [];

    $marks = implode(',', array_fill(0, count($ids), '?'));

    try {
        $stmt = $pdo->prepare(
            'SELECT ' . tva_ident($idCol) . ' AS id, ' .
            tva_ident($nameCol) . ' AS name FROM ' . tva_ident($table) .
            ' WHERE ' . tva_ident($idCol) . ' IN (' . $marks . ')' .
            ' ORDER BY ' . tva_ident($nameCol) . ' ASC'
        );

        $stmt->execute($ids);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('Tavulani AI: property names failed: ' . $e->getMessage());
        return [];
    }
}

function tva_booking_stats(PDO $pdo, array $propertyIds): array
{
    $empty = [
        'available' => false,
        'total' => 0,
        'pending' => 0,
        'confirmed' => 0,
        'in_progress' => 0,
        'completed' => 0,
        'cancelled' => 0,
        'other' => 0
    ];

    if (!$propertyIds) return $empty;

    $bookingTable = tva_table($pdo, ['bookings']);
    if (!$bookingTable) return $empty;

    $bCols = tva_columns($pdo, $bookingTable);

    $bId = tva_pick($bCols, ['id', 'booking_id']);
    $bStatus = tva_pick($bCols, ['status', 'booking_status', 'reservation_status']);

    if (!$bId) return $empty;

    $directAccom = tva_pick($bCols, ['accommodation_id', 'property_id']);
    $from = tva_ident($bookingTable) . ' b';
    $where = '';
    $params = [];

    if ($directAccom) {
        $marks = implode(',', array_fill(0, count($propertyIds), '?'));
        $where = ' WHERE b.' . tva_ident($directAccom) . ' IN (' . $marks . ')';
        $params = $propertyIds;
    } else {
        $itemsTable = tva_table($pdo, ['booking_items']);

        if (!$itemsTable) return $empty;

        $iCols = tva_columns($pdo, $itemsTable);

        $iBookingId = tva_pick($iCols, ['booking_id']);
        $iAccomId = tva_pick($iCols, ['accommodation_id', 'property_id']);

        if (!$iBookingId || !$iAccomId) return $empty;

        $marks = implode(',', array_fill(0, count($propertyIds), '?'));

        $from .= ' INNER JOIN ' . tva_ident($itemsTable) .
                 ' bi ON bi.' . tva_ident($iBookingId) .
                 ' = b.' . tva_ident($bId);

        $where = ' WHERE bi.' . tva_ident($iAccomId) . ' IN (' . $marks . ')';
        $params = $propertyIds;
    }

    $statusSelect = $bStatus
        ? 'LOWER(COALESCE(b.' . tva_ident($bStatus) . ', "unknown"))'
        : '"unknown"';

    try {
        $stmt = $pdo->prepare(
            'SELECT ' . $statusSelect . ' AS booking_status, ' .
            'COUNT(DISTINCT b.' . tva_ident($bId) . ') AS total ' .
            'FROM ' . $from . $where .
            ' GROUP BY ' . $statusSelect
        );

        $stmt->execute($params);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $groups = [];

        foreach ($rows as $row) {
            $groups[strtolower((string)$row['booking_status'])] = (int)$row['total'];
        }

        $stats = $empty;
        $stats['available'] = true;
        $stats['total'] = array_sum($groups);

        $stats['pending'] = tva_sum_statuses($groups, [
            'pending', 'awaiting_confirmation', 'awaiting confirmation', 'requested', 'new'
        ]);

        $stats['confirmed'] = tva_sum_statuses($groups, [
            'confirmed', 'accepted', 'approved', 'booked'
        ]);

        $stats['in_progress'] = tva_sum_statuses($groups, [
            'checked_in', 'checked-in', 'checked in', 'in_house',
            'in-house', 'in progress', 'in_progress'
        ]);

        $stats['completed'] = tva_sum_statuses($groups, [
            'completed', 'checked_out', 'checked-out', 'checked out', 'complete'
        ]);

        $stats['cancelled'] = tva_sum_statuses($groups, [
            'cancelled', 'canceled', 'rejected', 'declined',
            'no_show', 'no-show', 'expired'
        ]);

        $known = $stats['pending'] + $stats['confirmed'] +
                 $stats['in_progress'] + $stats['completed'] +
                 $stats['cancelled'];

        $stats['other'] = max(0, $stats['total'] - $known);
        $stats['raw_statuses'] = $groups;

        return $stats;
    } catch (Throwable $e) {
        error_log('Tavulani AI: booking stats failed: ' . $e->getMessage());
        return $empty;
    }
}

function tva_owner_staff_answer(PDO $pdo, string $message, string $role): string
{
    $userId = tva_user_id();

    if ($userId <= 0) {
        return 'I can show read-only booking statistics for properties linked to your account, but I can’t identify your account session. Please sign in again and reload the page.';
    }

    $ids = tva_allowed_property_ids($pdo, $userId, $role);

    if (!$ids) {
        return 'I couldn’t find any active accommodation assignments linked to your signed-in account. Ask your Super Admin to check your property assignment.';
    }

    $names = tva_property_names($pdo, $ids);
    $stats = tva_booking_stats($pdo, $ids);

    $label = $role === 'accommodation_owner'
        ? 'Accommodation owner'
        : 'Accommodation staff';

    $lines = [$label . ' statistics — read-only'];

    $lines[] = 'Properties in your access scope: ' . count($ids) .
        ($names ? ' (' . implode(', ', array_map(static fn($r) => (string)$r['name'], $names)) . ')' : '');

    if (!$stats['available']) {
        $lines[] = 'Booking statistics are unavailable because the expected booking table or property relationship could not be identified in the database.';
    } else {
        $lines[] = 'Total bookings: ' . $stats['total'];
        $lines[] = 'Pending / awaiting confirmation: ' . $stats['pending'];
        $lines[] = 'Confirmed: ' . $stats['confirmed'];
        $lines[] = 'Currently checked in / in progress: ' . $stats['in_progress'];
        $lines[] = 'Completed: ' . $stats['completed'];
        $lines[] = 'Cancelled / rejected / no-show: ' . $stats['cancelled'];

        if ($stats['other'] > 0) {
            $lines[] = 'Other booking statuses: ' . $stats['other'];
        }
    }

    $lines[] = 'I only report statistics here. To open a booking, contact a manager or use the normal booking-management page. I cannot change or cancel bookings.';

    return implode("\n", $lines);
}

function tva_plan_fee_stats(PDO $pdo): array
{
    // Names here are explicitly subscription/plan billing tables. Generic payments
    // are considered only when they contain a clear plan/subscription discriminator.
    $candidates = [
        'subscription_invoices',
        'accommodation_plan_invoices',
        'plan_invoices',
        'subscription_payments',
        'accommodation_plan_payments',
        'plan_payments',
        'accommodation_subscriptions',
        'subscription_billing',
        'billing_invoices',
        'invoices',
        'payments'
    ];

    $chosen = null;
    $chosenCols = [];
    $chosenTypeCol = null;
    $chosenStatusCol = null;
    $chosenDueCol = null;
    $chosenAmountCol = null;
    $chosenAccomCol = null;
    $chosenPaidCol = null;

    foreach ($candidates as $candidate) {
        $table = tva_table($pdo, [$candidate]);

        if (!$table) continue;

        $cols = tva_columns($pdo, $table);
        $name = strtolower($table);

        $explicit = (
            strpos($name, 'plan') !== false ||
            strpos($name, 'subscription') !== false ||
            strpos($name, 'billing') !== false
        );

        $typeCol = tva_pick($cols, [
            'payment_type', 'invoice_type', 'billing_type',
            'category', 'type', 'purpose'
        ]);

        $subscriptionCol = tva_pick($cols, [
            'subscription_id', 'plan_id', 'subscription_plan_id'
        ]);

        if (!$explicit && !$typeCol && !$subscriptionCol) continue;

        $accomCol = tva_pick($cols, ['accommodation_id', 'property_id']);

        $statusCol = tva_pick($cols, [
            'payment_status', 'invoice_status', 'billing_status'
        ]);

        if (
            !$statusCol &&
            (
                strpos($name, 'invoice') !== false ||
                strpos($name, 'payment') !== false ||
                strpos($name, 'billing') !== false
            )
        ) {
            $statusCol = tva_pick($cols, ['status']);
        }

        $dueCol = tva_pick($cols, [
            'due_date', 'payment_due_date',
            'next_billing_date', 'renewal_due_date'
        ]);

        $amountCol = tva_pick($cols, [
            'amount_due', 'outstanding_amount', 'total_due',
            'plan_fee', 'subscription_fee', 'amount',
            'total_amount', 'fee', 'monthly_fee'
        ]);

        $paidCol = tva_pick($cols, ['paid_at', 'payment_date', 'settled_at']);
        $isPaidCol = tva_pick($cols, ['is_paid', 'paid']);

        if (!$accomCol || (!$statusCol && !$paidCol && !$isPaidCol)) continue;

        $chosen = $table;
        $chosenCols = $cols;
        $chosenTypeCol = $typeCol;
        $chosenStatusCol = $statusCol;
        $chosenDueCol = $dueCol;
        $chosenAmountCol = $amountCol;
        $chosenAccomCol = $accomCol;
        $chosenPaidCol = $paidCol ?: $isPaidCol;

        break;
    }

    if (!$chosen) {
        return [
            'detected' => false,
            'count' => null,
            'items' => [],
            'table' => null,
            'amount_available' => false
        ];
    }

    $name = strtolower($chosen);

    $explicitInvoiceLike = (
        strpos($name, 'invoice') !== false ||
        strpos($name, 'payment') !== false ||
        strpos($name, 'billing') !== false
    );

    $select = [
        tva_ident($chosenAccomCol) . ' AS accommodation_id'
    ];

    $select[] = $chosenStatusCol
        ? tva_ident($chosenStatusCol) . ' AS billing_status'
        : "'' AS billing_status";

    $select[] = $chosenDueCol
        ? tva_ident($chosenDueCol) . ' AS due_date'
        : 'NULL AS due_date';

    $select[] = $chosenAmountCol
        ? tva_ident($chosenAmountCol) . ' AS amount_due'
        : 'NULL AS amount_due';

    $select[] = $chosenPaidCol
        ? tva_ident($chosenPaidCol) . ' AS paid_marker'
        : 'NULL AS paid_marker';

    $where = [];
    $params = [];

    if (($name === 'invoices' || $name === 'payments') && $chosenTypeCol) {
        $where[] = '(LOWER(' . tva_ident($chosenTypeCol) . ') LIKE ? OR LOWER(' . tva_ident($chosenTypeCol) . ') LIKE ?)';
        $params[] = '%plan%';
        $params[] = '%subscription%';
    } elseif (($name === 'invoices' || $name === 'payments') && !$chosenTypeCol) {
        return [
            'detected' => false,
            'count' => null,
            'items' => [],
            'table' => null,
            'amount_available' => false
        ];
    }

    $sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . tva_ident($chosen);

    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $sql .= ' ORDER BY ' .
        ($chosenDueCol ? tva_ident($chosenDueCol) : tva_ident($chosenAccomCol)) .
        ' ASC LIMIT 500';

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('Tavulani AI: plan billing query failed: ' . $e->getMessage());

        return [
            'detected' => false,
            'count' => null,
            'items' => [],
            'table' => null,
            'amount_available' => false
        ];
    }

    $today = date('Y-m-d');
    $unpaid = [];

    foreach ($rows as $row) {
        $status = strtolower(trim((string)($row['billing_status'] ?? '')));
        $paidMarker = $row['paid_marker'] ?? null;

        $isUnpaid = in_array($status, [
            'unpaid', 'overdue', 'past_due', 'past due',
            'failed', 'due', 'outstanding'
        ], true);

        // "Pending" is meaningful for invoice/payment tables, but not enough by itself
        // to label a subscription record as a missed plan payment.
        if (
            $explicitInvoiceLike &&
            in_array($status, ['pending', 'awaiting_payment', 'awaiting payment'], true)
        ) {
            $isUnpaid = true;
        }

        if ($paidMarker !== null && $paidMarker !== '') {
            if (is_numeric($paidMarker)) {
                $isUnpaid = ((int)$paidMarker === 0);
            } elseif (is_string($paidMarker) && preg_match('/^\d{4}-\d{2}-\d{2}/', $paidMarker)) {
                $isUnpaid = false;
            } elseif (in_array(strtolower((string)$paidMarker), ['no', 'false', 'unpaid'], true)) {
                $isUnpaid = true;
            } elseif (in_array(strtolower((string)$paidMarker), ['yes', 'true', 'paid'], true)) {
                $isUnpaid = false;
            }
        }

        $due = trim((string)($row['due_date'] ?? ''));

        if (
            !$isUnpaid &&
            $due !== '' &&
            $due !== '0000-00-00' &&
            $due < $today &&
            !in_array($status, ['paid', 'settled', 'complete', 'completed', 'active'], true) &&
            $explicitInvoiceLike
        ) {
            $isUnpaid = true;
        }

        if ($isUnpaid) {
            $unpaid[] = $row;
        }
    }

    // Map accommodation names without exposing any personal customer information.
    $idToName = [];

    $ids = array_values(array_unique(array_filter(array_map(
        static fn($r) => (int)($r['accommodation_id'] ?? 0),
        $unpaid
    ))));

    if ($ids) {
        $accomTable = tva_table($pdo, ['accommodations']);

        if ($accomTable) {
            $accomCols = tva_columns($pdo, $accomTable);

            $idCol = tva_pick($accomCols, ['id', 'accommodation_id']);
            $nameCol = tva_pick($accomCols, ['name', 'accommodation_name', 'title']);

            if ($idCol && $nameCol) {
                $marks = implode(',', array_fill(0, count($ids), '?'));

                try {
                    $nstmt = $pdo->prepare(
                        'SELECT ' . tva_ident($idCol) . ' AS id, ' .
                        tva_ident($nameCol) . ' AS name FROM ' . tva_ident($accomTable) .
                        ' WHERE ' . tva_ident($idCol) . ' IN (' . $marks . ')'
                    );

                    $nstmt->execute($ids);

                    foreach ($nstmt->fetchAll(PDO::FETCH_ASSOC) as $nr) {
                        $idToName[(int)$nr['id']] = (string)$nr['name'];
                    }
                } catch (Throwable $e) {
                    error_log('Tavulani AI: unpaid property names failed: ' . $e->getMessage());
                }
            }
        }
    }

    $items = [];

    foreach ($unpaid as $row) {
        $aid = (int)($row['accommodation_id'] ?? 0);

        $item = [
            'name' => $idToName[$aid] ?? ('Accommodation #' . $aid),
            'status' => trim((string)($row['billing_status'] ?? 'unpaid')),
            'due_date' => trim((string)($row['due_date'] ?? ''))
        ];

        if (isset($row['amount_due']) && is_numeric($row['amount_due'])) {
            $item['amount'] = (float)$row['amount_due'];
        }

        $items[] = $item;
    }

    return [
        'detected' => true,
        'count' => count($items),
        'items' => array_slice($items, 0, 10),
        'table' => $chosen,
        'amount_available' => (bool)$chosenAmountCol
    ];
}

function tva_super_admin_answer(PDO $pdo, string $message): string
{
    $lines = ['Super Admin statistics — read-only'];

    $usersTable = tva_table($pdo, ['users']);
    $accomTable = tva_table($pdo, ['accommodations']);
    $bookingsTable = tva_table($pdo, ['bookings']);

    if ($usersTable) {
        $total = tva_count_table($pdo, $usersTable);

        if ($total !== null) {
            $lines[] = 'Total user accounts: ' . $total;
        }

        $ucols = tva_columns($pdo, $usersTable);

        $roleCol = tva_pick($ucols, ['role', 'user_role']);
        $statusCol = tva_pick($ucols, ['status', 'account_status']);

        if ($roleCol) {
            $roles = tva_count_by_values($pdo, $usersTable, $roleCol);

            foreach ([
                'customer' => 'Customers',
                'accommodation_owner' => 'Accommodation owners',
                'accommodation_staff' => 'Accommodation staff',
                'super_admin' => 'Super Admins'
            ] as $role => $label) {
                if (array_key_exists($role, $roles)) {
                    $lines[] = $label . ': ' . $roles[$role];
                }
            }
        }

        if ($statusCol) {
            $statuses = tva_count_by_values($pdo, $usersTable, $statusCol);

            foreach ([
                'pending' => 'Pending user accounts',
                'suspended' => 'Suspended user accounts',
                'disabled' => 'Disabled user accounts'
            ] as $status => $label) {
                if (array_key_exists($status, $statuses)) {
                    $lines[] = $label . ': ' . $statuses[$status];
                }
            }
        }
    } else {
        $lines[] = 'User statistics: users table not found.';
    }

    if ($accomTable) {
        $total = tva_count_table($pdo, $accomTable);

        if ($total !== null) {
            $lines[] = 'Total accommodation listings: ' . $total;
        }

        $acols = tva_columns($pdo, $accomTable);
        $statusCol = tva_pick($acols, ['status', 'listing_status', 'approval_status']);

        if ($statusCol) {
            $statuses = tva_count_by_values($pdo, $accomTable, $statusCol);

            foreach ([
                'pending' => 'Pending accommodation listings',
                'approved' => 'Approved accommodation listings',
                'active' => 'Active accommodation listings',
                'suspended' => 'Suspended accommodation listings',
                'rejected' => 'Rejected accommodation listings'
            ] as $status => $label) {
                if (array_key_exists($status, $statuses)) {
                    $lines[] = $label . ': ' . $statuses[$status];
                }
            }
        }
    } else {
        $lines[] = 'Accommodation statistics: accommodations table not found.';
    }

    if ($bookingsTable) {
        $total = tva_count_table($pdo, $bookingsTable);

        if ($total !== null) {
            $lines[] = 'Total bookings: ' . $total;
        }

        $bcols = tva_columns($pdo, $bookingsTable);
        $statusCol = tva_pick($bcols, ['status', 'booking_status', 'reservation_status']);

        if ($statusCol) {
            $statuses = tva_count_by_values($pdo, $bookingsTable, $statusCol);

            $pending = tva_sum_statuses($statuses, [
                'pending', 'awaiting_confirmation', 'awaiting confirmation', 'requested', 'new'
            ]);

            $confirmed = tva_sum_statuses($statuses, [
                'confirmed', 'accepted', 'approved', 'booked'
            ]);

            $cancelled = tva_sum_statuses($statuses, [
                'cancelled', 'canceled', 'rejected', 'declined',
                'no_show', 'no-show', 'expired'
            ]);

            $completed = tva_sum_statuses($statuses, [
                'completed', 'checked_out', 'checked-out', 'checked out', 'complete'
            ]);

            $lines[] = 'Pending bookings: ' . $pending;
            $lines[] = 'Confirmed bookings: ' . $confirmed;
            $lines[] = 'Completed bookings: ' . $completed;
            $lines[] = 'Cancelled / rejected bookings: ' . $cancelled;
        }
    } else {
        $lines[] = 'Booking statistics: bookings table not found.';
    }

    // Operational record counts only; these are not revenue or performance metrics.
    foreach ([
        'payments' => 'Payment records',
        'support_tickets' => 'Support tickets',
        'notifications' => 'Notifications',
        'audit_logs' => 'Audit log records'
    ] as $tableName => $label) {
        $table = tva_table($pdo, [$tableName]);

        if ($table) {
            $count = tva_count_table($pdo, $table);

            if ($count !== null) {
                $lines[] = $label . ': ' . $count;
            }
        }
    }

    $plan = tva_plan_fee_stats($pdo);

    $lines[] = '';
    $lines[] = 'Outstanding accommodation plan fees:';

    if (!$plan['detected']) {
        $lines[] = 'I could not identify a dedicated subscription/plan billing table with a recognizable unpaid-payment field. Outstanding plan-fee totals are therefore unavailable; this does not mean all properties have paid.';
    } else {
        $lines[] = 'Outstanding billing records identified: ' . (int)$plan['count'];

        if ($plan['items']) {
            foreach ($plan['items'] as $item) {
                $line = '- ' . $item['name'];

                if ($item['status'] !== '') {
                    $line .= ' — status: ' . $item['status'];
                }

                if (!empty($item['due_date'])) {
                    $line .= ' — due: ' . $item['due_date'];
                }

                if (isset($item['amount'])) {
                    $line .= ' — amount: R ' . number_format((float)$item['amount'], 2);
                }

                $lines[] = $line;
            }

            if ($plan['count'] > count($plan['items'])) {
                $lines[] = 'Showing the first ' . count($plan['items']) . ' outstanding records.';
            }
        } else {
            $lines[] = 'No unpaid or overdue plan-fee records were identified in the billing records I could read.';
        }
    }

    $lines[] = '';
    $lines[] = 'These are database statistics only. I do not approve properties, change plans, charge fees, or modify user or booking records.';

    return implode("\n", $lines);
}

try {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('Database connection is not available from app/bootstrap.php');
    }

    if (
        $_SERVER['REQUEST_METHOD'] === 'GET' &&
        (string)($_GET['action'] ?? '') === 'init'
    ) {
        if (empty($_SESSION['tva_role_ai_csrf'])) {
            $_SESSION['tva_role_ai_csrf'] = bin2hex(random_bytes(32));
        }

        tva_json([
            'ok' => true,
            'csrf' => $_SESSION['tva_role_ai_csrf'],
            'role' => tva_role(),
            'provider_used' => false,
            'mode' => 'role_aware_read_only'
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        tva_json(['ok' => false, 'error' => 'Unsupported request method.'], 405);
    }

    $now = time();
    $recent = $_SESSION['tva_role_ai_requests'] ?? [];

    $recent = array_values(array_filter(
        $recent,
        static fn($time) => is_int($time) && $time > ($now - 60)
    ));

    if (count($recent) >= 30) {
        tva_json([
            'ok' => false,
            'error' => 'Please wait a moment before asking another question.'
        ], 429);
    }

    $recent[] = $now;
    $_SESSION['tva_role_ai_requests'] = $recent;

    $input = json_decode(file_get_contents('php://input') ?: '', true);

    if (!is_array($input)) {
        tva_json(['ok' => false, 'error' => 'Please send a valid message.'], 400);
    }

    $csrf = (string)($input['csrf'] ?? '');
    $expected = (string)($_SESSION['tva_role_ai_csrf'] ?? '');

    if ($expected === '' || !hash_equals($expected, $csrf)) {
        tva_json([
            'ok' => false,
            'error' => 'Your session token expired. Refresh the page and try again.'
        ], 403);
    }

    $message = trim(strip_tags((string)($input['message'] ?? '')));

    if ($message === '') {
        tva_json(['ok' => false, 'error' => 'Please type or say a question.'], 400);
    }

    $message = function_exists('mb_substr')
        ? mb_substr($message, 0, 500, 'UTF-8')
        : substr($message, 0, 500);

    $role = tva_role();

    if ($role === 'super_admin') {
        $answer = tva_super_admin_answer($pdo, $message);
    } elseif (
        $role === 'accommodation_owner' ||
        $role === 'accommodation_staff'
    ) {
        $answer = tva_owner_staff_answer($pdo, $message, $role);
    } else {
        $answer = tva_guest_answer($pdo, $message);
    }

    tva_json([
        'ok' => true,
        'answer' => $answer,
        'role' => $role,
        'provider_used' => false,
        'actions' => []
    ]);
} catch (Throwable $e) {
    error_log('Tavulani role-aware assistant error: ' . $e->getMessage());

    tva_json([
        'ok' => false,
        'error' => 'Tavulani could not read the required statistics or accommodation records. Please check the database connection and try again.'
    ], 500);
}
