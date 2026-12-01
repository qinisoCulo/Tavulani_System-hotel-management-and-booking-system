
<?php

// Load the shared application settings.
require_once __DIR__ . '/config/app.php';

// Load the database connection class.
require_once __DIR__ . '/config/database.php';

// Create a database connection for this request.
$database = new Database();
$pdo = $database->connect();