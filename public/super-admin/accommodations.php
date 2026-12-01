
<?php
require_once __DIR__ . '/_admin.php';

$table = 'accommodations';

if (!sa_table_exists($pdo, $table)) {
    sa_render_header('Accommodations', 'accommodations');
    echo '<div class="alert alert-danger">The accommodations table was not found.</div>';
    sa_render_footer();
    exit;
}

$columns = sa_columns($pdo, $table);
$pk = sa_primary_key($pdo, $table);
$statusCol = sa_pick_column(
    $pdo,
    $table,
    ['status', 'approval_status', 'account_status']
);

$errors = [];
$success = '';
$search = trim((string)($_GET['q'] ?? ''));
$rows = [];
$owners = [];

if (empty($_SESSION['super_admin_csrf'])) {
    $_SESSION['super_admin_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['super_admin_csrf'];

/* ---------------------------------------------------------
   HELPERS
--------------------------------------------------------- */

function sa_accommodation_excluded_column(string $name): bool
{
    return in_array(strtolower($name), [
        'id',
        'slug',
        'owner_user_id',
        'owner_id',
        'manager_id',
        'user_id',
        'accommodation_owner_id',
        'accommodation_manager_id',
        'created_at',
        'updated_at',
        'deleted_at',
        'created_on',
        'updated_on',
        'password',
        'password_hash'
    ], true);
}

function sa_accommodation_enum_options(array $meta): array
{
    $type = (string)($meta['Type'] ?? $meta['COLUMN_TYPE'] ?? '');

    if (!preg_match('/^(?:enum|set)\((.*)\)$/i', $type, $match)) {
        return [];
    }

    preg_match_all(
        "/'((?:[^'\\\\\\\\]|\\\\\\\\.)*)'/",
        $match[1],
        $matches
    );

    return array_map('stripcslashes', $matches[1] ?? []);
}

function sa_accommodation_required(array $meta): bool
{
    $nullable = strtoupper((string)(
        $meta['Null'] ?? $meta['IS_NULLABLE'] ?? 'YES'
    ));

    $default = $meta['Default'] ?? $meta['COLUMN_DEFAULT'] ?? null;
    $extra = strtolower((string)(
        $meta['Extra'] ?? $meta['EXTRA'] ?? ''
    ));

    return $nullable === 'NO'
        && $default === null
        && strpos($extra, 'auto_increment') === false
        && strpos($extra, 'generated') === false;
}

function sa_accommodation_input_type(string $name, array $meta): string
{
    $name = strtolower($name);
    $type = strtolower((string)(
        $meta['Type'] ?? $meta['COLUMN_TYPE'] ?? ''
    ));

    if (
        strpos($name, 'description') !== false ||
        strpos($name, 'amenities') !== false ||
        strpos($name, 'policies') !== false ||
        strpos($name, 'facilities') !== false ||
        strpos($name, 'cancellation') !== false
    ) {
        return 'textarea';
    }

    if (preg_match('/^(enum|set)\(/', $type)) {
        return 'select';
    }

    if (strpos($name, 'email') !== false) {
        return 'email';
    }

    if (
        strpos($name, 'phone') !== false ||
        strpos($name, 'mobile') !== false ||
        strpos($name, 'telephone') !== false
    ) {
        return 'tel';
    }

    if (
        strpos($name, 'latitude') !== false ||
        strpos($name, 'longitude') !== false ||
        strpos($name, 'price') !== false ||
        strpos($name, 'amount') !== false ||
        strpos($name, 'rate') !== false
    ) {
        return 'number';
    }

    if (preg_match('/^time$/', $type)) {
        return 'time';
    }

    return 'text';
}

function sa_accommodation_label(string $name): string
{
    $name = preg_replace('/([a-z])([A-Z])/', '$1 $2', $name);
    return ucwords(str_replace(['_', '-'], ' ', $name));
}

function sa_accommodation_make_slug(string $name): string
{
    $slug = strtolower(trim($name));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim((string)$slug, '-');

    return $slug !== '' ? $slug : 'accommodation';
}

/* ---------------------------------------------------------
   LOAD EXISTING OWNER ACCOUNTS
--------------------------------------------------------- */

try {
    $stmt = $pdo->prepare("
        SELECT id, full_name, email
        FROM users
        WHERE role = :role
          AND status = :status
        ORDER BY full_name ASC
    ");

    $stmt->execute([
        'role' => 'accommodation_owner',
        'status' => 'active'
    ]);

    $owners = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Tavulani owner lookup: ' . $e->getMessage());
    $errors[] = 'Owner accounts could not be loaded. Please check the users table.';
}

/* ---------------------------------------------------------
   REGISTER ACCOMMODATION
--------------------------------------------------------- */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'create_accommodation'
) {
    $submittedToken = (string)($_POST['csrf_token'] ?? '');

    if (!hash_equals($csrf, $submittedToken)) {
        $errors[] = 'Your session has expired. Refresh the page and try again.';
    }

    $data = $_POST['accommodation_data'] ?? [];

    if (!is_array($data)) {
        $data = [];
        $errors[] = 'Invalid accommodation form data.';
    }

    $nameCol = sa_pick_column(
        $pdo,
        $table,
        ['name', 'accommodation_name', 'business_name', 'title']
    );

    if (!$nameCol) {
        $errors[] = 'Could not identify the accommodation name column.';
    }

    $name = $nameCol && isset($data[$nameCol]) && is_scalar($data[$nameCol])
        ? trim((string)$data[$nameCol])
        : '';

    if ($name === '') {
        $errors[] = 'Please enter the accommodation name.';
    }

    /* Validate the selected owner account. */
    $ownerId = filter_var(
        $_POST['owner_user_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$ownerId || $ownerId < 1) {
        $errors[] = 'Please select an existing accommodation owner.';
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT id
                FROM users
                WHERE id = :id
                  AND role = 'accommodation_owner'
                  AND status = 'active'
                LIMIT 1
            ");

            $stmt->execute(['id' => $ownerId]);

            if (!$stmt->fetchColumn()) {
                $errors[] = 'The selected owner account is not active or is not an accommodation owner.';
            }
        } catch (PDOException $e) {
            error_log('Tavulani owner validation: ' . $e->getMessage());
            $errors[] = 'The selected owner could not be validated.';
        }
    }

    $insertData = [];

    foreach ($columns as $column => $meta) {
        $column = (string)$column;
        $lowerColumn = strtolower($column);

        $extra = strtolower((string)(
            $meta['Extra'] ?? $meta['EXTRA'] ?? ''
        ));

        if (
            $column === $pk ||
            strpos($extra, 'auto_increment') !== false ||
            strpos($extra, 'generated') !== false
        ) {
            continue;
        }

        /*
         * The owner relationship is assigned explicitly.
         * Never accept owner_user_id from accommodation_data.
         */
        if ($lowerColumn === 'owner_user_id') {
            if ($ownerId && !in_array(
                'The selected owner account is not active or is not an accommodation owner.',
                $errors,
                true
            )) {
                $insertData[$column] = $ownerId;
            }
            continue;
        }

        /*
         * Generate the unique slug automatically below.
         */
        if ($lowerColumn === 'slug') {
            continue;
        }

        if (sa_accommodation_excluded_column($column)) {
            continue;
        }

        $isStatus = $statusCol !== null
            && strtolower($column) === strtolower($statusCol);

        $submitted = array_key_exists($column, $data);
        $value = $submitted ? $data[$column] : null;

        if (is_array($value) || is_object($value)) {
            $errors[] = 'Invalid value for ' . sa_accommodation_label($column) . '.';
            continue;
        }

        if ($submitted) {
            $value = trim((string)$value);
        }

        if ($submitted && $value !== '') {
            $options = sa_accommodation_enum_options($meta);

            if ($options && !in_array($value, $options, true)) {
                $errors[] = 'Invalid option for ' . sa_accommodation_label($column) . '.';
                continue;
            }

            $insertData[$column] = $value;
            continue;
        }

        /*
         * Let MySQL apply defaults, including the default
         * accommodation_type and approval_status, when available.
         */
        if (sa_accommodation_required($meta)) {
            $errors[] = sa_accommodation_label($column) . ' is required.';
        }
    }

    /* Generate a unique slug for the accommodation. */
    $slugCol = sa_pick_column($pdo, $table, ['slug']);

    if ($slugCol && $name !== '') {
        $baseSlug = sa_accommodation_make_slug($name);
        $slug = $baseSlug;
        $suffix = 2;

        try {
            $check = $pdo->prepare("
                SELECT COUNT(*)
                FROM accommodations
                WHERE slug = :slug
            ");

            while (true) {
                $check->execute(['slug' => $slug]);

                if ((int)$check->fetchColumn() === 0) {
                    break;
                }

                $slug = $baseSlug . '-' . $suffix;
                $suffix++;
            }

            $insertData[$slugCol] = $slug;
        } catch (PDOException $e) {
            error_log('Tavulani slug generation: ' . $e->getMessage());
            $errors[] = 'Could not generate a unique accommodation slug.';
        }
    }

    /*
     * Check required columns that cannot be provided by this form.
     * owner_user_id and slug have already been handled above.
     */
    foreach ($columns as $column => $meta) {
        $column = (string)$column;
        $lowerColumn = strtolower($column);

        if (
            $column === $pk ||
            isset($insertData[$column]) ||
            $lowerColumn === 'slug'
        ) {
            continue;
        }

        if (sa_accommodation_excluded_column($column)) {
            continue;
        }

        $extra = strtolower((string)(
            $meta['Extra'] ?? $meta['EXTRA'] ?? ''
        ));

        if (
            strpos($extra, 'auto_increment') !== false ||
            strpos($extra, 'generated') !== false
        ) {
            continue;
        }

        if (sa_accommodation_required($meta)) {
            $errors[] = sa_accommodation_label($column) . ' is required.';
        }
    }

    $errors = array_values(array_unique($errors));

    if (!$errors) {
        try {
            $fields = array_keys($insertData);

            $quotedFields = array_map(
                fn($field) => '`' . str_replace('`', '``', $field) . '`',
                $fields
            );

            $placeholders = [];
            $params = [];

            foreach (array_values($insertData) as $i => $value) {
                $placeholder = ':field_' . $i;
                $placeholders[] = $placeholder;
                $params[$placeholder] = $value;
            }

            $sql = 'INSERT INTO `accommodations` (' .
                implode(', ', $quotedFields) .
                ') VALUES (' . implode(', ', $placeholders) . ')';

            $pdo->beginTransaction();

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $pdo->commit();

            $success = 'Accommodation registered successfully and linked to its owner.';

            $_SESSION['super_admin_csrf'] = bin2hex(random_bytes(32));
            $csrf = $_SESSION['super_admin_csrf'];

        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Tavulani accommodation registration: ' . $e->getMessage());

            if ((string)$e->getCode() === '23000') {
                $errors[] = 'The accommodation could not be saved because a database relationship or unique value conflicts with an existing record.';
            } else {
                $errors[] = 'The accommodation could not be saved. Check the PHP error log for the exact database error.';
            }
        }
    }
}

/* ---------------------------------------------------------
   CHANGE PROPERTY STATUS
--------------------------------------------------------- */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'change_status'
) {
    sa_handle_status_action($pdo);
}

/* ---------------------------------------------------------
   SEARCH AND LOAD ACCOMMODATIONS
--------------------------------------------------------- */

$nameCol = sa_pick_column(
    $pdo,
    $table,
    ['name', 'accommodation_name', 'business_name', 'title']
);

$sql = 'SELECT * FROM `accommodations`';
$params = [];

if ($search !== '' && $nameCol) {
    $sql .= ' WHERE `' . str_replace('`', '``', $nameCol) . '` LIKE :q';
    $params['q'] = '%' . $search . '%';
}

if ($pk) {
    $sql .= ' ORDER BY `' . str_replace('`', '``', $pk) . '` DESC';
}

$sql .= ' LIMIT 250';

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Tavulani accommodation listing: ' . $e->getMessage());
    $errors[] = 'Accommodation records could not be loaded.';
}

/* ---------------------------------------------------------
   BUILD FORM FIELDS FROM EXISTING TABLE
--------------------------------------------------------- */

$formFields = [];

$preferredFields = [
    'name',
    'accommodation_name',
    'business_name',
    'title',
    'accommodation_type',
    'type',
    'description',
    'email',
    'phone',
    'address_line',
    'address',
    'street_address',
    'city',
    'town',
    'province',
    'country',
    'postal_code',
    'postcode',
    'latitude',
    'longitude',
    'check_in_time',
    'check_out_time',
    'cancellation_policy',
    'approval_status',
    'status'
];

foreach ($preferredFields as $preferred) {
    foreach ($columns as $column => $meta) {
        if (
            strtolower((string)$column) === $preferred &&
            !sa_accommodation_excluded_column((string)$column)
        ) {
            $formFields[$column] = $meta;
        }
    }
}

foreach ($columns as $column => $meta) {
    $column = (string)$column;

    if (
        isset($formFields[$column]) ||
        sa_accommodation_excluded_column($column) ||
        $column === $pk
    ) {
        continue;
    }

    $extra = strtolower((string)(
        $meta['Extra'] ?? $meta['EXTRA'] ?? ''
    ));

    if (
        strpos($extra, 'auto_increment') !== false ||
        strpos($extra, 'generated') !== false
    ) {
        continue;
    }

    if (sa_accommodation_required($meta)) {
        $formFields[$column] = $meta;
    }
}

sa_render_header('Accommodations', 'accommodations');
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="sa-title">Accommodation management</div>
        <div class="sa-subtitle">
            Register properties and link them to existing owner accounts.
        </div>
    </div>

    <span class="badge text-bg-light border">
        <?= count($rows) ?> records shown
    </span>
</div>

<?php if ($success): ?>
    <div class="alert alert-success alert-dismissible fade show">
        <i class="bi bi-check-circle me-2"></i>
        <?= sa_h($success) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<?php if ($errors): ?>
    <div class="alert alert-danger">
        <strong>Please review the following:</strong>
        <ul class="mb-0 mt-2">
            <?php foreach ($errors as $error): ?>
                <li><?= sa_h($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<!-- REGISTER ACCOMMODATION -->

<div class="sa-card p-4 mb-4">
    <div class="d-flex align-items-center gap-3 mb-4">
        <div class="rounded-3 bg-primary-subtle text-primary p-3">
            <i class="bi bi-building-add fs-4"></i>
        </div>
        <div>
            <h5 class="mb-1">Register accommodation</h5>
            <div class="text-secondary small">
                Select an existing owner and enter the property details.
            </div>
        </div>
    </div>

    <?php if (!$owners): ?>
        <div class="alert alert-warning">
            <strong>No active accommodation owners were found.</strong>
            Create an account with the <code>accommodation_owner</code>
            role and active status in User Management before registering a property.
        </div>
    <?php endif; ?>

    <form method="post" action="accommodations.php" class="row g-3">
        <input type="hidden" name="csrf_token" value="<?= sa_h($csrf) ?>">
        <input type="hidden" name="action" value="create_accommodation">

        <div class="col-12">
            <label for="owner_user_id" class="form-label">
                Accommodation owner <span class="text-danger">*</span>
            </label>

            <select
                class="form-select"
                name="owner_user_id"
                id="owner_user_id"
                required
                <?= !$owners ? 'disabled' : '' ?>>

                <option value="">Select an existing owner</option>

                <?php foreach ($owners as $owner): ?>
                    <option
                        value="<?= (int)$owner['id'] ?>"
                        <?= (string)($_POST['owner_user_id'] ?? '') === (string)$owner['id'] ? 'selected' : '' ?>>

                        <?= sa_h($owner['full_name']) ?>
                        (<?= sa_h($owner['email']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>

            <div class="form-text">
                The selected user's ID will be saved as owner_user_id.
            </div>
        </div>

        <?php foreach ($formFields as $column => $meta): ?>
            <?php
            $label = sa_accommodation_label((string)$column);
            $type = sa_accommodation_input_type((string)$column, $meta);
            $options = sa_accommodation_enum_options($meta);
            $required = sa_accommodation_required($meta);
            $isName = in_array(strtolower((string)$column), [
                'name', 'accommodation_name', 'business_name', 'title'
            ], true);

            $wide = $type === 'textarea';
            $value = $_POST['accommodation_data'][$column] ?? '';
            ?>

            <div class="<?= $wide ? 'col-12' : 'col-md-6' ?>">
                <label
                    class="form-label"
                    for="field_<?= sa_h($column) ?>">

                    <?= sa_h($label) ?>

                    <?php if ($required || $isName): ?>
                        <span class="text-danger">*</span>
                    <?php endif; ?>
                </label>

                <?php if ($type === 'select' && $options): ?>
                    <select
                        class="form-select"
                        id="field_<?= sa_h($column) ?>"
                        name="accommodation_data[<?= sa_h($column) ?>]"
                        <?= ($required || $isName) ? 'required' : '' ?>>

                        <option value="">Choose <?= sa_h(strtolower($label)) ?></option>

                        <?php foreach ($options as $option): ?>
                            <option
                                value="<?= sa_h($option) ?>"
                                <?= (string)$value === $option ? 'selected' : '' ?>>

                                <?= sa_h(ucfirst(str_replace('_', ' ', $option))) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                <?php elseif ($type === 'textarea'): ?>
                    <textarea
                        class="form-control"
                        id="field_<?= sa_h($column) ?>"
                        name="accommodation_data[<?= sa_h($column) ?>]"
                        rows="3"
                        <?= ($required || $isName) ? 'required' : '' ?>
                        placeholder="Enter <?= sa_h(strtolower($label)) ?>"><?= sa_h($value) ?></textarea>

                <?php else: ?>
                    <input
                        type="<?= sa_h($type) ?>"
                        class="form-control"
                        id="field_<?= sa_h($column) ?>"
                        name="accommodation_data[<?= sa_h($column) ?>]"
                        value="<?= sa_h($value) ?>"
                        <?= $type === 'number' ? 'step="any"' : '' ?>
                        <?= ($required || $isName) ? 'required' : '' ?>
                        placeholder="Enter <?= sa_h(strtolower($label)) ?>">
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <div class="col-12">
            <div class="alert alert-info small mb-0">
                <i class="bi bi-info-circle me-1"></i>
                The accommodation slug is generated automatically.
                Manager and staff accounts are managed through the existing
                User Management and accommodation staff workflows.
            </div>
        </div>

        <div class="col-12 d-flex justify-content-end">
            <button type="reset" class="btn btn-light border me-2">
                Clear form
            </button>

            <button
                type="submit"
                class="btn btn-primary"
                <?= !$owners ? 'disabled' : '' ?>>

                <i class="bi bi-plus-circle me-1"></i>
                Register accommodation
            </button>
        </div>
    </form>
</div>

<!-- SEARCH -->

<div class="sa-card p-3 mb-3">
    <form class="row g-2" method="get" action="accommodations.php">
        <div class="col">
            <input
                class="form-control"
                name="q"
                value="<?= sa_h($search) ?>"
                placeholder="Search accommodation name">
        </div>

        <div class="col-auto">
            <button class="btn btn-primary" type="submit">
                <i class="bi bi-search me-1"></i> Search
            </button>
        </div>

        <div class="col-auto">
            <a class="btn btn-light border" href="accommodations.php">Reset</a>
        </div>
    </form>
</div>

<!-- ACCOMMODATION LIST -->

<div class="sa-card p-3">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="mb-0">Registered accommodations</h5>
        <span class="text-secondary small">Showing up to 250 records</span>
    </div>

    <?php if (!$rows): ?>
        <div class="text-center text-secondary py-5">
            <i class="bi bi-buildings fs-1 d-block mb-3"></i>
            No accommodation records found.
        </div>
    <?php else: ?>
        <?php
        $showCols = array_slice(
            array_values(array_filter(
                array_keys($columns),
                fn($column) => !in_array(
                    strtolower((string)$column),
                    ['password', 'password_hash', 'description',
                     'amenities', 'policies', 'cancellation_policy'],
                    true
                )
            )),
            0,
            7
        );
        ?>

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <?php foreach ($showCols as $column): ?>
                            <th><?= sa_h(sa_accommodation_label((string)$column)) ?></th>
                        <?php endforeach; ?>

                        <?php if ($pk && $statusCol): ?>
                            <th>Admin action</th>
                        <?php endif; ?>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <?php foreach ($showCols as $column): ?>
                                <td>
                                    <?php
                                    $value = $row[$column] ?? '';

                                    if (
                                        $statusCol &&
                                        strtolower((string)$column) === strtolower($statusCol)
                                    ) {
                                        echo sa_status_badge($value);
                                    } elseif (
                                        str_ends_with(strtolower((string)$column), '_status')
                                    ) {
                                        echo sa_status_badge($value);
                                    } else {
                                        $value = is_scalar($value) ? (string)$value : '';

                                        echo sa_h(
                                            strlen($value) > 70
                                                ? substr($value, 0, 67) . '...'
                                                : ($value === '' ? '—' : $value)
                                        );
                                    }
                                    ?>
                                </td>
                            <?php endforeach; ?>

                            <?php if ($pk && $statusCol): ?>
                                <td>
                                    <form method="post" class="d-flex gap-2">
                                        <input type="hidden" name="csrf_token"
                                               value="<?= sa_h($csrf) ?>">
                                        <input type="hidden" name="action"
                                               value="change_status">
                                        <input type="hidden" name="table"
                                               value="accommodations">
                                        <input type="hidden" name="record_id"
                                               value="<?= sa_h($row[$pk]) ?>">

                                        <select
                                            name="status"
                                            class="form-select form-select-sm"
                                            required
                                            style="min-width:145px">

                                            <option value="">Change status...</option>

                                            <?php
                                            $options = sa_accommodation_enum_options(
                                                $columns[$statusCol] ?? []
                                            );

                                            foreach ($options as $option):
                                            ?>
                                                <option
                                                    value="<?= sa_h($option) ?>"
                                                    <?= (string)($row[$statusCol] ?? '') === $option ? 'selected' : '' ?>>

                                                    <?= sa_h(ucfirst(str_replace('_', ' ', $option))) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>

                                        <button
                                            type="submit"
                                            class="btn btn-sm btn-outline-primary"
                                            onclick="return confirm('Update this accommodation status?')">
                                            Save
                                        </button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="small text-secondary mt-3">
    <i class="bi bi-shield-check me-1"></i>
    Properties are linked to existing owner accounts. No records are deleted
    by this page.
</div>

<?php sa_render_footer(); ?>
