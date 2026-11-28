<?php
/**
 * LHAI Stripe Payment Processor Config
 * Connects to the same database as LittleHavenAI
 */

// Database - Same as LittleHavenAI
define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'YOUR_DB_NAME');
define('DB_USER', 'YOUR_DB_USER');
define('DB_PASS', 'YOUR_DB_PASSWORD');
define('DB_CHARSET', 'utf8mb4');

// Stripe API Keys
define('STRIPE_SECRET_KEY', 'sk_live_YOUR_SECRET_KEY');
define('STRIPE_PUBLISHABLE_KEY', 'pk_live_YOUR_PUBLISHABLE_KEY');
define('STRIPE_WEBHOOK_SECRET', 'whsec_YOUR_WEBHOOK_SECRET');

// Site URLs
define('LHAI_BASE_URL', 'https://equalsndash.com/LHAI');
define('LITTLEHAVEN_URL', 'https://littlehavenai.com');

// Plan configurations (must match LittleHavenAI)
// pricing: amounts in smallest currency unit (cents/pence)
// display_price: human-readable strings matching shop.html / payment-select.html
define('PLANS', [
    'premium' => [
        'name' => 'Premium',
        'price_usd' => 8.00,
        'stripe_price_id' => 'price_1Sw1tEA8HA19Szlp7iccJFx5', // USD monthly fallback
        'features' => [
            'Unlimited messages',
            '300 Claude messages/month',
            '10 saved chats',
            '50 images/month',
            'Custom AI personas',
            'Scenario creator',
            'AI memory'
        ],
        'pricing' => [
            'usd' => ['monthly' => 800,  'yearly' => 7200],
            'gbp' => ['monthly' => 600,  'yearly' => 5700],
            'eur' => ['monthly' => 700,  'yearly' => 6600],
        ],
        'display_price' => [
            'usd' => ['monthly' => '$8',  'yearly' => '$72',  'yearly_breakdown' => '$6/mo · billed yearly'],
            'gbp' => ['monthly' => '£6',  'yearly' => '£57',  'yearly_breakdown' => '£4.75/mo · billed yearly'],
            'eur' => ['monthly' => '€7',  'yearly' => '€66',  'yearly_breakdown' => '€5.50/mo · billed yearly'],
        ],
    ],
    'pro' => [
        'name' => 'Pro',
        'price_usd' => 20.00,
        'stripe_price_id' => 'price_1Sw1taA8HA19SzlpVg7xcdZT', // USD monthly fallback
        'features' => [
            'Unlimited messages',
            '1,000 Claude messages/month',
            'Unlimited saved chats',
            '150 images/month',
            'Custom AI personas',
            'Scenario creator',
            'AI memory',
            'Early access to features'
        ],
        'pricing' => [
            'usd' => ['monthly' => 2000,  'yearly' => 18000],
            'gbp' => ['monthly' => 1600,  'yearly' => 14200],
            'eur' => ['monthly' => 1800,  'yearly' => 16600],
        ],
        'display_price' => [
            'usd' => ['monthly' => '$20',  'yearly' => '$180',  'yearly_breakdown' => '$15/mo · billed yearly'],
            'gbp' => ['monthly' => '£16',  'yearly' => '£142',  'yearly_breakdown' => '£11.83/mo · billed yearly'],
            'eur' => ['monthly' => '€18',  'yearly' => '€166',  'yearly_breakdown' => '€13.83/mo · billed yearly'],
        ],
    ]
]);

// Custom LHAI error log path
define('LHAI_LOG_FILE', __DIR__ . '/logs/lhai.log');

/**
 * Custom logging function for LHAI
 * Logs to both custom file and PHP error_log
 */
function lhai_log($message, $level = 'INFO') {
    $timestamp = date('Y-m-d H:i:s');
    $logEntry = "[$timestamp] [$level] $message" . PHP_EOL;
    
    // Ensure logs directory exists
    $logDir = dirname(LHAI_LOG_FILE);
    if (!is_dir($logDir)) {
        mkdir($logDir, 0755, true);
        // Create .htaccess to protect logs
        file_put_contents($logDir . '/.htaccess', "Deny from all\n");
    }
    
    // Write to custom log file
    file_put_contents(LHAI_LOG_FILE, $logEntry, FILE_APPEND | LOCK_EX);
    
    // Also write to PHP error log
    error_log("LHAI [$level]: $message");
}

// Get database connection
function getDB() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false
            ]);
        } catch (PDOException $e) {
            lhai_log("Database connection failed: " . $e->getMessage(), 'ERROR');
            throw $e;
        }
    }
    return $pdo;
}
